<?php

namespace App\Services\Threads\Secrets;

use App\DataTransferObjects\SandboxReference;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretSandbox;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\SandboxAddress;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Writes the keys of a thread into its sandbox: the variables that every new command of Claude reads, the values that the
 * runner and the push guard must recognise, and for a hidden key the way to the broker's proxy. Everything secret lives
 * in memory (/run) and travels on stdin only.
 */
class SandboxSecrets
{
    public const string DIRECTORY = '/run/yak-secrets';

    /** How the push guard says that a commit holds a key. */
    public const int KEY_IN_COMMIT = 3;

    private const string CERTIFICATE_FILE = '/usr/local/share/ca-certificates/yak-secrets.crt';

    private const string SYSTEM_BUNDLE = '/etc/ssl/certs/ca-certificates.crt';

    /** A shorter value, or one that can be a plain word, also stands in ordinary text and in the runner's own lines. */
    private const int RECOGNISABLE_LENGTH = 8;

    private const int RECOGNISABLE_LETTERS = 12;

    /** Names that announce a secret, as a pattern. */
    private const string NAMES_OF_SECRETS = 'pass(?:w(?:or)?d|phrase)?|pwd|secret|token|key|credentials?';

    /** Names of files that hold a key, such as credentials.json, as a pattern. */
    private const string NAMES_OF_KEY_FILES = '(?:netrc|pgpass|htpasswd|auth|login(?=\.)|pass|passwords?|secrets?|tokens?|keys?|credentials?)(?:[.-][\w.-]+)?';

    /** How often text in base64 can hold text in base64: a Secret of Kubernetes holds a Docker config, which holds a login. */
    private const int BASE64_LEVELS = 3;

    /** Values of `auth` that are no secret, and long enough to be taken for one. */
    private const array WAYS_TO_SIGN_IN = ['application_default', 'authorization_code', 'caching_sha2_password', 'client_credentials', 'cram-md5', 'digest-md5', 'mysql_native_password', 'scram-sha-1', 'scram-sha-256', 'scram-sha-512', 'service_account', 'sha256_password'];

    /** The hooks besides pre-push that Git runs where commits are made. It would call reference-transaction for every branch that it fetches. */
    private const array OTHER_HOOKS = ['applypatch-msg', 'pre-applypatch', 'post-applypatch', 'pre-commit', 'pre-merge-commit', 'prepare-commit-msg', 'commit-msg', 'post-commit', 'pre-rebase', 'post-checkout', 'post-merge', 'post-rewrite', 'pre-auto-gc'];

    public function __construct(
        private readonly ThreadSecrets $secrets,
        private readonly SecretAuthority $authority,
        private readonly SandboxManager $sandboxes,
        private readonly IncusSandboxManager $containers,
    ) {}

    /**
     * {@see sync()} for the start of a turn, which goes on without the keys: a removed hidden key is dead at the broker
     * already, and the next turn tries again.
     */
    public function ensure(Thread $thread): void
    {
        try {
            $this->sync($thread);
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Writing the keys of a thread into its sandbox failed', ['thread' => $thread->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Brings a running sandbox up to date. Does nothing for a thread that never had a key, or when nothing changed.
     */
    public function sync(Thread $thread): void
    {
        $holder = $thread->sharesParentSandbox() ? Thread::query()->withoutGlobalScopes()->findOrFail($thread->parent_thread_id) : ($thread->fresh() ?? $thread);

        if (! $this->sandboxes instanceof IncusThreadSandboxManager || $holder->sandbox_container === null || $holder->sandbox_state !== ThreadSandboxState::Running || ! $this->secrets->hadAny($holder)) {
            return;
        }

        Cache::lock("thread-secrets:{$holder->id}", 90)->block(20, fn () => $this->write($holder));
    }

    /**
     * Every awake sandbox of the family; the others get the keys when they wake.
     */
    public function ensureFamily(int $rootThreadId): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where(fn ($query) => $query->whereKey($rootThreadId)->orWhere('root_thread_id', $rootThreadId))
            ->where('sandbox_state', ThreadSandboxState::Running)
            ->get()
            ->reject(fn (Thread $thread): bool => $thread->sharesParentSandbox())
            ->each(fn (Thread $thread) => $this->ensure($thread));
    }

    /** A sandbox that starts has lost what it held in memory. */
    public static function forget(Thread $thread): void
    {
        ThreadSecretSandbox::query()->where('thread_id', $thread->id)->delete();
    }

    private function write(Thread $holder): void
    {
        $container = (string) $holder->sandbox_container;
        $secrets = $this->secrets->activeFor($holder);
        $seen = $this->secrets->seenValues($holder);
        $certificate = null;

        if ($secrets->contains(fn (ThreadSecret $secret): bool => $secret->isHidden())) {
            $certificate = $this->authority->certificate() ?? throw new RuntimeException('The broker gives no certificate to hide keys with.');
        }

        $script = self::script($secrets->all(), $seen, $container, $certificate, (string) config('yak.threads.auth_proxy_url'));
        $fingerprint = hash_hmac('sha256', $script . '|' . $holder->sandbox_ip, (string) config('app.key'));
        $row = ThreadSecretSandbox::query()->where('thread_id', $holder->id)->first();

        if ($row !== null && $row->container === $container && hash_equals($row->fingerprint, $fingerprint) && $this->isStillThere($holder)) {
            return;
        }

        $address = SandboxAddress::fromIpAddr($this->sandboxes->exec($holder, SandboxAddress::COMMAND)->output());
        $result = $this->containers->run((string) SandboxReference::of($holder), 'bash -s', timeout: 60, asRoot: true, input: $script);

        if ($result->failed()) {
            // The script holds the keys, so only its last words go to the log.
            throw new RuntimeException('exit ' . $result->exitCode() . ': ' . mb_substr(trim(SecretRedactor::redactExact($result->errorOutput(), $seen)), 0, 300));
        }

        ThreadSecretSandbox::query()->updateOrCreate(['thread_id' => $holder->id], ['container' => $container, 'container_ip' => $address, 'fingerprint' => $fingerprint]);
    }

    /** A restart of the host or of the container that Yak did not start itself empties /run as well. */
    private function isStillThere(Thread $holder): bool
    {
        return $this->sandboxes->exec($holder, ['test', '-r', self::DIRECTORY . '/check-commits'])->successful();
    }

    /**
     * The root script. It is safe to run again: it replaces what an earlier one wrote.
     *
     * @param  array<int, ThreadSecret>  $secrets
     * @param  list<string>  $seenValues
     */
    public static function script(array $secrets, #[\SensitiveParameter] array $seenValues, string $container, ?string $certificate, string $proxyUrl): string
    {
        $hosts = [];
        $environment = [];

        foreach ($secrets as $secret) {
            $environment[] = "export {$secret->variable}=" . self::quote($secret->isHidden() ? ThreadSecrets::placeholder($secret, $container) : (string) $secret->value);

            foreach ($secret->also ?? [] as $also) {
                $environment[] = "export {$also['variable']}=" . self::quote($also['value']);
            }

            array_push($hosts, ...$secret->hosts);
        }

        $hosts = array_values(array_unique($hosts));

        if ($hosts !== []) {
            // Node and Python bring their own list of trusted certificates.
            $environment[] = 'export NODE_EXTRA_CA_CERTS="${NODE_EXTRA_CA_CERTS:-' . self::CERTIFICATE_FILE . '}"';
            $environment[] = 'export SSL_CERT_FILE="${SSL_CERT_FILE:-' . self::SYSTEM_BUNDLE . '}" REQUESTS_CA_BUNDLE="${REQUESTS_CA_BUNDLE:-' . self::SYSTEM_BUNDLE . '}"';
        }

        [$recognised, $patterns] = self::recognisable($seenValues);

        if ($patterns !== []) {
            // Through the environment, so it counts in every repository and Yak writes nothing into a checkout.
            $environment[] = 'export GIT_CONFIG_COUNT=$((${GIT_CONFIG_COUNT:-0} + 1))';
            $environment[] = 'export "GIT_CONFIG_KEY_$((GIT_CONFIG_COUNT - 1))=core.hooksPath" "GIT_CONFIG_VALUE_$((GIT_CONFIG_COUNT - 1))=' . self::DIRECTORY . '/hooks"';
            $environment[] = 'export PATH="' . self::DIRECTORY . '/bin:$PATH"';
        }

        $proxyHost = (string) parse_url($proxyUrl, PHP_URL_HOST);
        $proxyPort = (int) (parse_url($proxyUrl, PHP_URL_PORT) ?? 80);
        $hostLines = implode('', array_map(fn (string $host): string => "{$proxyHost} {$host} # yak-secrets\n", $hosts));
        $files = [
            'env' => implode("\n", $environment) . "\n",
            'values.json' => json_encode($recognised, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'patterns' => implode("\n", $patterns) . ($patterns === [] ? '' : "\n"),
            'check-commits' => self::commitCheck(),
        ];
        $directory = self::DIRECTORY;
        $script = "set -eu\numask 077\ninstall -d -m 0750 -o root -g yak {$directory}\n";

        foreach ($files as $name => $content) {
            // printf is a part of the shell, so no process list shows the content.
            $script .= "printf %s '" . base64_encode($content) . "' | base64 -d > {$directory}/.new\nchgrp yak {$directory}/.new\nchmod 0640 {$directory}/.new\nmv -f {$directory}/.new {$directory}/{$name}\n";
        }

        $script .= "sed '/ # yak-secrets$/d' /etc/hosts > {$directory}/.hosts\nprintf %s '" . base64_encode($hostLines) . "' | base64 -d >> {$directory}/.hosts\ncat {$directory}/.hosts > /etc/hosts\nrm -f {$directory}/.hosts\n";

        if ($hosts !== []) {
            $rule = "OUTPUT -d {$proxyHost}/32 -p tcp --dport 443 -j DNAT --to-destination {$proxyHost}:{$proxyPort}";
            $file = self::CERTIFICATE_FILE;
            $script .= "iptables -w -t nat -C {$rule} 2>/dev/null || iptables -w -t nat -A {$rule}\n"
                . "printf %s '" . base64_encode((string) $certificate . "\n") . "' | base64 -d > {$directory}/.ca\n"
                . "if ! cmp -s {$directory}/.ca {$file} || ! grep -qF \"\$(sed -n 2p {$file})\" " . self::SYSTEM_BUNDLE . "; then install -m 0644 {$directory}/.ca {$file}; update-ca-certificates >/dev/null 2>&1; fi\nrm -f {$directory}/.ca\n";
        }

        if ($patterns !== []) {
            $hooks = "{$directory}/hooks";

            foreach (["{$directory}/bin" => ['git', self::git()], $hooks => ['pre-push', self::hook()]] as $folder => [$name, $content]) {
                $script .= "install -d -m 0750 -o root -g yak {$folder}\nprintf %s '" . base64_encode($content) . "' | base64 -d > {$folder}/.new\nchgrp yak {$folder}/.new\nchmod 0750 {$folder}/.new\nmv -f {$folder}/.new {$folder}/{$name}\n";
            }

            $script .= 'for name in ' . implode(' ', self::OTHER_HOOKS) . "; do ln -sf pre-push {$hooks}/\$name; done\n";
        }

        return $script;
    }

    /**
     * Stands in for every hook that a repository can have on the machine of a person, and runs the repository's own one.
     * Before a push it checks the commits first: Git names each on a line of its own, and gives only zeros for a branch
     * that the push deletes.
     */
    private static function hook(): string
    {
        $directory = self::DIRECTORY;

        return <<<SH
            #!/bin/sh
            # Yak: stops a push of a commit that holds a key a person shared with this thread, and runs the repository's own hooks.
            own="\$(GIT_CONFIG_COUNT=0 git rev-parse --git-path hooks)/\${0##*/}"
            case "\$own" in /*) ;; *) own="./\$own" ;; esac
            if [ "\${0##*/}" != pre-push ]; then
                [ -x "\$own" ] || exit 0
                exec "\$own" "\$@"
            fi
            pushed=\$(cat)
            commits=\$(printf '%s\n' "\$pushed" | while read -r localRef commit remote; do case "\$commit" in *[!0]*) echo "\$commit" ;; esac; done)
            [ -z "\$commits" ] || bash {$directory}/check-commits \$commits || exit 1
            [ -x "\$own" ] && [ -z "\${YAK_SKIP_OWN_HOOK-}" ] || exit 0
            # Git sends no line at all when there is nothing to push.
            { [ -z "\$pushed" ] || printf '%s\n' "\$pushed"; } | "\$own" "\$@"

            SH;
    }

    /**
     * Goes before the real Git. Lefthook, pre-commit and Git LFS ask Git where the hooks are and write theirs there, so
     * the commands that they ask with name the folder of the repository. Every other command keeps the folder that checks
     * a push, also one that finds the real Git without this script. A push with --no-verify skips only the hook of the repository.
     */
    private static function git(): string
    {
        $directory = self::DIRECTORY;

        return <<<BASH
            #!/bin/bash
            # Yak: tells an installer of hooks the folder of the repository, not the one that checks each push for a shared key.
            all=("\$@")
            while [ \$# -gt 0 ]; do
                case "\$1" in
                    -C | -c | --git-dir | --work-tree | --namespace | --config-env | --attr-source) shift 2 || break ;;
                    -*) shift ;;
                    *) break ;;
                esac
            done
            case "\${1-}" in
                config | rev-parse | lfs)
                    for ((index = 0; index < \${GIT_CONFIG_COUNT:-0}; index++)); do
                        value="GIT_CONFIG_VALUE_\$index"
                        [ "\${!value-}" != {$directory}/hooks ] || export "GIT_CONFIG_KEY_\$index=yak.pushCheck"
                    done ;;
                push)
                    # Only the repository's own hook can be skipped.
                    kept=()
                    for argument in "\${all[@]}"; do
                        case "\$argument" in --no-veri*) export YAK_SKIP_OWN_HOOK=1 ;; *) kept+=("\$argument") ;; esac
                    done
                    all=("\${kept[@]}") ;;
            esac
            IFS=:
            set -f
            for folder in \$PATH; do
                [ "\$folder" = {$directory}/bin ] || [ ! -x "\$folder/git" ] || exec "\$folder/git" "\${all[@]}"
            done
            echo 'git: command not found' >&2
            exit 127

            BASH;
    }

    /**
     * Looks for a key in everything a push of the given commits, or of HEAD without any, would add: each new file as it is
     * stored and each commit message. A diff would leave out what a repository marks as binary. A check that
     * breaks off stops the push as well.
     */
    private static function commitCheck(): string
    {
        $patterns = self::DIRECTORY . '/patterns';
        $found = self::KEY_IN_COMMIT;

        return <<<BASH
            [ -s {$patterns} ] || exit 0
            result=\$(git rev-list --objects "\${@:-HEAD}" --not --remotes=origin | cut -d' ' -f1 | git cat-file --batch | grep -acFf {$patterns}; echo "\${PIPESTATUS[*]}")
            case "\${result##*\$'\\n'}" in
                '0 0 0 1') exit 0 ;;
                '0 0 0 0') echo 'A commit holds a key that a person shared with this thread, so Yak does not push it. Take the key out of every commit first.' >&2; exit {$found} ;;
                *) echo 'Yak could not check the commits for a shared key, so it does not push them.' >&2; exit 4 ;;
            esac

            BASH;
    }

    /**
     * Whether a text holds one of the values, or a part of one that the push check knows, in any form.
     *
     * @param  list<string>  $values
     */
    public static function holdsAny(string $text, #[\SensitiveParameter] array $values): bool
    {
        return array_any(self::recognisable($values)[0], fn (string $form): bool => str_contains($text, $form));
    }

    /**
     * The forms of the values the runner takes out of its output, and the lines the push guard looks for.
     *
     * @param  list<string>  $values
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function recognisable(#[\SensitiveParameter] array $values): array
    {
        // The push check looks at one line at a time, and an empty pattern matches every commit.
        $lines = array_merge(...array_map(fn (string $part): array => explode("\n", strtr($part, "\r", "\n")), array_merge(...array_map(self::parts(...), $values))));
        $parts = array_values(array_unique(array_filter(array_map(trim(...), $lines), self::isRecognisable(...))));
        $forms = array_merge(...array_map(SecretRedactor::forms(...), [...$values, ...$parts]));
        $forms = array_values(array_unique(array_filter($forms, self::isRecognisable(...))));
        usort($forms, fn (string $first, string $second): int => strlen($second) <=> strlen($first));

        return [$forms, $parts];
    }

    /**
     * What identifies a value: a value of one line itself, the login in an address, and what a name such as `password:`
     * announces. Of several lines, such as a certificate or a kubeconfig, also the long parts that look random, but not
     * the other lines: they also stand in files that hold no key. Without any of those, every line counts, except in a
     * file that only stands beside the key, such as the config.yaml in a Secret of Kubernetes.
     *
     * @return list<string>
     */
    private static function parts(#[\SensitiveParameter] string $value, int $levels = self::BASE64_LEVELS, bool $isKey = true): array
    {
        // JSON writes the lines of a private key as one, and a program that reads it shows them as they are.
        $unescaped = strtr($value, ['\\n' => "\n", '\\r' => '', '\\/' => '/']);
        $bothForms = "{$value}\n{$unescaped}";
        $inAddresses = array_values(array_filter(SecretValue::secretsInAddresses($bothForms), self::isRecognisable(...)));

        // A key of one line counts as a whole, not each long part of it: the first part of many tokens is the same.
        $severalLines = str_contains(trim($unescaped), "\n") ? $bothForms : '';
        preg_match_all('#[A-Za-z0-9+/=_-]{20,}#', $severalLines, $long);
        // A program shows a value without the name that stands before it in a file: DEPLOY=aB3...
        preg_match_all('#(?<==)[A-Za-z0-9+/_-]{20,}={0,2}#', $severalLines, $longValues);
        $isRandom = fn (string $part): bool => preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)|^[a-f0-9]{32,}$/', $part) === 1;
        $announced = array_map(trim(...), self::announced(self::NAMES_OF_SECRETS, $bothForms));
        // A long value under an ordinary name, such as DEPLOY=aB3..., says nothing about the lines beside it.
        $isNamed = fn (string $part): bool => preg_match('/=[^=]/', $part) === 1;
        $parts = array_filter([...array_filter($long[0], fn (string $part): bool => $isRandom($part) && ! $isNamed($part)), ...$announced, ...self::passwordsOfNetrc($bothForms), ...self::passwordsOfXml($bothForms)], self::isRecognisable(...));
        // Other files name a way to sign in too.
        $auth = array_filter(array_map(trim(...), self::announced('auth', $bothForms)), fn (string $text): bool => ! in_array(strtolower(rtrim($text, ',;}')), self::WAYS_TO_SIGN_IN, true));

        // A salt says nothing about the lines beside it.
        $salts = array_map(trim(...), self::announced('salt', $bothForms));
        // They only count here when they are in base64.
        $keyFiles = [
            ...self::announced(self::NAMES_OF_KEY_FILES, $bothForms),
            // A login of one word is the name of a user, and an address without a login is no key.
            ...array_filter(self::announced('login(?:-[\w-]+)?', $bothForms), function (string $text): bool {
                $login = trim((string) base64_decode($text, true));

                return preg_match('/[:\n]/', $login) === 1 && (SecretValue::hasLogin($login)
                    // A link that signs in has a token behind the host. A UUID right behind it, with more
                    // to follow, is the id of a team.
                    || preg_match('~://[^/?#\s]+(?:/[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}(?=/))?+[/?#]\S*?(?<![\w-])(?=[\w-]*\d)(?=[\w-]*[a-z])[\w-]{16,}~i', $login) === 1
                    || preg_match('~^(?:[a-z][\w+.-]*://\S*|[\w.-]+:\d{1,5})$~i', $login) !== 1);
            }),
        ];

        $isOneLine = ! str_contains(trim($value), "\n");
        $lines = $isKey && ($isOneLine || $parts === []) ? array_filter(array_map(trim(...), explode("\n", trim($value))), self::isRecognisable(...)) : [];

        $found = [...$lines, ...$parts, ...$inAddresses, ...array_filter([...array_filter([...array_filter($long[0], $isNamed), ...$longValues[0]], $isRandom), ...$auth, ...$salts, ...self::passwordsOfFiles($bothForms), ...self::keyFilesInYaml($bothForms, $levels), ...self::inBase64([...$announced, ...$salts, ...$auth, ...$keyFiles, ...($isKey ? [trim($value)] : [])], $levels, true), ...self::inBase64(self::filesInBase64($bothForms), $levels, false)], self::isRecognisable(...))];
        // JSON and an address hold a password with signs in another form than the program that signs in with it. A line
        // break would make two patterns of one, and an empty pattern matches every commit.
        $fromJson = array_filter(array_map(fn (string $text): mixed => json_decode("\"{$text}\""), $found), is_string(...));
        $decoded = array_filter([...$fromJson, ...array_map(rawurldecode(...), [...$found, ...$fromJson])], fn (string $text): bool => preg_match('/[\x00-\x1f]/', $text) !== 1 && self::isRecognisable($text));

        return [...$found, ...array_values($decoded)];
    }

    /**
     * What follows a name such as `password:`. Up to the closing quote, as text and as JSON, where \" does not close it;
     * without quotes the whole rest of the line, its first word and that word up to a separator, with and without the &
     * of a query, because a comment or another name can follow.
     *
     * @return list<string>
     */
    private static function announced(string $names, #[\SensitiveParameter] string $value): array
    {
        return array_merge(...array_slice(self::allMatches('/(?:' . $names . ')["\']?[ \t]*[:=][ \t]*(?:"(?=([^"\n]+)")(?:(?=((?:[^"\\\\\n]++|\\\\.)++)")|)|\'([^\'\n]+)\'|(?=([^\n]*))(?=(\S+))(?=([^\s"\',;{}]*))([^\s"\',;&{}]*))/i', $value), 1));
    }

    /**
     * What identifies the text that a value holds in base64, such as `_password` in an .npmrc or a key file in a Secret of
     * Kubernetes. A Docker config holds user:password, so the password alone counts as well.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function inBase64(#[\SensitiveParameter] array $values, int $levels, bool $isKey): array
    {
        $texts = [];

        foreach ($levels > 0 ? array_unique($values) : [] as $value) {
            $text = trim((string) base64_decode(stripslashes($value), true));

            // Bytes that are no text come from a value that only looks like base64.
            if (preg_match('/^[^\x00-\x08\x0b\x0c\x0e-\x1f\x7f]++$/u', $text) === 1) {
                array_push($texts, ...self::parts($text, $levels - 1, $isKey), ...($isKey && preg_match('/^[^\s:"{]*:(.+)$/u', $text, $login) === 1 ? [$login[1]] : []));
            }
        }

        return $texts;
    }

    /**
     * The passwords in a .netrc, where a space announces them. Every other word of that file is ordinary.
     *
     * @return list<string>
     */
    private static function passwordsOfNetrc(#[\SensitiveParameter] string $value): array
    {
        if (self::allMatches('/^\s*(?:machine\s+\S+\s|default\s+(?:login|account|password)\s)/m', $value)[0] === []) {
            return [];
        }

        // Some services take a token as the login: long, with letters and digits.
        $tokens = self::allMatches('/\slogin\s+"?((?=\S*\d)(?=\S*[a-z])[\w.=+\/~-]{20,})(?="?(?:\s|$))/i', $value)[1];
        $passwords = [];
        $active = [];
        // What the comments above say about a login that somebody switched off: '', 'possible', 'opened' or 'sure'.
        $switchedOff = '';
        // Whether the active login still waits for its password: an old one in a comment can stand before it.
        $isWaiting = false;
        $isValue = false;

        // A login with the name of its user, not a sentence such as "login uses password authentication".
        $user = '(?:login|account) (?!(?:with|by|via|using|uses?|is|has|needs?|requires?|takes|expects|and|or)(?: |$))\S+(?: |$)';
        // Alone below an active login, "login details" is a heading.
        $heading = '(?:login|account) (?:details?|data|info|names?|page|form|here|below|above)(?: |$)';
        $lines = explode("\n", $value);

        foreach ($lines as $number => $line) {
            $words = self::allMatches('/"(?:[^"\\\\]++|\\\\.)++"(?=\s|$)|\S+/', $line)[0];
            $start = array_find_key($words, fn (string $word, int $index): bool => str_starts_with($word, '#') && ! in_array($words[$index - 1] ?? '', ['login', 'account', 'password'], true));
            $inLine = array_slice($words, 0, $start);
            array_push($active, ...$inLine);
            $switchedOff = $start === 0 ? $switchedOff : '';

            if ($start !== null) {
                $comment = trim(ltrim(implode(' ', array_slice($words, $start)), '#'));
                // A login that somebody switched off, on one line or on several, reads like an active one.
                $isWholeLogin = $start === 0 && preg_match('/^(?:(?:default|password (?:"[^"]*"|\S+)|(?:machine|login|account|port|protocol) (?:"[^"]*"|\S*[^\s,:;]))(?: (?=[^#(])|(?= [#(]|$)))+(?: ?#.*| \([^)]*\))?$/', $comment) === 1;
                // Other words can stand around it, but "login and password here" is a sentence.
                $holdsLogin = preg_match('/(?<!\S)(?:machine|login|account) (?!(?:and|or|with|by|via|using|for|name|account|password|[^\w"]) )(?:"[^"]*"|\S*[^\s,.:;]) (?:login|account|port|protocol|password) \S/', $comment) === 1;
                // Surely no sentence, such as "login requires password authentication": a machine with the name of a host, a
                // machine with a user, or a user and a password on two lines below a machine, also below an active one.
                $isSure = (($isWholeLogin || $holdsLogin) && preg_match('/(?<!\S)machine "?(?:localhost|[^\s"]+\.[a-z0-9-]+)(?::\d+)?"?(?: |$)/i', $comment) === 1)
                    || ($isWholeLogin && preg_match("/^(?:machine \\S+|default) (?:(?:port|protocol) \\S+ )*(?:{$user}|password \\S+ (?:login|account) )/", $comment) === 1)
                    || ($isWholeLogin && ($switchedOff === 'opened' || ($active !== [] && preg_match("/^{$heading}/", $comment) !== 1)) && preg_match("/^{$user}/", $comment) === 1)
                    || ($isWholeLogin && ($switchedOff === 'opened' || $isWaiting) && preg_match("/^#+ ?{$user}/", trim((string) preg_replace('/\s+/', ' ', $lines[$number + 1] ?? ''))) === 1);
                $switchedOff = match (true) {
                    $isSure || ($isWholeLogin && $switchedOff === 'sure') => 'sure',
                    $isWholeLogin && preg_match($switchedOff === 'opened' ? '/^(?:default|machine|port|protocol)\b/' : '/^(?:default|machine)\b/', $comment) === 1 => 'opened',
                    $isWholeLogin && ($switchedOff !== '' || $isWaiting || preg_match('/^(?:login|account) /', $comment) === 1), $holdsLogin => 'possible',
                    default => '',
                };
                $inComment = self::allMatches('/(?<!\S)password ("[^"]*"|(?=\S*[^\W_])\S+)/', $comment)[1];
                // In any other comment `password` can be a word of a sentence.
                $ordinary = match (true) {
                    $switchedOff === 'sure' => '/^$/',
                    $switchedOff !== '' => '/^(?:[A-Z]?[a-z]+|[A-Z]+)[.,:;!?)]*$/',
                    default => '/^[a-z]+(?:[-_\'\/][a-z]+)*[.,:;!?)]*$/i',
                };
                array_push($passwords, ...array_filter($inComment, fn (string $word): bool => preg_match($ordinary, $word) !== 1));
                // A login has one password: what follows can be a sentence again.
                $switchedOff = $inComment !== [] && $switchedOff !== '' ? 'possible' : $switchedOff;
            }

            // A login behind its password on the same line is complete.
            $opens = in_array('password', $inLine, true) ? ['machine', 'default'] : ['machine', 'default', 'login', 'account'];

            foreach ($inLine as $word) {
                $isWaiting = $isValue ? $isWaiting : (in_array($word, $opens, true) || ($isWaiting && $word !== 'password'));
                $isValue = ! $isValue && $word !== 'default';
            }
        }

        foreach ($active as $index => $word) {
            if ($word === 'password' && ($active[$index + 1] ?? 'password') !== 'password') {
                $passwords[] = $active[$index + 1];
            }
        }

        // A short password counts with the word before it.
        $withName = array_map(fn (string $password): array => self::allMatches('/(?<!\S)password[ \t]+' . preg_quote($password, '/') . '(?!\S)/', $value)[0], $passwords);
        // Not every program knows quotes, so the first word counts too.
        $quoted = array_filter($passwords, fn (string $password): bool => str_starts_with($password, '"'));
        array_push($passwords, ...$tokens, ...array_merge(...$withName), ...array_map(fn (string $password): string => explode(' ', $password)[0], $quoted), ...array_map(fn (string $password): string => (string) preg_replace('/^"|"$/', '', $password), $quoted));

        return array_map(trim(...), [...$passwords, ...array_map(stripslashes(...), $passwords)]);
    }

    /**
     * What the elements of XML and the names in a plist announce.
     *
     * @return list<string>
     */
    private static function passwordsOfXml(#[\SensitiveParameter] string $value): array
    {
        $names = self::NAMES_OF_SECRETS . '|salt';
        // Before a <value>, and in a plist, <key> holds the name.
        $isPlist = self::allMatches('/<(?:plist|dict)\b/i', $value)[0] !== [];
        $behind = '(?!\/key>\s*<(?:value' . ($isPlist ? '|string|data|date|integer|real|true|false|array|dict' : '') . ')\b)';
        $inXml = [
            ...self::allMatches("/<[\\w.:-]*(?:{$names})(?:\\s[^<>]*)?>\\s*(?|<!\\[CDATA\\[([^\r\n]+?)\\]\\]>|([^<\r\n]+))\\s*<{$behind}/i", $value)[1],
            ...self::allMatches("/<(?:key|name)>[^<]*(?:{$names})\\s*<\\/(?:key|name)>\\s*<(?:string|value)>\\s*(?|<!\\[CDATA\\[([^\r\n]+?)\\]\\]>|([^<\r\n]+))/i", $value)[1],
        ];

        return array_map(trim(...), [...$inXml, ...array_map(fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_XML1), $inXml)]);
    }

    /**
     * The passwords in files that announce them in another way than `password:`. In a redis.conf a space does
     * it, in a .pgpass and the userlist.txt of PgBouncer the password stands last, and PHP has its own signs.
     *
     * @return list<string>
     */
    private static function passwordsOfFiles(#[\SensitiveParameter] string $value): array
    {
        $field = '(?:[^:\\\\\r\n]++|\\\\.)++';
        $passwords = self::allMatches("/^{$field}:(?:\\d+|\\*):{$field}:{$field}:([^\r\n]+)/m", $value)[1];

        // Redis reads \x21 and other signs behind a backslash as C does.
        $inRedis = self::allMatches('/^[ \t]*(?:requirepass|masterauth)[ \t]+(?|"((?:[^"\\\\\r\n]++|\\\\.)++)"(?=\s|$)|\'((?:[^\'\\\\\r\n]++|\\\\.)++)\'(?=\s|$)|(\S+))/mi', $value)[1];
        // user alice on >password ">two words" ~* +@all
        foreach (self::allMatches('/^[ \t]*user[ \t]+([^\r\n]+)/mi', $value)[1] as $rules) {
            array_push($inRedis, ...self::allMatches('/(?<!\S)(?|">((?:[^"\\\\]++|\\\\.)++)"|\'>((?:[^\'\\\\]++|\\\\.)++)\'|>"((?:[^"\\\\]++|\\\\.)++)"|>\'((?:[^\'\\\\]++|\\\\.)++)\'|>(\S+))(?!\S)/', $rules)[1]);
        }

        array_push($passwords, ...$inRedis, ...array_map(stripcslashes(...), $inRedis));
        $names = self::NAMES_OF_SECRETS . '|salt';
        // The text only stands ahead, because it can be the name of the next one: set('credentials', 'password', '...').
        // Before a colon it is the next name in JSON.
        $text = "(?=(?|'((?:[^'\\\\\r\n]++|\\\\.)++)'|\"((?:[^\"\\\\\r\n]++|\\\\.)++)\")(?!\\s*:))";
        array_push(
            $passwords,
            // ['password' => '...'], define('DB_PASSWORD', '...') and ['--password', '...']
            ...self::allMatches("/(?:{$names})['\"]\\s*=>\\s*{$text}/i", $value)[1],
            ...self::allMatches("/\\bdefine\\s*\\(\\s*['\"][^'\"\r\n]*(?:{$names})['\"]\\s*,\\s*{$text}/i", $value)[1],
            // A field that is named after a password is none: except('password', 'password_confirmation').
            ...array_filter(self::allMatches("/\\b(?!(?:array|list|in|except|only|define)\\()\\w+\\([^()[\\]]{0,300}(?:{$names})['\"]\\s*,\\s*{$text}/i", $value)[1], fn (string $next): bool => preg_match("/^(?=.*(?:{$names}))[a-z]+(?:_[a-z]+)+$/i", $next) !== 1),
            ...self::allMatches("/['\"]-[\\w-]*(?:{$names})['\"]\\s*,\\s*{$text}/i", $value)[1],
            // In any other list, words alone are the next name: ['password', 'credit_card'].
            ...array_filter(self::allMatches("/(?:{$names})['\"]\\s*,\\s*{$text}/i", $value)[1], fn (string $next): bool => preg_match('/^[a-z]+(?:[-_ ][a-z]+)*$/i', $next) !== 1),
        );
        $inUserList = self::allMatches('/^[ \t]*"[^"\r\n]*"[ \t]+"((?:[^"\r\n]++|"")++)"/m', $value)[1];
        array_push($passwords, ...$inUserList, ...str_replace('""', '"', $inUserList));

        // A backslash stands before a sign that would end the password.
        return array_map(trim(...), [...$passwords, ...array_map(stripslashes(...), $passwords)]);
    }

    /**
     * What identifies the key files that YAML holds as a block: the lines below `app.key: |` that stand further in.
     *
     * @return list<string>
     */
    private static function keyFilesInYaml(#[\SensitiveParameter] string $value, int $levels): array
    {
        $names = '(?:' . self::NAMES_OF_KEY_FILES . '|' . self::NAMES_OF_SECRETS . '|login(?:-[\w-]+)?|salt)';
        // The lines of a block stand further in than its name, also when a dash of a list stands before that name.
        $text = (string) preg_replace_callback('/^[ \t]*(?:-[ \t]+)+/m', fn (array $dashes): string => strtr($dashes[0], '-', ' '), strtr($value, ["\r\n" => "\n"]));
        $pattern = "/^([ \\t]*+)[\"']?[\\w.-]*?{$names}[\"']?:[ \\t]*[|>][-+\\d]*[ \\t]*(?:#[^\n]*)?\n((?:(?:\\1[ \\t]+[^\n]*+|[ \\t]*+)(?:\n|\\z))++)/mi";
        // In JSON a backslash stands before the quotes.
        $blocks = $levels > 0 ? [...self::allMatches($pattern, $text)[2], ...self::allMatches($pattern, strtr($text, ['\\"' => '"']))[2]] : [];

        return array_merge(...array_map(fn (string $block): array => self::parts($block, $levels - 1), array_unique($blocks)));
    }

    /**
     * Long texts in base64, whatever their name is. The parts of a token are left out: they hold ordinary words in JSON
     * and stand beside a dot.
     *
     * @return list<string>
     */
    private static function filesInBase64(#[\SensitiveParameter] string $value): array
    {
        return self::allMatches('#(?<![\w+/.-])[A-Za-z0-9+/]{20,}+={0,2}+(?![\w+/=.-])#', $value)[0];
    }

    /** A key file in JSON can name its `alg` too, so only the fields of a header count. */
    private static function isTokenHeader(#[\SensitiveParameter] string $text): bool
    {
        // In a file such as .env the name stands before it: TOKEN=eyJ...
        $text = (string) preg_replace('/^.*=(?=eyJ)/', '', $text);
        $header = str_starts_with($text, 'eyJ') ? json_decode((string) base64_decode(strtr($text, '-_', '+/'), true), true) : null;

        return is_array($header) && isset($header['alg']) && array_diff(array_keys($header), ['alg', 'typ', 'kid', 'cty', 'enc', 'zip', 'jku', 'x5t', 'x5u', 'x5t#S256']) === [];
    }

    /**
     * @return array<int, list<string>>
     */
    private static function allMatches(string $pattern, #[\SensitiveParameter] string $value): array
    {
        if (preg_match_all($pattern, $value, $found) === false) {
            throw new RuntimeException('A key could not be read, so the output and pushes could not be checked for it.');
        }

        return $found;
    }

    private static function isRecognisable(#[\SensitiveParameter] string $text): bool
    {
        // The first line of a private key and the first part of a token (eyJ...) are the same in many keys.
        return preg_match('/^"?-----BEGIN(?: [A-Z0-9 ]+-----)?$/', $text) !== 1
            && ! self::isTokenHeader($text)
            && strlen($text) >= (preg_match('/^[a-z]+$/i', $text) === 1 ? self::RECOGNISABLE_LETTERS : self::RECOGNISABLE_LENGTH);
    }

    /** escapeshellarg() drops characters that the server's locale does not know. */
    private static function quote(#[\SensitiveParameter] string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
