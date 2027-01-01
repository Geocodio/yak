<?php

use App\Services\Threads\Notes\NoteAnchors;

/**
 * @param  list<string>  $lines
 * @return array{repo: string, path: string, side: string, startLine: int, endLine: int, linesHash: string, lines: list<string>}
 */
function anchorAt(int $startLine, array $lines): array
{
    return ['repo' => 'acme/widgets', 'path' => 'src/a.ts', 'side' => 'new', 'startLine' => $startLine, 'endLine' => $startLine + count($lines) - 1, 'linesHash' => sha1(implode("\n", $lines)), 'lines' => $lines];
}

/**
 * @param  array<int, string>  $placed  one-based line number to text
 * @return list<string>
 */
function fileWith(array $placed, int $total = 400): array
{
    $file = array_map(fn (int $number): string => "filler {$number}", range(1, $total));

    foreach ($placed as $number => $text) {
        $file[$number - 1] = $text;
    }

    return $file;
}

it('keeps an anchor whose lines are unchanged', function () {
    $anchor = anchorAt(10, ['alpha', 'beta']);

    expect(NoteAnchors::relocateCode($anchor, fileWith([10 => 'alpha', 11 => 'beta'])))->toBe($anchor);
});

it('moves an anchor whose lines moved down by 3', function () {
    $moved = NoteAnchors::relocateCode(anchorAt(10, ['alpha', 'beta']), fileWith([13 => 'alpha', 14 => 'beta']));

    expect($moved['startLine'])->toBe(13)->and($moved['endLine'])->toBe(14)->and($moved['lines'])->toBe(['alpha', 'beta']);
});

it('picks the nearest of two matches and the earlier on a tie', function () {
    $nearest = NoteAnchors::relocateCode(anchorAt(50, ['alpha']), fileWith([20 => 'alpha', 55 => 'alpha']));
    $tie = NoteAnchors::relocateCode(anchorAt(50, ['alpha']), fileWith([45 => 'alpha', 55 => 'alpha']));

    expect($nearest['startLine'])->toBe(55)->and($tie['startLine'])->toBe(45);
});

it('answers null when the lines were rewritten', function () {
    expect(NoteAnchors::relocateCode(anchorAt(10, ['alpha', 'beta']), fileWith([10 => 'alpha', 11 => 'changed'])))->toBeNull();
});

it('answers null when the match is beyond 200 lines', function () {
    expect(NoteAnchors::relocateCode(anchorAt(10, ['alpha']), fileWith([211 => 'alpha'], 500)))->toBeNull()
        ->and(NoteAnchors::relocateCode(anchorAt(10, ['alpha']), fileWith([210 => 'alpha'], 500))['startLine'])->toBe(210);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array{artifactId: string, fileName: string, version: int, yakId: ?string, selector: string, tag: string, text: string, elementPath: ?string, claudeYakId: ?string}
 */
function elementAnchor(array $overrides = []): array
{
    return $overrides + ['artifactId' => '01HXFILE', 'fileName' => 'board.html', 'version' => 1, 'yakId' => 'ycard1', 'selector' => '[data-yak-id="ycard1"]', 'tag' => 'div', 'text' => 'Meridian Clinics', 'elementPath' => 'body > div:nth-of-type(2)', 'claudeYakId' => null];
}

const BOARD = '<html><head></head><body><div data-yak-id="ycard0">Northwind Freight</div><div data-yak-id="ycard1">Meridian Clinics Renewal in March</div></body></html>';

it('finds the element by its id', function () {
    $moved = NoteAnchors::relocateSharedFile(elementAnchor(), BOARD);

    expect($moved)->toBe(elementAnchor());
});

it('finds it by text when the id is gone', function () {
    $html = '<html><body><section><div data-yak-id="ynew">Meridian Clinics Renewal in March</div></section></body></html>';

    $moved = NoteAnchors::relocateSharedFile(elementAnchor(), $html);

    expect($moved['yakId'])->toBe('ynew')->and($moved['selector'])->toBe('[data-yak-id="ynew"]')->and($moved['version'])->toBe(1);
});

it('returns null when the element is gone', function () {
    expect(NoteAnchors::relocateSharedFile(elementAnchor(), '<html><body><div data-yak-id="ycard0">Northwind Freight</div></body></html>'))->toBeNull();
});

it('does not take an id whose text changed', function () {
    $html = '<html><body><div data-yak-id="ycard1">Harbor Supply</div></body></html>';

    expect(NoteAnchors::relocateSharedFile(elementAnchor(), $html))->toBeNull();
});

it('treats an invalid selector as no match', function () {
    $html = '<html><body><div>Meridian Clinics Renewal</div></body></html>';

    $moved = NoteAnchors::relocateSharedFile(elementAnchor(['yakId' => null, 'selector' => 'div[[[']), $html);

    expect($moved)->not->toBeNull()->and($moved['yakId'])->toBeNull();
});

it('does not guess an element for an anchor with no text', function () {
    $html = '<html><body><button>Save</button></body></html>';

    expect(NoteAnchors::relocateSharedFile(elementAnchor(['yakId' => null, 'selector' => 'main > button', 'tag' => 'button', 'text' => '']), $html))->toBeNull();
});

it('finds an element with no text by its selector', function () {
    $html = '<html><body><main><button>Save</button></main></body></html>';

    $moved = NoteAnchors::relocateSharedFile(elementAnchor(['yakId' => null, 'selector' => 'main > button', 'tag' => 'button', 'text' => '']), $html);

    expect($moved['selector'])->toBe('main > button');
});

it('takes the element\'s path from the new version and names the id only when Claude\'s own file has it', function () {
    $kept = '<html><body><header data-yak-id="yhead">Top</header><section data-yak-id="ysec"><div data-yak-id="ycard1">Meridian Clinics Renewal in March</div></section></body></html>';
    $claudesOwn = '<html><body><header>Top</header><section><div data-yak-id="ycard1">Meridian Clinics Renewal in March</div></section></body></html>';

    $withoutClaudesId = NoteAnchors::relocateSharedFile(elementAnchor(), $kept, str_replace(' data-yak-id="ycard1"', '', $claudesOwn));
    $withClaudesId = NoteAnchors::relocateSharedFile(elementAnchor(), $kept, $claudesOwn);

    expect($withoutClaudesId['elementPath'])->toBe('body > section:nth-of-type(1) > div:nth-of-type(1)')
        ->and($withoutClaudesId['claudeYakId'])->toBeNull()
        ->and($withClaudesId['claudeYakId'])->toBe('ycard1');
});
