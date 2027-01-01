<?php

namespace App\Enums;

/** The work of the whole team that an admin routes to a Claude account. The threads a person starts are their own choice. */
enum ClaudeAccountWork: string
{
    case Reviews = 'reviews';
    /** Threads Yak opens by itself: CI failures, flaky tests, Sentry issues and broken previews. */
    case Observations = 'observations';
    case Setup = 'setup';

    public static function forMode(TaskMode $mode): self
    {
        return in_array($mode, TaskMode::reviewWork(), true) ? self::Reviews : self::Setup;
    }
}
