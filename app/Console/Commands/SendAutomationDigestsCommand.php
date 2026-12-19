<?php

namespace App\Console\Commands;

use App\Models\Automation;
use App\Models\DigestPreference;
use App\Models\User;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationDigestThread;
use App\Services\Automations\AutomationNotice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('automations:send-digests')]
#[Description('Send each person the digest of their automations at their chosen time')]
/**
 * Runs every 15 minutes. A person gets one digest a day, in the first run after their time, as a private Yak thread and a push, then by Slack or email as they chose with a signed link to it. No agent turn runs for it: what runs wrote
 * is shown as text, never given to an agent as instructions. A day with nothing to say sends nothing.
 *
 * Owner: ledger
 */
class SendAutomationDigestsCommand extends Command
{
    public function handle(AutomationDigest $digest, AutomationNotice $notice, AutomationDigestThread $threads): int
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
                    $thread = $threads->create($person, $digest->markdown($content));
                    $summary = $digest->summary($content) . ' ' . $digest->openUrl(null, $thread);

                    $notice->deliverDigest($person, $summary, $thread, $preference->channel === 'yak' ? 'email' : $preference->channel);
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
}
