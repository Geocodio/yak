<?php

namespace App\Services\Ssh;

use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The Unix users that people's shells run as (`yak ssh`, scp, the web terminal): one per person, named after them
 * (see {@see nameFor()}), all in the group `yakshell`. None has sudo or the docker group (the docker group is
 * root-equivalent, so Docker stays agent-only), and none can read the folder where the agent keeps its GitHub sign-ins.
 * Each person's home is owner-only, so the GitHub token a shell of theirs holds (see {@see ShellGitHubCredentials}) is
 * out of reach of a teammate's shell: a process of another user cannot read their files or their /proc environment.
 * They reach the code through POSIX ACLs that give `yakshell` and `yak` read and write on every workspace folder, with
 * default entries so a file either one creates stays writable by the other.
 *
 * Root never writes inside a folder that a person or `yak` owns. The keys of each person live in the root-owned
 * /etc/yak/ssh/keys.d/<user>, which an sshd drop-in names for the group `yakshell` only. `yak` and the old shared
 * user `dev` accept no key at all.
 */
class SandboxShellUser
{
    /** A name a person's user may have: what `useradd` accepts on Debian and Ubuntu, and what the keys script and the terminal bridge allow. */
    public const NAME_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/';

    /** Users and groups a sandbox already has or that would read as someone else; a person whose name is one of these gets a suffix. */
    private const RESERVED_NAMES = [
        'root', 'daemon', 'bin', 'sys', 'sync', 'games', 'man', 'lp', 'mail', 'news', 'uucp', 'proxy', 'www-data',
        'backup', 'list', 'irc', 'gnats', 'nobody', 'nogroup', 'messagebus', 'sshd', 'syslog', 'uuidd', 'tcpdump',
        'ubuntu', 'admin', 'adm', 'sudo', 'wheel', 'staff', 'users', 'docker', 'lxd', 'incus', 'git', 'yak', 'yakshell',
        'dev', 'dialout', 'disk', 'tty', 'kmem', 'shadow', 'utmp', 'video', 'audio', 'plugdev', 'netdev', 'input',
        'render', 'kvm', 'crontab', 'operator', 'postgres', 'mysql', 'redis', 'node', 'claude', 'guest', 'test',
    ];

    /** The longest base name, leaving room for a suffix such as `-12`. */
    private const BASE_LENGTH = 28;

    /** The group of every person's shell user. */
    public const GROUP = 'yakshell';

    public const OLD_USER_MESSAGE = 'Yak shells now run as a user of your own. Run yak ssh --config <thread> again, or update the yak CLI.';

    public const MARKER = '/etc/yak/shell-users-ready';

    public const KEYS_DIRECTORY = '/etc/yak/ssh/keys.d';

    /** GitHub's published SSH host keys (api.github.com/meta), so a push over a forwarded agent trusts github.com from the first try. */
    public const GITHUB_KNOWN_HOSTS = <<<'HOSTS'
github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl
github.com ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBEmKSENjQEezOmxkZMy7opKgwFB9nkt5YRrYMjNuG5N87uRgg6CLrbo5wAdT/y6v0mKV0U2w0WZ2YB/++Tpockg=
github.com ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQCj7ndNxQowgcQnjshcLrqPEiiphnt+VTTvDP6mHBL9j1aNUkY4Ue1gvwnGLVlOhGeYrnZaMgRK6+PKCUXaDbC7qtbW8gIkhL7aGCsOr/C56SJMy/BCZfxd1nWzAOxSDPgVsmerOBYfNqltV9/hWCqBywINIR+5dIg6JTJ72pcEpEjcYgXkE2YEFXV1JHnsKgbLWNlhScqb2UmyRkQyytRLtL+38TGxkxCflmO+5Z8CSSNY7GidjMIZ7Q4zMjA2n1nGrlTDkzwDCsw+wqFPGQA179cnfGWOWRVruj16z6XyvxvjJwbz0wQZ75XK5tKSb7FNyeIEs4TT4jk+S4dhPeAUC5y+bDYirYgM4GC7uEnztnZyaVWQ7B381AK4Qdrwt51ZqExKbQpTUNn+EjqoTwvqNj4kqx5QUCI0ThS/YkOxJCXmPUWZbhjpCg56i+2aB6CmK2JGhn57K5mj0MNdBXA4/WnwH6XoPWJzK5Nyu2zB3nAZp+S5hpQs+p1vN1/wsjk=
HOSTS;

    /** The exit code of the key write when the sandbox has not been prepared yet. */
    public const NOT_READY = 40;

    /** Seconds a shell open trusts that the sandbox was prepared, before it asks the sandbox again. */
    public const READY_SECONDS = 3600;

    private const LOCK = '/run/yak-shell-user.lock';

    /**
     * The Unix user a person's shells run as: the part of their email before the @, else their GitHub login, made safe
     * for `useradd`. Chosen once and stored, so a later change of email or GitHub login never moves anyone's home.
     * A name taken by another person, or one a sandbox already uses, gets a number.
     */
    public static function nameFor(User|int $user): string
    {
        $user = $user instanceof User ? $user : User::query()->findOrFail($user);

        if ($user->shell_username !== null) {
            return $user->shell_username;
        }

        return self::claimFreeName($user, self::baseNameFor($user), null, 1);
    }

    /**
     * Moves a person off a name that a sandbox already has for a user of its own (the keys script reports it), to the
     * next free number, so their key reaches a user of theirs. Returns the person whose name changed, if any.
     */
    public static function moveOffTakenName(string $name): ?User
    {
        $user = User::query()->where('shell_username', $name)->first();

        if ($user === null) {
            return null;
        }

        // Counting goes on from the taken name (`app-2` moves to `app-3`), so a sandbox that has both never sends anyone back.
        [$base, $number] = preg_match('/^(.*)-(\d+)$/', $name, $parts) === 1 ? [$parts[1], (int) $parts[2]] : [$name, 1];
        self::claimFreeName($user, $base, $name, $number + 1);

        return $user;
    }

    /**
     * Stores the first free name from `$base-$from` on (`$base` itself for 1): not reserved, not another person's, and
     * not `$current`. Only a person whose stored name is still `$current` gets it, so two requests at once agree on one.
     */
    private static function claimFreeName(User $user, string $base, ?string $current, int $from): string
    {
        $base = rtrim(substr($base, 0, self::BASE_LENGTH), '-');

        for ($number = $from; ; $number++) {
            $candidate = $number === 1 ? $base : "{$base}-{$number}";

            if ($candidate === $current || in_array($candidate, self::RESERVED_NAMES, true)) {
                continue;
            }

            if (User::query()->where('shell_username', $candidate)->exists()) {
                continue;
            }

            try {
                User::query()->whereKey($user->id)->where('shell_username', $current)->update(['shell_username' => $candidate]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $stored = (string) User::query()->whereKey($user->id)->value('shell_username');
            $user->shell_username = $stored;
            $user->syncOriginalAttribute('shell_username');

            return $stored;
        }
    }

    /** The person's email before the @, or their GitHub login when that leaves nothing, lower case, with anything `useradd` refuses made a dash. */
    private static function baseNameFor(User $user): string
    {
        $name = self::usableName(Str::before((string) $user->email, '@'));

        if ($name === '' && $user->hasLinkedGitHub() && $user->github_login !== null) {
            $name = self::usableName($user->github_login);
        }

        return $name === '' ? 'person' : $name;
    }

    private static function usableName(string $source): string
    {
        $name = preg_replace('/[^a-z0-9_-]+/', '-', Str::lower(Str::ascii($source))) ?? '';
        $name = trim(ltrim($name, '0123456789_-'), '-');

        return rtrim(substr($name, 0, self::BASE_LENGTH), '-');
    }

    /**
     * Folders the agent works in, by path inside the sandbox.
     *
     * @return list<string>
     */
    public static function workspaceFolders(): array
    {
        return [rtrim((string) config('yak.sandbox.workspace_path', '/workspace'), '/'), '/home/yak/extras', '/home/yak/research', '/home/yak/attachments'];
    }

    /** The cache key that says the sandbox of this thread was prepared. A shell that finds it stale is refused and clears it. */
    public static function readyCacheKey(Thread $thread): string
    {
        return 'shell-users-ready:' . $thread->id;
    }

    /**
     * Runs the one-time setup when the marker is missing. Throws when it fails, so a caller that is about to hand
     * something to a shell treats the sandbox as unsafe.
     */
    public static function ensureReady(SandboxManager $sandboxes, Thread $thread): void
    {
        if ($sandboxes->exec($thread, ['test', '-e', self::MARKER])->successful()) {
            Cache::put(self::readyCacheKey($thread), true, self::READY_SECONDS);

            return;
        }

        self::run($sandboxes, $thread, self::prepareScript(), 900);
        Cache::put(self::readyCacheKey($thread), true, self::READY_SECONDS);
    }

    /** Opens the ACLs of new workspace folders and widens the mask of files made with an explicit mode. */
    public static function heal(SandboxManager $sandboxes, Thread $thread): void
    {
        self::run($sandboxes, $thread, self::healScript(), 600);
    }

    /**
     * Replaces the keys of people. Each stdin line is `<user> <authorized_keys line>`; the script makes the user of a
     * person the first time it sees them, writes one root-owned file per user (a temporary file renamed into place, so
     * an open never sees half a file) and removes the file of every user who is no longer on the list. It prints
     * `taken <user>` for a name the sandbox already has outside the group `yakshell`. Fails with {@see NOT_READY} when
     * the setup has not run.
     *
     * @return list<string>
     */
    public static function keysCommand(): array
    {
        return self::asRoot(self::keysScript());
    }

    public static function keysScript(): string
    {
        $marker = self::MARKER;
        $directory = self::KEYS_DIRECTORY;
        $group = self::GROUP;
        $newUser = escapeshellarg(self::newUserScript());

        return <<<SH
[ -e {$marker} ] || exit 40
set -e
umask 022
install -d -o root -g root -m 755 {$directory}
staging=\$(mktemp -d /etc/yak/ssh/.keys.XXXXXX)
trap 'rm -rf "\$staging"' EXIT
while read -r name line; do
    case "\$name" in [a-z]*) ;; *) continue ;; esac
    case "\$name" in *[!a-z0-9_-]* | root | yak | dev) continue ;; esac
    [ "\${#name}" -le 32 ] || continue
    printf '%s\\n' "\$line" >> "\$staging/\$name"
done
kept=' '
for file in "\$staging"/*; do
    [ -e "\$file" ] || continue
    name=\${file##*/}
    if id "\$name" >/dev/null 2>&1; then
        # A user the sandbox already had for something else never takes a person's key; Yak moves the person to another name.
        id -nG "\$name" | tr ' ' '\\n' | grep -qx {$group} || { echo "taken \$name"; continue; }
    else
        useradd -m -s /bin/bash -G {$group} "\$name" || { echo "taken \$name"; continue; }
        passwd -l "\$name" >/dev/null 2>&1 || true
        chmod 700 "/home/\$name"
        setpriv --reuid="\$name" --regid="\$name" --init-groups env HOME="/home/\$name" sh -c {$newUser}
    fi
    chmod 644 "\$file"
    mv -f "\$file" "{$directory}/\$name"
    kept="\$kept\$name "
done
for file in {$directory}/*; do
    [ -e "\$file" ] || continue
    case "\$kept" in *" \${file##*/} "*) ;; *) rm -f "\$file" ;; esac
done

SH;
    }

    /** What a person's new shell user sets up in its own home: git trusts every checkout and asks Yak's token file for github.com. */
    private static function newUserScript(): string
    {
        $helper = escapeshellarg(ShellGitHubCredentials::CREDENTIAL_HELPER);

        return <<<SH
set -e
git config --global --add safe.directory '*'
git config --global --replace-all credential.https://github.com.helper {$helper}
SH;
    }

    /** The sshd drop-in: each person's user takes its own root-owned key file, `yak` and the old `dev` take no key and are refused with a message. */
    public static function sshdConfig(): string
    {
        $refused = static fn (string $user): array => [
            'Match User ' . $user,
            '    AuthorizedKeysFile none',
            '    PermitTTY no',
            '    DisableForwarding yes',
            '    ForceCommand echo ' . self::OLD_USER_MESSAGE . ' >&2; exit 1',
        ];

        return implode("\n", [
            ...$refused('yak'),
            ...$refused('dev'),
            'Match Group ' . self::GROUP,
            '    AuthorizedKeysFile ' . self::KEYS_DIRECTORY . '/%u',
            '',
        ]);
    }

    /**
     * The one-time setup. It moves a sandbox off the shared `dev` user: `dev` takes no key any more and its open logins
     * end, the group `yakshell` and the root-owned key folder appear, and the whole workspace gets the group's ACLs.
     */
    public static function prepareScript(): string
    {
        $config = escapeshellarg(self::sshdConfig());
        $marker = self::MARKER;
        $directory = self::KEYS_DIRECTORY;
        $group = self::GROUP;
        $lock = self::LOCK;
        $acl = self::aclPass(full: true);
        $ownerOnly = escapeshellarg(self::ownerOnlyScript());
        $knownHosts = escapeshellarg(self::GITHUB_KNOWN_HOSTS . "\n");
        $sshConfig = escapeshellarg("Host github.com\n    GlobalKnownHostsFile /etc/yak/ssh/github_known_hosts\n");
        $forwardedAgent = escapeshellarg(self::forwardedAgentProfile());

        return <<<SH
set -e
cd /
exec 9> {$lock}
flock 9
[ ! -e {$marker} ] || exit 0
if ! command -v setfacl >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq acl </dev/null >&2 || { apt-get update -qq </dev/null >&2 && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq acl </dev/null >&2; }
fi
command -v setfacl >/dev/null
getent group {$group} >/dev/null || groupadd {$group}
# Lock out the old shell users first: no key opens a login as yak or dev, then the logins that are open end.
install -d -o root -g root -m 755 /etc/yak /etc/yak/ssh {$directory}
rm -f /etc/yak/ssh/keys
conf=/etc/ssh/sshd_config.d/20-yak-shells.conf
tmp=\$(mktemp /etc/ssh/sshd_config.d/.yak-shells.XXXXXX)
printf '%s' {$config} > "\$tmp"
chmod 644 "\$tmp"
if ! cmp -s "\$tmp" "\$conf"; then
    mv -f "\$tmp" "\$conf"
    # sshd refuses to check anything without this folder, which systemd makes only when it starts sshd.
    install -d -m 755 /run/sshd
    sshd -t || { rm -f "\$conf"; exit 1; }
else
    rm -f "\$tmp"
fi
# A running sshd keeps the configuration it started with, so it is reloaded on every run until the marker exists, never only when the file changed.
# A socket-activated sshd that is not running yet reads the file when it starts, and the reload is then a no-op.
systemctl try-reload-or-restart ssh || systemctl try-reload-or-restart sshd
# Everything below that touches a folder a user owns runs as that user, so a link planted there cannot send root elsewhere.
setpriv --reuid=yak --regid=yak --init-groups rm -f /home/yak/.ssh/authorized_keys /home/yak/.ssh/authorized_keys2 || true
if id dev >/dev/null 2>&1; then
    passwd -l dev >/dev/null 2>&1 || true
    setpriv --reuid=dev --regid=dev --init-groups rm -f /home/dev/.ssh/authorized_keys /home/dev/.ssh/authorized_keys2 || true
fi
pkill -HUP -f '^sshd(-session)?: (yak|dev)(@| \\[)' || true
# The agent's sign-ins and settings stay owner-only; the home folder is only walked through.
setpriv --reuid=yak --regid=yak --init-groups sh -c {$ownerOnly}
for entry in /home/yak/.config /home/yak/.config/yak /home/yak/.ssh; do
    if [ -e "\$entry" ] && { [ -L "\$entry" ] || [ "\$(stat -c %a "\$entry")" != 700 ]; }; then echo "\$entry is not owner-only" >&2; exit 1; fi
done
if [ -e /home/yak/.gitconfig ] && { [ -L /home/yak/.gitconfig ] || [ "\$(stat -c %a /home/yak/.gitconfig)" != 600 ]; }; then echo "/home/yak/.gitconfig is not owner-only" >&2; exit 1; fi
# Tools read these from yak's .bashrc; a login of a person gets them from here.
printf '%s\\n' 'export AGENT_BROWSER_ENGINE=playwright' 'export PLAYWRIGHT_BROWSERS_PATH=/home/yak/.cache/ms-playwright' > /etc/profile.d/yak-tools.sh
# A shell that came with a forwarded agent (yak ssh -A) reaches github.com over SSH with the person's own key.
printf '%s' {$knownHosts} > /etc/yak/ssh/github_known_hosts
chmod 644 /etc/yak/ssh/github_known_hosts
install -d -m 755 /etc/ssh/ssh_config.d
printf '%s' {$sshConfig} > /etc/ssh/ssh_config.d/20-yak-github.conf
printf '%s' {$forwardedAgent} > /etc/profile.d/yak-github-ssh.sh
{$acl}
touch {$marker}

SH;
    }

    /** Sends github.com over SSH in a person's login shell that has a forwarded agent; Yak's own shells never forward one. */
    public static function forwardedAgentProfile(): string
    {
        $group = self::GROUP;

        return <<<SH
if [ -n "\${SSH_AUTH_SOCK:-}" ] && id -nG 2>/dev/null | tr ' ' '\\n' | grep -qx {$group}; then
    export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=url.git@github.com:.insteadOf GIT_CONFIG_VALUE_0=https://github.com/
fi

SH;
    }

    public static function healScript(): string
    {
        $lock = self::LOCK;
        $acl = self::aclPass();

        return <<<SH
set -e
cd /
exec 9> {$lock}
flock 9
{$acl}

SH;
    }

    /** The steps that make the agent's sign-ins owner-only; they run as yak. */
    private static function ownerOnlyScript(): string
    {
        return <<<'SH'
set -e
chmod o-w /home/yak
setfacl -m g:yakshell:--x /home/yak
for entry in /home/yak/.config /home/yak/.ssh /home/yak/.claude /home/yak/.claude-*; do [ ! -d "$entry" ] || chmod 700 "$entry"; done
[ ! -d /home/yak/.config/yak ] || chmod 700 /home/yak/.config/yak
[ ! -e /home/yak/.gitconfig ] || chmod 600 /home/yak/.gitconfig
SH;
    }

    /**
     * Gives the group `yakshell` and yak access to the workspace folders, once per boot or on a full pass, then only to
     * what changed since the last pass (`find -cnewer` on a stamp), so a turn end never rewrites a whole node_modules.
     * New files inherit the default ACL.
     *
     * The pass runs once as each owner (yak, the old `dev`, and every person's user), each on the entries that user
     * owns, so a link someone planted cannot send a root-owned process to another file. ACL entries are added with -n,
     * so a file or folder with no group access (mode 0600 or 0700) stays owner-only. A file made with an explicit mode
     * that still has group read gets group write again, which widens its mask.
     */
    private static function aclPass(bool $full = false): string
    {
        $folders = implode(' ', array_map('escapeshellarg', self::workspaceFolders()));
        $group = self::GROUP;
        $inner = escapeshellarg(<<<'SH'
owner=$1; stamp=$2; shift 2
for folder; do
    [ -d "$folder" ] || continue
    if [ -z "$stamp" ]; then
        find "$folder" -xdev -user "$owner" -type f -exec setfacl -n -m g:yakshell:rwX,u:yak:rwX {} + 2>/dev/null || true
        find "$folder" -xdev -user "$owner" -type d -exec setfacl -n -m g:yakshell:rwX,u:yak:rwX,d:g:yakshell:rwX,d:u:yak:rwX {} + 2>/dev/null || true
        find "$folder" -xdev -name .git -prune -o -user "$owner" -perm -g+r ! -perm -g+w \( -type f -o -type d \) -exec chmod g+rwX {} + 2>/dev/null || true
    else
        find "$folder" -xdev -name .git -prune -o -user "$owner" -cnewer "$stamp" -perm -g+r ! -perm -g+w \( -type f -o -type d \) -exec chmod g+rwX {} + 2>/dev/null || true
    fi
done
SH);
        $previous = $full ? 'previous=' : 'previous=' . "\n" . '[ ! -e "\$stamp" ] || previous="\$stamp"';

        return <<<SH
stamp=/run/yak-acl-heal-stamp
fresh=\$(mktemp /run/.yak-acl-heal.XXXXXX)
chmod 644 "\$fresh"
{$previous}
owners="yak \$(getent group {$group} | cut -d: -f4 | tr , ' ')"
! id dev >/dev/null 2>&1 || owners="\$owners dev"
for owner in \$owners; do
    setpriv --reuid="\$owner" --regid="\$owner" --init-groups sh -c {$inner} sh "\$owner" "\$previous" {$folders}
done
mv -f "\$fresh" "\$stamp"
SH;
    }

    /**
     * @return list<string>
     */
    private static function asRoot(string $script): array
    {
        return ['sh', '-c', 'script="$(printf %s ' . escapeshellarg(base64_encode($script)) . ' | base64 -d)" && sudo -n sh -c "$script"'];
    }

    private static function run(SandboxManager $sandboxes, Thread $thread, string $script, int $timeout): void
    {
        $result = $sandboxes->exec($thread, self::asRoot($script), timeout: $timeout);

        if ($result->failed()) {
            throw new RuntimeException('Preparing the sandbox for shells failed: ' . trim($result->errorOutput()));
        }
    }
}
