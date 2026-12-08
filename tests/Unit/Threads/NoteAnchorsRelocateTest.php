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
