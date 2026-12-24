<?php

namespace App\Jobs\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\OnePasswordVault;
use App\Models\ThreadSecretRequest;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\OnePassword\OnePassword;
use App\Services\OnePassword\OnePasswordFailed;
use App\Services\Threads\Secrets\SandboxSecrets;
use App\Services\Threads\Secrets\SecretAuthority;
use App\Services\Threads\Secrets\SecretValue;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\ThreadPageRevision;
use Throwable;

/**
 * Gets the key a person approved, gives it to the thread and its sub-threads, and lets the thread go on. A pasted key
 * waits encrypted on the card, never in the queue.
 */
class GrantThreadSecretJob extends ThreadActionJob
{
    public function __construct(int $actionRunId, public readonly int $requestId)
    {
        parent::__construct($actionRunId);
    }

    public function handle(): void
    {
        try {
            parent::handle();
        } finally {
            $this->forgetPasted();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->forgetPasted();
    }

    /**
     * A card that stays open asks again, so it keeps nothing of a key that was not shared. After a newer run started, the
     * approval on the card is the one of that run, and a late job leaves it alone.
     */
    private function forgetPasted(): void
    {
        $card = ThreadSecretRequest::query()->find($this->requestId);

        if ($card !== null) {
            ThreadSecretRequest::query()->whereKey($card->id)->where('state', 'open')
                ->whereNotExists(ActionRun::query()->where('kind', $card->runKind())->where('id', '>', $this->actionRunId))
                ->update(['approval' => null]);
        }
    }

    protected function perform(ActionRun $run): void
    {
        $card = ThreadSecretRequest::query()->find($this->requestId);
        $approval = $card?->approval;

        if ($card === null || $approval === null || $card->state !== 'open') {
            $run->succeed();

            return;
        }

        if ($approval['hosts'] !== [] && app(SecretAuthority::class)->certificate() === null) {
            throw ThreadActionRefused::because('secret_proxy_missing', 'Yak cannot hide keys on this server yet, so nothing was shared. Somebody who runs this Yak must update its broker.');
        }

        $also = $approval['also'];
        $read = ['value' => $approval['value'] ?? '', 'also' => array_map(fn (string $variable, string $text): array => ['variable' => $variable, 'value' => $text, 'isSecret' => false], array_keys($also), array_values($also))];

        if ($approval['source'] === '1password') {
            $run->heartbeat('Getting the key from 1Password');
            $vault = OnePasswordVault::query()->where('user_id', $card->user_id)->first();

            try {
                $read = app(OnePassword::class)->read($vault ?? throw OnePasswordFailed::because('token'), (string) ($approval['item_id'] ?? ''), (string) ($approval['field_id'] ?? ''), $also);
            } catch (OnePasswordFailed $failure) {
                throw ThreadActionRefused::because('one_password_' . $failure->reason, $failure->getMessage());
            }
        }

        $value = SecretValue::clean($read['value']);
        $problem = SecretValue::problem($value, $approval['hosts'] !== []);

        if ($problem !== null) {
            throw ThreadActionRefused::because('secret_unusable', $problem);
        }

        $secret = app(ThreadSecrets::class)->grant($card, $value, $this->comingAlong($read['also'], $value, $approval['hosts'] !== []));
        $run->succeed();

        if ($secret === null) {
            return;
        }

        app(SandboxSecrets::class)->ensureFamily($secret->root_thread_id);
        ThreadPageRevision::bump($card->thread_id);
        app(ConnectionReadyTurn::class)->startAfterSecret($card->refresh(), array_values(array_diff($card->also, $secret->variables())));
    }

    /**
     * What goes with the key into the environment, where Claude sees it.
     *
     * @param  list<array{variable: string, value: string, isSecret: bool}>  $read
     * @return list<array{variable: string, value: string, isSecret: bool}>
     */
    private function comingAlong(#[\SensitiveParameter] array $read, #[\SensitiveParameter] string $key, bool $isHidden): array
    {
        $also = [];

        foreach ($read as ['variable' => $variable, 'value' => $text, 'isSecret' => $isSecret]) {
            $text = SecretValue::clean($text);
            $isSecret = $isSecret || SecretValue::isSecretName($variable) || SecretValue::passwordsInAddresses($text) !== [];

            if ($isHidden && ($isSecret || str_contains($text, $key))) {
                throw ThreadActionRefused::because('secret_also_visible', "Claude would see {$variable}, and its value holds a secret. Give another value, or leave it out.");
            }

            if ($text !== '' && SecretValue::problem($text, false) !== null) {
                throw ThreadActionRefused::because('secret_unusable', "The value of {$variable} is too long or not text. Choose another field under Details.");
            }

            if ($text !== '') {
                $also[] = ['variable' => $variable, 'value' => $text, 'isSecret' => $isSecret];
            }
        }

        return $also;
    }

    protected function failureMessage(): string
    {
        return 'Yak could not get the key. Try again.';
    }
}
