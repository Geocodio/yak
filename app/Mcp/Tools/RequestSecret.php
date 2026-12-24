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
#[Description('Ask the person of this turn for an API key, token, password or other key that the work needs and that you do not have. Never ask for one in the chat. The thread shows them a card: they pick an item of their 1Password vault or paste the key. `variable` is the environment variable that your commands get, such as POSTMARK_TEST_KEY. `label` says what it is ("Postmark test key") and `reason` completes "Yak needs it to ..." ("send one test email"). `hosts` are the exact websites that the key goes to over https, such as api.postmarkapp.com, at most 5. You then get a stand-in that starts with yaksec-, and Yak puts the real key in on requests to those websites: in a header, Basic auth, the path or the query, never in a request body, on a WebSocket or in a Docker container. When that cannot work (a database, SSH, a signed request, a login form in a browser), leave `hosts` out and say why in `visible_because`: you then get the real key. Prefer hosts. Set `with_username` when you need the username too; it arrives as VARIABLE_USERNAME. Never print, log or commit a key. End your reply after the call; the thread goes on when they have answered.')]
class RequestSecret extends YakTool
{
    private const int MAX_LABEL = 120;

    private const int MAX_REASON = 200;

    /** Variables that change how a shell, a program or Yak itself works, and the ones that hold the username of another key. */
    private const string RESERVED = '/^(?:PATH|HOME|SHELL|USER|LOGNAME|ENV|IFS|TERM|TMPDIR|PS\d|LANG|EDITOR|VISUAL|PAGER|SSL_.*|REQUESTS_CA_BUNDLE|CURL_.*|GH_TOKEN|(?:ANTHROPIC|CLAUDE|YAK|LD|DYLD|BASH|LC|GIT|NODE|NPM_CONFIG|PYTHON|PERL|RUBY|PHP|JAVA)_.*|.*_PROXY|.*_USERNAME)$/';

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
            'with_username' => $schema->boolean(),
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
        $variable = strtoupper(trim((string) $request->get('variable')));

        if (preg_match('/^[A-Z][A-Z0-9_]{1,54}$/', $variable) !== 1 || preg_match(self::RESERVED, $variable) === 1) {
            throw new ToolRefused('Give `variable` as a name of capital letters, digits and underscores that no program uses for itself, such as POSTMARK_TEST_KEY. A username comes with its key: set `with_username`.');
        }

        $label = $this->phrase($request, 'label', self::MAX_LABEL);
        $reason = $this->phrase($request, 'reason', self::MAX_REASON);

        try {
            $hosts = SecretHosts::clean((array) $request->get('hosts'));
        } catch (InvalidArgumentException $invalid) {
            throw new ToolRefused($invalid->getMessage());
        }

        $because = $hosts === [] ? $this->phrase($request, 'visible_because', self::MAX_REASON, 'Name the websites that the key goes to in `hosts`. When Yak cannot hide it, leave `hosts` out and say why in `visible_because`.') : null;

        if ($this->hasAlready($thread, $variable, $hosts, (bool) $request->get('with_username'), $person->id)) {
            throw new ToolRefused("The thread has {$variable} already. Every new command has it as an environment variable.");
        }

        if (app(ThreadSecrets::class)->isNameOfSomebodyElse($thread, $variable, $person->id)) {
            throw new ToolRefused("Somebody else shared a key as {$variable} in this thread, or is asked for one. Ask for yours with another variable.");
        }

        $asked = ['label' => $label, 'reason' => $reason, 'hosts' => $hosts, 'visible_because' => $because, 'wants_username' => (bool) $request->get('with_username')];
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
     */
    private function hasAlready(Thread $thread, string $variable, array $hosts, bool $wantsUsername, int $userId): bool
    {
        return app(ThreadSecrets::class)->activeFor($thread)->where('variable', $variable)
            ->contains(fn (ThreadSecret $secret): bool => $secret->isHidden() === ($hosts !== []) && array_diff($hosts, $secret->hosts) === [] && (! $wantsUsername || $secret->username !== null) && ($secret->audience === 'thread' || $secret->user_id === $userId));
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
