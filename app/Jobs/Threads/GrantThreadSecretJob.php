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

    /** A card that stays open asks again, so it keeps nothing of a key that was not shared. */
    private function forgetPasted(): void
    {
        ThreadSecretRequest::query()->whereKey($this->requestId)->where('state', 'open')->update(['approval' => null]);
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

        $read = ['value' => $approval['value'] ?? '', 'username' => $approval['username'] ?? null];

        if ($approval['source'] === '1password') {
            $run->heartbeat('Getting the key from 1Password');
            $vault = OnePasswordVault::query()->where('user_id', $card->user_id)->first();

            try {
                $read = app(OnePassword::class)->read($vault ?? throw OnePasswordFailed::because('token'), (string) ($approval['item_id'] ?? ''), (string) ($approval['field_id'] ?? ''));
            } catch (OnePasswordFailed $failure) {
                throw ThreadActionRefused::because('one_password_' . $failure->reason, $failure->getMessage());
            }
        }

        $value = SecretValue::clean($read['value']);
        $problem = SecretValue::problem($value, $approval['hosts'] !== []);

        if ($problem !== null) {
            throw ThreadActionRefused::because('secret_unusable', $problem);
        }

        $secret = app(ThreadSecrets::class)->grant($card, $value, $read['username']);
        $run->succeed();

        if ($secret === null) {
            return;
        }

        app(SandboxSecrets::class)->ensureFamily($secret->root_thread_id);
        ThreadPageRevision::bump($card->thread_id);
        app(ConnectionReadyTurn::class)->startAfterSecret($card->refresh());
    }

    protected function failureMessage(): string
    {
        return 'Yak could not get the key. Try again.';
    }
}
