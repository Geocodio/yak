<?php

use App\Services\Threads\Notes\NoteAnchors;

/**
 * @param  array<string, mixed>  $overrides
 * @return array{artifactId: string, fileName: string, version: int, yakId: ?string, selector: string, tag: string, text: string}
 */
function elementAnchor(array $overrides = []): array
{
    return $overrides + ['artifactId' => '01HXFILE', 'fileName' => 'board.html', 'version' => 1, 'yakId' => 'ycard1', 'selector' => '[data-yak-id="ycard1"]', 'tag' => 'div', 'text' => 'Meridian Clinics'];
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
