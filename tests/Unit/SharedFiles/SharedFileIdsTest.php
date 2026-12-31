<?php

use App\Services\SharedFiles\SharedFileIds;
use Dom\Element;
use Dom\HTMLDocument;
use Symfony\Component\Process\Process;

function dealBoard(): string
{
    return (string) file_get_contents(__DIR__ . '/../../Fixtures/shared-files/deal-board.html');
}

/** The deal board with ids, from the pass in this process. `add` runs the same pass in a child, which one test checks. */
function dealBoardWithIds(?string $html = null): string
{
    return SharedFileIds::addInThisProcess($html ?? dealBoard());
}

/** Processor time of this process and its children. A busy machine does not stretch it, as it stretches time on a clock. */
function sharedFileProcessorSeconds(): float
{
    $seconds = 0.0;

    // 0 is this process, 1 its finished children: `add` does its work in one.
    foreach ([getrusage(0), getrusage(1)] as $usage) {
        $seconds += $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    }

    return $seconds;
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
    $document = parseBoard(dealBoardWithIds());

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
    $document = parseBoard(dealBoardWithIds($html));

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
    $document = parseBoard(dealBoardWithIds($html));

    $ids = [];
    foreach ($document->querySelectorAll('[data-yak-id]') as $element) {
        $ids[] = $element->getAttribute('data-yak-id');
    }

    expect($ids)->toHaveCount(count(array_unique($ids)))
        ->and($document->querySelector('h1')->getAttribute('data-yak-id'))->toBe($taken);
});

it('numbers repeated keys in document order', function () {
    $document = parseBoard(dealBoardWithIds());
    $tags = $document->querySelectorAll('.tag');

    $first = $tags->item(0)->getAttribute('data-yak-id');
    $second = $tags->item(1)->getAttribute('data-yak-id');

    expect($second)->toBe($first . '-2');
});

it('gives an unchanged element the same id after a rewrite that inserts a sibling and drops every id', function () {
    $first = parseBoard(dealBoardWithIds());
    $before = cardNamed($first, 'Meridian Clinics');
    $beforeIds = [$before->getAttribute('data-yak-id')];
    foreach ($before->querySelectorAll('*') as $child) {
        $beforeIds[] = $child->getAttribute('data-yak-id');
    }

    $rewritten = preg_replace('/ data-yak-id="[^"]*"/', '', dealBoardWithIds());
    $rewritten = str_replace(
        '<article class="card"><h3>Meridian Clinics</h3>',
        '<article class="card"><h3>Brightside Dental</h3><p>New lead</p></article><article class="card"><h3>Meridian Clinics</h3>',
        $rewritten,
    );
    expect($rewritten)->not->toContain('data-yak-id');

    $second = parseBoard(dealBoardWithIds($rewritten));
    $after = cardNamed($second, 'Meridian Clinics');
    $afterIds = [$after->getAttribute('data-yak-id')];
    foreach ($after->querySelectorAll('*') as $child) {
        $afterIds[] = $child->getAttribute('data-yak-id');
    }

    expect($afterIds)->toBe($beforeIds)
        ->and($beforeIds[0])->toMatch('/^y[a-z0-9]+$/');
});

it('changes the id of an element whose own text changed', function () {
    $first = parseBoard(dealBoardWithIds());
    $second = parseBoard(dealBoardWithIds(str_replace('Pilot with two sites', 'Pilot with five sites', dealBoard())));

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

    expect(SharedFileIds::textOf($document->querySelector('p')))->toBe(str_repeat('word ', 16));
});

it('gives the same ids in a child process as in this one', function () {
    expect(SharedFileIds::add(dealBoard()))->toBe(dealBoardWithIds());
});

it('derives an id from the tag, the attributes and the text, not from their order, style or handlers', function () {
    $id = fn (string $body): string => SharedFileIds::idFor(parseBoard("<html><body>{$body}</body></html>")->body->firstElementChild);
    $plain = $id('<p class="a" title="t">Hi</p>');

    expect($id('<p title="t" style="color: red" onclick="go()" data-yak-id="x" class="a">Hi</p>'))->toBe($plain)
        ->and($id('<p class="b" title="t">Hi</p>'))->not->toBe($plain)
        ->and($id('<div class="a" title="t">Hi</div>'))->not->toBe($plain);
});

it('writes the place of an element as nth-of-type steps from body', function () {
    $document = parseBoard('<html><body><div></div><p></p><div><span></span><b></b><span>x</span></div></body></html>');

    expect(SharedFileIds::pathOf($document->querySelector('span:last-child')))->toBe('body > div:nth-of-type(2) > span:nth-of-type(2)')
        ->and(SharedFileIds::pathOf($document->body))->toBe('body');
});

it('finds an id only as the whole value of a data-yak-id attribute', function (string $html, bool $expected) {
    expect(SharedFileIds::hasId($html, 'y1'))->toBe($expected);
})->with([
    'double quotes' => ['<p data-yak-id="y1">', true],
    'single quotes' => ["<p data-yak-id='y1'>", true],
    'no quotes' => ['<p data-yak-id=y1>', true],
    'a longer id' => ['<p data-yak-id="y12">', false],
    'another attribute' => ['<p id="y1">', false],
]);

it('parses a tree at the element cap and refuses one past it', function () {
    // html, head and body are three of the elements.
    $file = fn (int $count): string => '<html><body>' . str_repeat('<i></i>', $count) . '</body></html>';

    expect(SharedFileIds::parse($file(SharedFileIds::MAX_ELEMENTS - 3)))->not->toBeNull()
        ->and(SharedFileIds::parse($file(SharedFileIds::MAX_ELEMENTS - 2)))->toBeNull();
});

it('parses a tree at the depth cap and refuses one past it', function () {
    // html and body are the two levels above the first div.
    $file = fn (int $count): string => '<html><body>' . str_repeat('<div>', $count) . str_repeat('</div>', $count) . '</body></html>';

    expect(SharedFileIds::parse($file(SharedFileIds::MAX_DEPTH - 1)))->not->toBeNull()
        ->and(SharedFileIds::parse($file(SharedFileIds::MAX_DEPTH)))->toBeNull();
});

it('returns a file over the size cap unchanged', function () {
    $html = '<html><body><p>Hello</p>' . str_repeat('x', SharedFileIds::MAX_BYTES) . '</body></html>';

    expect(SharedFileIds::add($html))->toBe($html);
});

it('adds ids to a file of more than 5 MB that is under the size cap', function () {
    $html = '<html><body><p>Hello</p><script>var data = "' . str_repeat('x', 6 * 1024 * 1024) . '";</script></body></html>';

    expect(SharedFileIds::add($html))->toContain('<p data-yak-id=');
});

it('raises the memory limit of this process for the work on a parsed file, and puts it back after', function () {
    $before = ini_get('memory_limit');

    try {
        // PHP refuses a limit below what the process already uses, which grows with the tests that ran before.
        ini_set('memory_limit', '500M');
        $during = SharedFileIds::withParseMemory(fn (): string => (string) ini_get('memory_limit'));
        expect($during)->toBe(SharedFileIds::PARSE_MEMORY_LIMIT)
            ->and(ini_get('memory_limit'))->toBe('500M');

        ini_set('memory_limit', '-1');
        $during = SharedFileIds::withParseMemory(fn (): string => (string) ini_get('memory_limit'));
        expect($during)->toBe('-1')
            ->and(ini_get('memory_limit'))->toBe('-1');
    } finally {
        ini_set('memory_limit', $before);
    }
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

it('gives ids to a deeply nested file under the caps within a fixed time', function () {
    $depth = SharedFileIds::MAX_DEPTH - 10;
    $html = '<html><body>' . str_repeat('<div>', $depth) . 'Deep' . str_repeat('</div>', $depth) . '</body></html>';

    $started = sharedFileProcessorSeconds();
    $result = SharedFileIds::addInThisProcess($html);

    expect(sharedFileProcessorSeconds() - $started)->toBeLessThan(2.0)
        ->and(substr_count($result, 'data-yak-id='))->toBe($depth);
});

it('gives ids to a wide file under the caps within a fixed time', function () {
    $rows = min(intdiv(SharedFileIds::MAX_ELEMENTS, 3), intdiv(SharedFileIds::MAX_TAGS, 6)) - 10;
    $html = '<html><body><table>' . str_repeat('<tr><td>Northwind</td><td>Freight</td></tr>', $rows) . '</table></body></html>';

    $started = sharedFileProcessorSeconds();
    $result = SharedFileIds::addInThisProcess($html);

    expect(sharedFileProcessorSeconds() - $started)->toBeLessThan(2.0)
        ->and(substr_count($result, 'data-yak-id='))->toBe($rows * 3 + 2);
});

it('returns a file over a cap unchanged and quickly', function (string $html) {
    $started = sharedFileProcessorSeconds();

    expect(SharedFileIds::add($html))->toBe($html)
        ->and(sharedFileProcessorSeconds() - $started)->toBeLessThan(2.0);
})->with([
    'deeper than the nesting cap' => [fn (): string => '<html><body>' . str_repeat('<div>', SharedFileIds::MAX_DEPTH + 1) . 'x</body></html>'],
    'more elements than the element cap' => [fn (): string => '<html><body>' . str_repeat('<i>x</i>', SharedFileIds::MAX_ELEMENTS + 1) . '</body></html>'],
    'twenty thousand nested elements' => [fn (): string => '<html><body>' . str_repeat('<div>', 20_000) . 'x' . str_repeat('</div>', 20_000) . '</body></html>'],
    'a table of sixty thousand rows' => [fn (): string => '<html><body><table>' . str_repeat('<tr><td>a</td><td>b</td><td>c</td><td>d</td></tr>', 60_000) . '</table></body></html>'],
]);

it('computes the same text for every element in one pass as for each element alone', function () {
    $html = '<html><body><div>  Lead <b> Meridian </b><script>no</script>' . str_repeat('<span> word </span>', 30) . '</div><p>' . str_repeat(' ', 300) . 'late text</p><ul><li></li><li> a <style>x</style> b </li></ul></body></html>';
    $parsed = SharedFileIds::parse($html);

    expect($parsed)->not->toBeNull();

    foreach ($parsed->document->querySelectorAll('body, body *') as $element) {
        expect($parsed->textOf($element))->toBe(SharedFileIds::textOf($element));
    }
});

it('stays within the default memory limit on a large table under the byte cap', function () {
    $script = 'require "vendor/autoload.php";'
        . '$html = "<html><body><table>" . str_repeat("<tr><td>Row</td><td>Lead</td><td>Northwind</td><td>Open</td></tr>", 60000) . "</table></body></html>";'
        . 'echo App\\Services\\SharedFiles\\SharedFileIds::add($html) === $html ? "unchanged" : "changed";';
    $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script], dirname(__DIR__, 3));
    $process->run();

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toBe('unchanged');
});

it('returns a copy that a process as full as a booted app can parse again at the default memory limit', function (string $build) {
    $script = 'require "vendor/autoload.php";'
        . '$heldByABootedApp = str_repeat("x", 44 * 1024 * 1024);'
        . '$html = ' . $build . ';'
        . '$copy = App\\Services\\SharedFiles\\SharedFileIds::add($html);'
        . 'App\\Services\\SharedFiles\\SharedFileIds::withParseMemory(fn () => App\\Services\\SharedFiles\\SharedFileIds::parse($copy));'
        . 'echo "parsed";';
    $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script], dirname(__DIR__, 3));
    $process->run();

    expect($process->getErrorOutput() . $process->getOutput())->toBe('parsed')
        ->and($process->getExitCode())->toBe(0);
})->with([
    'formatting tags left open in front of many blocks' => ['"<html><body><p>" . implode("", array_map(fn (int $i): string => "<b a={$i}>", range(1, 100))) . str_repeat("<p>x", 5000)'],
    'elements with many attributes' => ['"<html><body>" . str_repeat("<div " . implode(" ", array_map(fn (int $i): string => "a{$i}=1", range(1, 150))) . ">x</div>", 2000) . "</body></html>"'],
    'a small tree whose written copy parses into a large one' => ['"<form><math><mtext></form><form><mglyph><style></math><p>" . implode("", array_map(fn (int $i): string => "<b a={$i}>", range(1, 100))) . str_repeat("<p>x", 5000) . "</style></mglyph></form></mtext></math></form>"'],
]);

it('puts the memory limit back without throwing when usage is still above the earlier limit', function () {
    $before = ini_get('memory_limit');
    $ballast = null;
    $reporting = error_reporting(E_ALL);
    set_error_handler(function (int $level, string $message): bool {
        if (! (error_reporting() & $level)) {
            return false;
        }

        throw new ErrorException($message, 0, $level);
    });

    try {
        ini_set('memory_limit', '256M');
        $result = SharedFileIds::withParseMemory(function () use (&$ballast): string {
            ini_set('memory_limit', '1024M');
            $ballast = str_repeat('x', 300 * 1024 * 1024);

            return 'done';
        });

        expect($result)->toBe('done');
    } finally {
        restore_error_handler();
        error_reporting($reporting);
        $ballast = null;
        ini_set('memory_limit', $before);
    }
});

it('writes a copy with ids to the target without a process as full as a booted app holding the file', function (string $build, bool $addsIds) {
    $directory = sys_get_temp_dir() . '/yak-ids-' . bin2hex(random_bytes(4));
    mkdir($directory);
    $script = 'require "vendor/autoload.php";'
        . '$heldByABootedApp = str_repeat("x", 44 * 1024 * 1024);'
        . '$html = ' . $build . ';'
        . 'file_put_contents(' . var_export($directory . '/in.html', true) . ', $html); unset($html);'
        . '$added = App\\Services\\SharedFiles\\SharedFileIds::addToFile(' . var_export($directory . '/in.html', true) . ', ' . var_export($directory . '/out.html', true) . ');'
        . 'echo $added ? "added" : "kept";';
    $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script], dirname(__DIR__, 3));
    $process->setTimeout(120);
    $process->run();

    try {
        expect($process->getErrorOutput() . $process->getOutput())->toBe($addsIds ? 'added' : 'kept')
            ->and(filesize($directory . '/out.html'))->toBeGreaterThanOrEqual(filesize($directory . '/in.html'))
            ->and(str_contains((string) file_get_contents($directory . '/out.html'), 'data-yak-id'))->toBe($addsIds);
    } finally {
        @unlink($directory . '/in.html');
        @unlink($directory . '/out.html');
        @rmdir($directory);
    }
})->with([
    'a 30 MB file of paragraphs' => ['"<html><body>" . str_repeat("<p>" . str_repeat("word ", 1000) . "</p>", 6000) . "</body></html>"', true],
    'a file over the tag cap' => ['"<html><body>" . str_repeat("<i>x</i>", 20001) . "</body></html>"', false],
]);
