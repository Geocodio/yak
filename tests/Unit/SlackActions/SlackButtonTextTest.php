<?php

use App\Channels\Slack\BlockFormatter;
use App\Channels\Slack\CoOwnerBlocks;
use App\Models\YakTask;

it('turns Markdown bold and links into Slack mrkdwn, also in the fallback text', function (): void {
    expect(BlockFormatter::mrkdwn('**bold** and [link](https://example.com)'))->toBe('*bold* and <https://example.com|link>')
        ->and(BlockFormatter::fallbackText('**Done!** [PR](https://github.com/a/b/pull/1)'))->toBe('*Done!* <https://github.com/a/b/pull/1|PR>');
});

it('reads a button value with a pipe in the label, or with no usable content', function (): void {
    expect(BlockFormatter::parseClarificationButtonValue('42|acme/web|v2'))->toBe(['taskId' => 42, 'questionId' => null, 'label' => 'acme/web|v2'])
        ->and(BlockFormatter::parseClarificationButtonValue('{"task":"x"}'))->toBe(['taskId' => 0, 'questionId' => null, 'label' => '']);
});

it('reads the action ids of the early warning', function (string $actionId, ?array $expected): void {
    expect(CoOwnerBlocks::parseEarlyWarningAction($actionId))->toBe($expected);
})->with([
    ['yak_coowner_tag:12', ['kind' => 'tag', 'taskId' => 12]],
    ['yak_coowner_decline:3', ['kind' => 'decline', 'taskId' => 3]],
    ['yak_coowner_tag:x', null],
    ['yak_coowner_approve', null],
]);

it('builds the early warning with a picker, a decline button and the note that it is a guess', function (): void {
    $task = new YakTask;
    $task->id = 12;
    $warning = ['areas' => [['name' => 'API response pipeline', 'risk' => 'high'], ['name' => 'Billing', 'risk' => 'critical']], 'repoName' => 'acme/web', 'fallbackName' => 'Ada'];

    $blocks = CoOwnerBlocks::earlyWarning($task, $warning);

    expect($blocks[0]['text']['text'])->toBe("On it. Heads up: this will likely touch API response pipeline (high risk) and Billing (critical risk), so it'll need a co-owner before I open a PR. Want to tag someone now? Anyone with write access to acme/web can do it.")
        ->and($blocks[1]['elements'][0])->toMatchArray(['type' => 'users_select', 'action_id' => 'yak_coowner_tag:12'])
        ->and($blocks[1]['elements'][0]['placeholder']['text'])->toBe('Pick a co-owner')
        ->and($blocks[1]['elements'][1]['action_id'])->toBe('yak_coowner_decline:12')
        ->and($blocks[1]['elements'][1]['text']['text'])->toBe('No thanks, ask Ada later')
        ->and($blocks[2]['elements'][0]['text'])->toBe('Working on it now · this is a guess based on your request')
        ->and(CoOwnerBlocks::earlyWarning($task, [...$warning, 'fallbackName' => null])[1]['elements'][1]['text']['text'])->toBe('No thanks, ask later');
});

it('drops the controls after a pick or a decline and escapes every name', function (): void {
    $warning = ['areas' => [['name' => 'A<b>', 'risk' => 'high']], 'repoName' => 'o/<r>', 'fallbackName' => 'Ada<x>'];

    $tagged = CoOwnerBlocks::earlyWarningTagged($warning, 'Sam <Lee> & co');
    $declined = CoOwnerBlocks::earlyWarningDeclined($warning);

    expect(array_column($tagged, 'type'))->toBe(['section', 'context'])
        ->and($tagged[0]['text']['text'])->toContain('A&lt;b&gt; (high risk)', 'o/&lt;r&gt;')
        ->toEndWith("\n\n@Sam &lt;Lee&gt; &amp; co will be asked if the change is held.")
        ->and(array_column($declined, 'type'))->toBe(['section', 'context'])
        ->and($declined[0]['text']['text'])->toEndWith("\n\nYak will ask Ada&lt;x&gt; if the change is held.");
});

it('keeps a long area list under the section limit and words a pick without a name', function (): void {
    $warning = ['areas' => array_map(fn (int $i): array => ['name' => str_repeat('x', 100) . $i, 'risk' => 'h<i>'], range(1, 60)), 'repoName' => 'o/r', 'fallbackName' => null];

    $text = CoOwnerBlocks::earlyWarningTagged($warning, '')[0]['text']['text'];

    expect($text)->toEndWith('Your co-owner will be asked if the change is held.')->toContain('h&lt;i&gt; risk', '…')
        ->and(strlen($text))->toBeLessThan(3000);
});
