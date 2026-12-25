<?php

namespace Tests\Support;

use App\Models\Thread;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * Saves a page of the server for the page tests in tests/Pages, and later checks that the server still sends that shape.
 * The values are samples; the keys and their types are the contract.
 */
class SavedPage
{
    /** Fixed time and fixed sample values, so that a page that is saved again differs only in its ids and in what really changed. */
    public static function start(): void
    {
        test()->travelTo('2026-03-02 09:30:00');
        fake()->seed(1);
        // Page tests read model names, so a new model in the seed list of the app must not change a saved page.
        config(['claude-accounts.seed_models' => [
            ['id' => 'claude-fable-5-2', 'family' => 'fable', 'label' => 'Fable 5.2'],
            ['id' => 'claude-opus-5-6', 'family' => 'opus', 'label' => 'Opus 5.6'],
            ['id' => 'claude-sonnet-5-5', 'family' => 'sonnet', 'label' => 'Sonnet 5.5'],
            ['id' => 'claude-haiku-5-5', 'family' => 'haiku', 'label' => 'Haiku 5.5'],
        ]]);
        // A page that asks a program or a server of this computer would be another page on the next computer.
        Process::preventStrayProcesses();
        Http::preventStrayRequests();
    }

    /**
     * A thread page, with the answers to what the page fetches when it opens.
     *
     * @param  list<string>  $alsoFetches  further addresses, such as `route('threads.files.index', $thread)`
     */
    public static function thread(string $name, Thread $thread, array $alsoFetches = [], string $query = ''): void
    {
        $response = test()->get(route('threads.show', $thread) . $query);
        $addresses = [...array_map(fn (string $part): string => "/threads/{$thread->public_id}/{$part}", ['events', 'environment', 'diff', 'stack']), ...$alsoFetches];

        self::matches($name, $response, $addresses);
    }

    /**
     * @param  array<int|string, string>  $alsoFetches  addresses that the page fetches as JSON; a string key names the saved answer, for an address with a query
     * @param  int  $status  the status of the response; a page that says a thread is private or missing comes with 403 or 404
     * @param  array<string, string>  $optionalProps  props the page loads on a click, by name, with the address of the partial reload that loads them
     */
    public static function matches(string $name, TestResponse $response, array $alsoFetches = [], int $status = 200, array $optionalProps = []): void
    {
        $response->assertStatus($status);
        $path = base_path("tests/Fixtures/pages/{$name}.json");
        $page = $response->viewData('page');
        $actual = json_decode((string) json_encode($page), true);

        // A deferred prop is part of the saved page, so the page test shows the loaded state at once.
        foreach (array_merge(...array_values($actual['deferredProps'] ?? [[]])) as $key) {
            $actual['props'][$key] = test()->get($actual['url'], ['X-Inertia' => 'true', 'X-Inertia-Version' => $actual['version'], 'X-Inertia-Partial-Component' => $actual['component'], 'X-Inertia-Partial-Data' => $key])->assertOk()->json("props.{$key}");
        }
        unset($actual['deferredProps']);
        // The server of a page test sends every page whole, so what a browser may keep between pages is not saved.
        unset($actual['onceProps']);

        // A prop loaded on a click is part of the saved page too, so the page test can answer the partial reload.
        foreach ($optionalProps as $key => $address) {
            $actual['props'][$key] = test()->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => $actual['version'], 'X-Inertia-Partial-Component' => $actual['component'], 'X-Inertia-Partial-Data' => $key])->assertOk()->json("props.{$key}");
        }

        // The browser of a page test has no server at the address of the app: an address of the app is a path.
        $origin = rtrim(url('/'), '/');
        array_walk_recursive($actual, function (mixed &$value) use ($origin): void {
            if (is_string($value) && str_starts_with($value, $origin . '/')) {
                $value = substr($value, strlen($origin));
            }
        });

        foreach ($alsoFetches as $key => $address) {
            $actual['answers'][is_string($key) ? $key : (string) preg_replace('#^https?://[^/]+#', '', $address)] = test()->getJson($address)->assertOk()->json();
        }

        if (getenv('UPDATE_PAGE_FIXTURES') === '1') {
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }
            file_put_contents($path, json_encode([...$actual, 'savedAt' => now()->toIso8601ZuluString()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        }

        Assert::assertFileExists($path, "The saved page {$name} is missing. Run this test with UPDATE_PAGE_FIXTURES=1 to save it.");
        $saved = json_decode((string) file_get_contents($path), true);
        unset($saved['savedAt']);

        Assert::assertSame(
            self::shape($saved),
            self::shape($actual),
            "The server sends another shape than tests/Fixtures/pages/{$name}.json. Run this test with UPDATE_PAGE_FIXTURES=1, and then the page tests.",
        );
    }

    private static function shape(mixed $value, bool $isKeyedById = false): mixed
    {
        if (! is_array($value)) {
            return is_int($value) || is_float($value) ? 'number' : get_debug_type($value);
        }

        if (array_is_list($value)) {
            return array_map(self::shape(...), $value);
        }

        $shape = [];

        foreach ($value as $key => $item) {
            // A record that is keyed by an id has another key in every run. One public id in twenty has no digit to tell it by.
            $shape[$isKeyedById || preg_match('/\d/', (string) $key) === 1 ? '<id>' : $key] = self::shape($item, $key === 'turnAnchors');
        }

        ksort($shape);

        return $shape;
    }
}
