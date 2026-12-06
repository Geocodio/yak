<?php

use App\Services\SharedFiles\SharedFileIds;
use Dom\Element;
use Dom\HTMLDocument;

function dealBoard(): string
{
    return (string) file_get_contents(__DIR__ . '/../../Fixtures/shared-files/deal-board.html');
}

function parseBoard(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

function cardNamed(HTMLDocument $document, string $heading): Element
{
    foreach ($document->querySelectorAll('article.card') as $card) {
        if ($card->querySelector('h3')?->textContent === $heading) {
            return $card;
        }
    }

    throw new RuntimeException("No card {$heading}");
}

it('gives every element in body an id and leaves html, head, body, script and style without one', function () {
    $document = parseBoard(SharedFileIds::add(dealBoard()));

    foreach (['html', 'head', 'body', 'script', 'style', 'title', 'meta'] as $selector) {
        foreach ($document->querySelectorAll($selector) as $element) {
            expect($element->hasAttribute('data-yak-id'))->toBeFalse("{$selector} got an id");
        }
    }

    $count = 0;
    foreach ($document->querySelectorAll('body *') as $element) {
        if (in_array($element->localName, ['script', 'style', 'noscript', 'template'], true)) {
            continue;
        }
        $count++;
        expect($element->getAttribute('data-yak-id'))->toMatch('/^[A-Za-z0-9_-]{1,64}$/');
    }

    expect($count)->toBeGreaterThan(30);
});

it('keeps an id Claude wrote and never gives two elements the same id', function () {
    $html = str_replace('<h1>Deal board</h1>', '<h1 data-yak-id="page-title">Deal board</h1>', dealBoard());
    $document = parseBoard(SharedFileIds::add($html));

    expect($document->querySelector('h1')->getAttribute('data-yak-id'))->toBe('page-title');

    $ids = [];
    foreach ($document->querySelectorAll('[data-yak-id]') as $element) {
        $ids[] = $element->getAttribute('data-yak-id');
    }

    expect($ids)->toHaveCount(count(array_unique($ids)));
});

it('avoids an id that Claude already wrote on another element', function () {
    $taken = SharedFileIds::idFor(parseBoard(dealBoard())->querySelector('.tag'));
    $html = str_replace('<h1>Deal board</h1>', "<h1 data-yak-id=\"{$taken}\">Deal board</h1>", dealBoard());
    $document = parseBoard(SharedFileIds::add($html));

    $ids = [];
    foreach ($document->querySelectorAll('[data-yak-id]') as $element) {
        $ids[] = $element->getAttribute('data-yak-id');
    }

    expect($ids)->toHaveCount(count(array_unique($ids)))
        ->and($document->querySelector('h1')->getAttribute('data-yak-id'))->toBe($taken);
});

it('numbers repeated keys in document order', function () {
    $document = parseBoard(SharedFileIds::add(dealBoard()));
    $tags = $document->querySelectorAll('.tag');

    $first = $tags->item(0)->getAttribute('data-yak-id');
    $second = $tags->item(1)->getAttribute('data-yak-id');

    expect($second)->toBe($first . '-2');
});

it('gives an unchanged element the same id after a rewrite that inserts a sibling and drops every id', function () {
    $first = parseBoard(SharedFileIds::add(dealBoard()));
    $before = cardNamed($first, 'Meridian Clinics');
    $beforeIds = [$before->getAttribute('data-yak-id')];
    foreach ($before->querySelectorAll('*') as $child) {
        $beforeIds[] = $child->getAttribute('data-yak-id');
    }

    $rewritten = preg_replace('/ data-yak-id="[^"]*"/', '', SharedFileIds::add(dealBoard()));
    $rewritten = str_replace(
        '<article class="card"><h3>Meridian Clinics</h3>',
        '<article class="card"><h3>Brightside Dental</h3><p>New lead</p></article><article class="card"><h3>Meridian Clinics</h3>',
        $rewritten,
    );
    expect($rewritten)->not->toContain('data-yak-id');

    $second = parseBoard(SharedFileIds::add($rewritten));
    $after = cardNamed($second, 'Meridian Clinics');
    $afterIds = [$after->getAttribute('data-yak-id')];
    foreach ($after->querySelectorAll('*') as $child) {
        $afterIds[] = $child->getAttribute('data-yak-id');
    }

    expect($afterIds)->toBe($beforeIds)
        ->and($beforeIds[0])->toMatch('/^y[a-z0-9]+$/');
});

it('changes the id of an element whose own text changed', function () {
    $first = parseBoard(SharedFileIds::add(dealBoard()));
    $second = parseBoard(SharedFileIds::add(str_replace('Pilot with two sites', 'Pilot with five sites', dealBoard())));

    $id = fn (HTMLDocument $document): string => cardNamed($document, 'Meridian Clinics')->querySelector('p')->getAttribute('data-yak-id');

    expect($id($second))->not->toBe($id($first));
});

it('leaves the text of script and style out of an element\'s text', function () {
    $document = parseBoard(dealBoard());
    $cards = $document->querySelector('.cards');

    $text = SharedFileIds::textOf($cards);

    expect($text)->toStartWith('Northwind FreightRenewal in March')
        ->and($text)->not->toContain('cardsReady')
        ->and($text)->not->toContain('color: #123');
});

it('cuts an element\'s text at 80 characters', function () {
    $document = parseBoard('<html><body><p>' . str_repeat('word ', 40) . '</p></body></html>');

    expect(mb_strlen(SharedFileIds::textOf($document->querySelector('p'))))->toBeLessThanOrEqual(80);
});

it('returns a file over the size cap unchanged', function () {
    $html = '<html><body><p>Hello</p>' . str_repeat('x', SharedFileIds::MAX_BYTES) . '</body></html>';

    expect(SharedFileIds::add($html))->toBe($html);
});

it('is stable on its own output', function () {
    $once = SharedFileIds::add(dealBoard());

    expect(SharedFileIds::add($once))->toBe($once);
});

it('leaves the text of scripts and styles and the void elements as the file wrote them', function () {
    $html = SharedFileIds::add(dealBoard());

    expect($html)->toContain('for (var i = 1; i < 4 && i >= 0; i++) {')
        ->toContain("html += '<li class=\"followup\">Follow-up ' + i + '</li>';")
        ->toContain('.columns > .column { padding: 4px; }')
        ->not->toContain('</br>')
        ->not->toContain('</img>')
        ->not->toContain('</input>')
        ->not->toContain('&amp;&amp;')
        ->toMatch('/Call back<br data-yak-id="[^"]+">this week/')
        ->toMatch('/<img class="logo" alt="" src="[^"]+" data-yak-id="[^"]+">/');
});
