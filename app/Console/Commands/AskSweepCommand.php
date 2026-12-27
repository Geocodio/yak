<?php

namespace App\Console\Commands;

use App\Models\AskMessage;
use App\Models\AskSandbox;
use App\Models\AskSession;
use App\Services\Ask\AskRoom;
use App\Services\Ask\AskSandboxes;
use App\Services\Ask\AskSessions;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:ask-sweep')]
#[Description('Delete old questions of Ask Yak, end quiet sessions and put its sandboxes to sleep')]
class AskSweepCommand extends Command
{
    public function handle(AskSessions $sessions, AskSandboxes $sandboxes, AskRoom $room): int
    {
        AskMessage::query()->where('created_at', '<=', now()->subDays((int) config('yak.ask.keep_days')))->delete();
        AskSession::query()->where('ended_at', '<=', now()->subDay())->delete();

        // After it is turned off, this goes on until everything that it left on the host is gone.
        if (! config('yak.ask.enabled') && AskSession::query()->doesntExist() && AskSandbox::query()->doesntExist()) {
            return self::SUCCESS;
        }

        rescue(fn () => $sessions->sweep());
        rescue(fn () => $sandboxes->sweep());
        rescue(fn () => $room->deleteOld());

        return self::SUCCESS;
    }
}
