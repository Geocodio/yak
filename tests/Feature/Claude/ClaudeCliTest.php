<?php

use App\ClaudeCli;

it('runs the cli from the shared config home, so the project config of the app is not read', function () {
    config(['yak.skills_github_token' => null, 'yak.channels.github.installation_id' => null]);

    expect(app(ClaudeCli::class)->interactiveCommand('mcp list'))
        ->toBe("cd '/home/yak' 2>/dev/null; env HOME='/home/yak' CLAUDE_CONFIG_DIR='/home/yak/.claude' claude mcp list");
});
