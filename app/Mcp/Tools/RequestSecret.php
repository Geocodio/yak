<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretRequest;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\Secrets\SecretHosts;
use App\Services\Threads\Secrets\SecretNotice;
use App\Services\Threads\Secrets\SecretValue;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_secret')]
#[Description('Ask the person of this turn for an API key, token, password or other key that the work needs and that you do not have. Never ask for one in the chat. The thread shows them one question, and they approve an item of their 1Password vault or paste the key. `label` names the account or service, because the card asks "Let this thread use <label>?" ("Cloudflare", "the reports database"). `reason` completes "To ..." ("list the DNS records"). `variable` is the environment variable for the key, with the name that your tool reads itself, such as CLOUDFLARE_API_TOKEN. `also` names up to 5 more variables from the same item, such as an account id, a username or a server; ask once for all that a tool needs. `hosts` are the exact websites that the key goes to over https, at most 5. You then get a stand-in that starts with yaksec-, and Yak puts the real key in on requests to those websites, for curl and every other program: in a header, Basic auth, the path or the query, never in a request body, on a WebSocket or in a Docker container. When that cannot work (a signed request, a database, SSH, a login form in a browser), leave `hosts` out and say why in `visible_because`, which completes "Claude can see it, because ..." ("AWS signs each request with the key"): you then get the real key. Prefer hosts. You see the values of `also` in both cases. Examples: Cloudflare CLI: CLOUDFLARE_API_TOKEN, also CLOUDFLARE_ACCOUNT_ID, hosts api.cloudflare.com. Laravel Cloud CLI: LARAVEL_CLOUD_TOKEN, hosts cloud.laravel.com. ElevenLabs: ELEVENLABS_API_KEY, hosts api.elevenlabs.io. AWS CLI: AWS_SECRET_ACCESS_KEY, also AWS_ACCESS_KEY_ID, visible. MySQL: MYSQL_PWD, also MYSQL_HOST and MYSQL_USER, visible. Never print, log or commit a key. End your reply after the call; the thread goes on when they have answered.')]
class RequestSecret extends YakTool
{
    private const int MAX_LABEL = 120;

    private const int MAX_REASON = 200;

    private const int MAX_ALSO = 5;

    /** Variables that change how a shell, a program or Yak itself works. */
    private const string RESERVED = '/^(?:PATH|HOME|SHELL|USER|LOGNAME|ENV|IFS|TERM|TMPDIR|PS\d|LANG|EDITOR|VISUAL|PAGER|SSL_.*|REQUESTS_CA_BUNDLE|CURL_.*|GH_TOKEN|(?:ANTHROPIC|CLAUDE|YAK|LD|DYLD|BASH|LC|GIT|NODE|NPM_CONFIG|PYTHON|PERL|RUBY|PHP|JAVA)_.*|.*_PROXY)$/';

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'variable' => $schema->string()->required(),
            'label' => $schema->string()->required(),
            'reason' => $schema->string()->required(),
            'hosts' => $schema->array()->items($schema->string()),
            'visible_because' => $schema->string(),
            'also' => $schema->array()->items($schema->string()),
        ];
    }

    public function threadOnly(): bool
    {
        return true;
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());
        $person = app(ActiveRequester::class)->forTool($thread) ?? throw new ToolRefused('Nobody asked for this turn, so there is nobody to ask for a key. Say in your reply what you could not do without it.');
        $variable = $this->variable($request->get('variable'), 'variable');
        $also = array_values(array_unique(array_map(fn (mixed $name): string => $this->variable($name, 'also'), array_values((array) $request->get('also')))));

        if (count($also) > self::MAX_ALSO || in_array($variable, $also, true)) {
            throw new ToolRefused('Name at most ' . self::MAX_ALSO . ' variables in `also`, and not the one of the key.');
        }

        $label = $this->phrase($request, 'label', self::MAX_LABEL);
        $reason = $this->phrase($request, 'reason', self::MAX_REASON);

        try {
            $hosts = SecretHosts::clean((array) $request->get('hosts'));
        } catch (InvalidArgumentException $invalid) {
            throw new ToolRefused($invalid->getMessage());
        }

        $because = $hosts === [] ? $this->phrase($request, 'visible_because', self::MAX_REASON, 'Name the websites that the key goes to in `hosts`. When Yak cannot hide it, leave `hosts` out and say why in `visible_because`.') : null;

        $exposed = $hosts === [] ? null : array_find($also, SecretValue::isSecretName(...));

        if ($exposed !== null) {
            throw new ToolRefused("You see the values of `also`, and {$exposed} can hold a secret. Ask for it with a call of its own.");
        }

        if ($this->hasAlready($thread, $variable, $hosts, $also, $person->id)) {
            throw new ToolRefused("The thread has {$variable} already. Every new command has it as an environment variable.");
        }

        if (app(ThreadSecrets::class)->isNameOfSomebodyElse($thread, [$variable, ...$also], $person->id)) {
            throw new ToolRefused('Somebody else shared a key as ' . implode(' or ', [$variable, ...$also]) . ' in this thread, or is asked for one. Ask for yours with another variable.');
        }

        $asked = ['label' => $label, 'reason' => $reason, 'hosts' => $hosts, 'visible_because' => $because, 'also' => $also];
        $open = ThreadSecretRequest::query()->where(['thread_id' => $thread->id, 'user_id' => $person->id, 'variable' => $variable, 'state' => 'open'])->latest('id')->first();
        $isNew = $open === null || $open->only(array_keys($asked)) !== $asked;

        if ($isNew) {
            // A person approves what their card says, so a card never changes: another request is another card.
            ThreadSecretRequest::query()->whereKey($open?->id)->where('state', 'open')->update(['state' => 'ended', 'approval' => null]);
            $open = ThreadSecretRequest::query()->create([...$asked, 'thread_id' => $thread->id, 'user_id' => $person->id, 'task_run_id' => $thread->runs()->max('id'), 'variable' => $variable, 'state' => 'open']);
        }

        ThreadPageRevision::bump($thread->id);

        if ($isNew) {
            app(SecretNotice::class)->send($thread, $open);
        }

        return Response::text("The thread asks {$person->name} for the key. Tell them in one line what it is for, and end your reply. The thread goes on when they have answered.");
    }

    /**
     * @param  list<string>  $hosts
     * @param  list<string>  $also
     */
    private function hasAlready(Thread $thread, string $variable, array $hosts, array $also, int $userId): bool
    {
        return app(ThreadSecrets::class)->activeFor($thread)->where('variable', $variable)
            ->contains(fn (ThreadSecret $secret): bool => $secret->isHidden() === ($hosts !== []) && array_diff($hosts, $secret->hosts) === [] && array_diff($also, $secret->variables()) === [] && ($secret->audience === 'thread' || $secret->user_id === $userId));
    }

    private function variable(mixed $name, string $argument): string
    {
        $variable = strtoupper(trim(is_string($name) ? $name : ''));

        if (preg_match('/^[A-Z][A-Z0-9_]{1,63}$/', $variable) !== 1 || preg_match(self::RESERVED, $variable) === 1) {
            throw new ToolRefused("Give `{$argument}` as a name of capital letters, digits and underscores that no program uses for itself, such as POSTMARK_TEST_KEY.");
        }

        return $variable;
    }

    private function phrase(Request $request, string $key, int $max, ?string $whenMissing = null): string
    {
        $text = rtrim(trim((string) preg_replace('/\s+/u', ' ', (string) $request->get($key))), '.');

        if ($text === '' || mb_strlen($text) > $max) {
            throw new ToolRefused($text === '' && $whenMissing !== null ? $whenMissing : "Give `{$key}` as a short phrase of at most {$max} characters.");
        }

        return $text;
    }
}
