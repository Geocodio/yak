<?php

namespace App\Console\Commands;

use App\Models\DigestPreference;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationNotice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('automations:send-digests')]
#[Description('Send each person the digest of their automations at their chosen time')]
/**
 * Runs every 15 minutes. A person who chose Slack or email gets one digest a day, in the first run after their time. No agent
 * turn runs for it, and a day with nothing to say sends nothing. Inside Yak the Automations page says what waits.
 *
 * Owner: ledger
 */
class SendAutomationDigestsCommand extends Command
{
    public function handle(AutomationDigest $digest, AutomationNotice $notice): int
    {
        foreach (DigestPreference::query()->with('user')->where('is_enabled', true)->whereIn('channel', DigestPreference::CHANNELS)->get() as $preference) {
            $local = CarbonImmutable::now($preference->timezone ?? config('app.timezone'));

            if ($local->format('H:i') < $preference->send_at || $preference->last_sent_on?->toDateString() === $local->toDateString()) {
                continue;
            }

            // The claim is one update: two overlapping runs of the command send once.
            $claimed = DigestPreference::query()->whereKey($preference->id)->where(fn ($query) => $query->whereNull('last_sent_on')->orWhere('last_sent_on', '!=', $local->toDateString()))->update(['last_sent_on' => $local->toDateString()]);

            if ($claimed === 0) {
                continue;
            }

            try {
                $content = $digest->build($preference->user, now()->subDay());

                if (! $digest->isEmpty($content)) {
                    $notice->deliverDigest($preference->user, $digest->text($content), $preference->channel);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return self::SUCCESS;
    }
}
