<?php

use App\Models\Thread;
use App\Models\User;
use App\Services\DocsSearch;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;

/** @return list<string> the path and heading id of each result */
function docsFound(string $query, ?string $directory = null): array
{
    return array_map(
        fn (array $page): string => str_replace((string) config('docs.base_url'), '', $page['url']),
        (new DocsSearch($directory ?? base_path('tests/Fixtures/docs')))->search($query),
    );
}

function docsCopy(): string
{
    $directory = sys_get_temp_dir() . '/yak-docs-' . bin2hex(random_bytes(8));
    File::copyDirectory(base_path('tests/Fixtures/docs'), $directory);

    return $directory;
}

test('answers with one row per page, at its best section, and marks the words that match', function () {
    config(['docs.base_url' => 'https://docs.example.com/']);

    $pages = collect((new DocsSearch(base_path('tests/Fixtures/docs')))->search('usage limit'))->keyBy('title');

    expect($pages->keys()->sort()->values()->all())->toBe(['Claude accounts', 'Troubleshooting'])
        ->and($pages['Claude accounts'])->toMatchArray(['heading' => 'Usage limits', 'url' => 'https://docs.example.com/claude-accounts/#usage-limits'])
        ->and(array_slice($pages['Troubleshooting']['snippet'], 0, 5))->toBe([
            ['text' => 'The thread shows "', 'isMatch' => false],
            ['text' => 'Usage', 'isMatch' => true],
            ['text' => ' ', 'isMatch' => false],
            ['text' => 'limit', 'isMatch' => true],
            ['text' => ' reached" with a reset time & a button. Message Fix Teleporting failed…', 'isMatch' => false],
        ]);
});

test('finds a section', function (string $query, array $found) {
    expect(docsFound($query))->toBe($found);
})->with([
    'by another form of a word' => ['teleported', ['troubleshooting/#usage-limit']],
    'by a word that is half typed' => ['notificatio', ['troubleshooting/#yak_docs_url----the-docs-address']],
    'by a half-typed word that also starts a longer name' => ['resettin', ['troubleshooting/', 'claude-accounts/#add-an-account']],
    'at its subject before a word that only starts like the stem' => ['settings', ['claude-accounts/#the-schedule']],
    'by another form of a word before one that is half typed' => ['limited accoun', ['claude-accounts/#usage-limits']],
    'by its subject before a section that only has the exact form of the word' => ['scheduled', ['claude-accounts/#the-schedule', 'troubleshooting/#where-to-go-next']],
    'by a question, of which no section has every word' => ['How do I feed ferrets?', ['claude-accounts/#setup-1']],
    'at the top of a page' => ['something breaks', ['troubleshooting/']],
    'never one in a code block' => ['not a heading', ['claude-accounts/#usage-limits']],
    'never in a file that is no page' => ['mentions', []],
    'not for one character' => ['u', []],
    'not without a letter or digit' => ['"*', []],
    'with the operators of the index as words' => ['ferrets" NEAR(* -', ['claude-accounts/#setup-1']],
]);

test('searches the new text after the docs changed, and keeps one index', function () {
    $directory = docsCopy();
    $indexes = fn (): array => File::glob(storage_path('framework/cache/docs-search-' . md5($directory) . '-*'));

    try {
        expect(docsFound('walrus', $directory))->toBe([]);
        File::append("{$directory}/troubleshooting.md", "\n## Zoo\n\nA walrus.\n");

        expect(docsFound('walrus', $directory))->toBe(['troubleshooting/#zoo'])
            ->and($indexes())->toHaveCount(1);
    } finally {
        File::delete($indexes());
        File::deleteDirectory($directory);
    }
});

test('holds exactly the pages of the docs site', function () {
    preg_match_all('/\{ file: "([a-z-]+)\.md"/', File::get(base_path('docs-site/scripts/sync-docs.mjs')), $site);
    $unpublished = (new ReflectionClassConstant(DocsSearch::class, 'UNPUBLISHED'))->getValue();
    $files = array_values(array_diff(array_map(basename(...), File::glob(base_path('docs/*.md'))), $unpublished));

    expect($files)->toEqualCanonicalizing(array_map(fn (string $page): string => "{$page}.md", $site[1]))
        ->and(docsFound('teleport', base_path('docs'))[0])->toStartWith('teleport/');
});

test('the palette sends the docs, and still finds threads when the docs search fails', function () {
    $this->actingAs(User::factory()->create());
    Thread::factory()->create(['title' => 'Raise the usage limit']);
    app()->instance(DocsSearch::class, new DocsSearch(base_path('tests/Fixtures/docs')));
    $search = fn () => $this->getJson(route('palette.search', ['query' => 'usage limit']))->assertOk();

    $search()->assertJsonCount(1, 'threads')->assertJsonCount(2, 'docs');

    Exceptions::fake();
    $this->mock(DocsSearch::class)->shouldReceive('search')->andThrow(new PDOException('no such module: fts5'));

    $search()->assertJsonCount(1, 'threads')->assertJsonPath('docs', []);
    Exceptions::assertReported(PDOException::class);
});
