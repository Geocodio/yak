<?php

namespace App\Support\Changelog;

/**
 * The lucide icon names a feature entry may use, in kebab case.
 */
final class ChangelogIcons
{
    /** @var list<string> */
    public const array ALLOWED = [
        'sparkles', 'layout-panel-top', 'lock', 'link', 'git-pull-request',
        'message-circle-question', 'bell', 'mail', 'zap', 'search', 'shield-check',
        'users', 'git-branch', 'eye', 'play', 'file-text', 'bot', 'calendar-clock',
        'gauge', 'terminal', 'workflow', 'wand-sparkles', 'list-checks', 'refresh-cw', 'laptop-minimal', 'lightbulb',
    ];
}
