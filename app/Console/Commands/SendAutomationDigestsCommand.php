<?php

namespace App\Console\Commands;

use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Models\Automation;
use App\Models\DigestPreference;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationNotice;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Threads\ThreadStarter;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('automations:send-digests')]
#[Description('Send each person the digest of their automations at their chosen time')]
/**
 * Runs every 15 minutes. A person gets one digest a day, in the first run after their time, as a private Yak thread
 * and then by Slack or email as they chose. A day with nothing to say sends nothing.
 *
 * Owner: ledger
 */
class SendAutomationDigestsCommand extends Command
{
    public function handle(AutomationDigest $digest, AutomationNotice $notice, ThreadStarter $starter, ClaudeAccountResolver $accounts): int
    {
        foreach ($this->people() as $person) {
            $preference = DigestPreference::query()->firstOrCreate(['user_id' => $person->id]);
            $local = CarbonImmutable::now($preference->timezone ?? config('app.timezone'));

            if (! $preference->is_enabled || $local->format('H:i') < $preference->send_at || $preference->last_sent_on?->toDateString() === $local->toDateString()) {
                continue;
            }

            // The claim is one update: two overlapping runs of the command send once.
            $claimed = DigestPreference::query()->whereKey($preference->id)->where(fn ($query) => $query->whereNull('last_sent_on')->orWhere('last_sent_on', '!=', $local->toDateString()))->update(['last_sent_on' => $local->toDateString()]);

            if ($claimed === 0) {
                continue;
            }

            try {
                $content = $digest->build($person, now()->subDay());

                if (! $digest->isEmpty($content)) {
                    $this->deliver($person, $preference->channel, $digest->summary($content), $digest->markdown($content), $notice, $starter, $accounts);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Everybody who has a say in an automation, and everybody who set a preference.
     *
     * @return iterable<User>
     */
    private function people(): iterable
    {
        $ids = Automation::query()->where('is_draft', false)->get(['created_by_user_id', 'tell_user_ids'])
            ->flatMap(fn (Automation $automation): array => [$automation->created_by_user_id, ...$automation->tell_user_ids])
            ->merge(DigestPreference::query()->pluck('user_id'))
            ->filter()->unique()->values();

        return User::query()->whereIn('id', $ids)->get();
    }

    private function deliver(User $person, string $channel, string $summary, string $markdown, AutomationNotice $notice, ThreadStarter $starter, ClaudeAccountResolver $accounts): void
    {
        $thread = null;

        try {
            $resolved = $accounts->forNewThread($person, Repository::workspace()->slug, null, null);
            $thread = $starter->start($person, Repository::workspace()->slug, TaskMode::Research, "{$summary}\n\nThis is the daily digest of the automations of {$person->name}. Show it as it is, and answer questions about it.\n\n{$markdown}", $resolved->account?->id, $resolved->model, effort: $resolved->effort, source: ThreadSource::Automation, visibility: ThreadVisibility::Private);
        } catch (Throwable $exception) {
            report($exception);
        }

        $notice->deliverDigest($person, $thread === null ? "{$summary}\n\n{$markdown}" : $summary . ' ' . route('threads.show', $thread), $thread, $thread === null && $channel === 'yak' ? 'email' : $channel);
    }
}
