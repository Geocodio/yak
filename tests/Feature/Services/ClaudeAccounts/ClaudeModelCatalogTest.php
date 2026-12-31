<?php

use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadCommands;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['yak.threads.auth_proxy_url' => 'http://proxy.test:8787']);
    $this->catalog = fn (): ClaudeModelCatalog => app(ClaudeModelCatalog::class);
    $this->item = fn (string $id, string $name, string $createdAt = '2026-02-01T00:00:00Z', array $more = []): array => ['type' => 'model', 'id' => $id, 'display_name' => $name, 'created_at' => $createdAt, ...$more];
    $this->page = fn (array $data, ?string $next = null) => Http::response(['data' => $data, 'has_more' => $next !== null, 'last_id' => $next]);
    $this->cached = fn (array ...$models) => Cache::forever(ClaudeModelCatalog::CACHE_KEY, array_map(fn (array $model): array => [
        'id' => $model[0], 'family' => explode('-', $model[0])[1], 'label' => $model[0], 'createdAt' => $model[1], ...(isset($model[2]) ? ['efforts' => $model[2]] : []),
    ], $models));
});

it('fetches every page through the proxy, drops unknown families and reads the efforts', function () {
    ClaudeAccount::factory()->system()->default()->create();
    $supported = ['supported' => true];
    Http::fake([
        'proxy.test:8787/v1/models?limit=1000' => ($this->page)([
            ($this->item)('claude-opus-5-5', 'Claude Opus 5.5', '2026-05-01T00:00:00Z', ['capabilities' => ['effort' => ['supported' => true, 'low' => $supported, 'medium' => $supported, 'high' => $supported, 'xhigh' => ['supported' => false], 'max' => $supported]]]),
            ($this->item)('gpt-5-opus', 'GPT 5', '2026-05-01T00:00:00Z'),
        ], next: 'claude-opus-5-5'),
        'proxy.test:8787/v1/models?limit=1000&after_id=claude-opus-5-5' => ($this->page)([
            ($this->item)('claude-opus-5', 'Claude Opus 5'),
            ($this->item)('claude-sonnet-5-5', 'Claude Sonnet 5.5', '2026-05-01T00:00:00Z'),
            ($this->item)('claude-haiku-5-5', 'Claude Haiku 5.5', '2026-01-01T00:00:00Z', ['capabilities' => ['effort' => ['supported' => false]]]),
            ($this->item)('claude-mystery-1', 'Claude Mystery 1'),
        ]),
    ]);
    $all = ['low', 'medium', 'high', 'xhigh', 'max'];
    $catalog = ($this->catalog)();

    expect($catalog->refresh())->toBeTrue();

    $entries = $catalog->entries();
    expect(array_column($entries, 'id'))->toBe(['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-opus-5', 'claude-haiku-5-5'])
        ->and($entries[0])->toMatchArray(['label' => 'Opus 5.5', 'family' => 'opus', 'isLatestInFamily' => true, 'description' => 'For complex work and everyday tasks'])
        ->and($entries[2]['isLatestInFamily'])->toBeFalse()
        ->and(array_column($entries, 'efforts'))->toBe([['low', 'medium', 'high', 'max'], $all, $all, []])
        ->and($catalog->families()[0]['latest']['efforts'])->toBe(['low', 'medium', 'high', 'max']);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('anthropic-beta', 'oauth-2025-04-20') && str_starts_with($request->header('Authorization')[0], 'Bearer yakph-'));
});

it('keeps the last good list when a fetch fails', function () {
    ClaudeAccount::factory()->system()->default()->create();
    Http::fake(['proxy.test:8787/*' => Http::sequence()
        ->push(['data' => [($this->item)('claude-opus-9', 'Claude Opus 9')]])
        ->push(['error' => 'nope'], 500)
        ->push(['data' => []])]);

    expect(($this->catalog)()->refresh())->toBeTrue()
        ->and(($this->catalog)()->refresh())->toBeFalse()
        ->and(($this->catalog)()->refresh())->toBeFalse()
        ->and(array_column(($this->catalog)()->entries(), 'id'))->toBe(['claude-opus-9']);
});

it('lists one row per family in order with older versions under it', function () {
    ($this->cached)(['claude-haiku-5-5', '2026-05-01'], ['claude-opus-5-5', '2026-05-01'], ['claude-opus-5', '2026-02-01']);
    $all = ['low', 'medium', 'high', 'xhigh', 'max'];

    $families = ($this->catalog)()->families();

    expect(array_column($families, 'family'))->toBe(['opus', 'haiku'])
        ->and($families[0]['latest'])->toBe(['value' => 'opus', 'label' => 'claude-opus-5-5', 'description' => 'For complex work and everyday tasks', 'efforts' => $all])
        ->and($families[0]['older'])->toBe([['value' => 'claude-opus-5', 'label' => 'claude-opus-5', 'efforts' => $all]])
        ->and($families[1]['older'])->toBe([]);
});

it('falls back to the seed list before any fetch has succeeded', function () {
    expect(array_column(($this->catalog)()->entries(), 'id'))->toEqualCanonicalizing(['claude-fable-5-2', 'claude-opus-5-6', 'claude-sonnet-5-6', 'claude-haiku-5-5'])
        ->and(array_column(($this->catalog)()->families(), 'family'))->toBe(['opus', 'fable', 'sonnet', 'haiku']);
});

it('resolves an alias to the newest id and passes anything else through', function () {
    ($this->cached)(['claude-opus-5', '2026-02-01'], ['claude-opus-5-5', '2026-05-01']);

    expect(($this->catalog)()->resolve('opus'))->toBe('claude-opus-5-5')
        ->and(($this->catalog)()->resolve('claude-opus-5'))->toBe('claude-opus-5')
        ->and(($this->catalog)()->resolve('haiku'))->toBe('haiku');
});

it('accepts family aliases and known ids and rejects the rest', function () {
    ($this->cached)(['claude-opus-5', '2026-02-01']);
    $passes = fn (string $value): bool => validator(['model' => $value], ['model' => [ClaudeModelCatalog::rule()]])->passes();

    expect($passes('sonnet'))->toBeTrue()
        ->and($passes('fable'))->toBeTrue()
        ->and($passes('claude-opus-5'))->toBeTrue()
        ->and($passes('gpt-4'))->toBeFalse();
});

it('clamps an effort to the highest supported level at or below it', function () {
    ($this->cached)(['claude-opus-5-5', '2026-05-01', ['low', 'high']], ['claude-haiku-5-5', '2026-05-01', []]);
    $catalog = ($this->catalog)();

    expect($catalog->clampEffort('opus', 'xhigh'))->toBe('high')
        ->and($catalog->clampEffort('opus', 'medium'))->toBe('low')
        ->and($catalog->clampEffort('claude-opus-5-5', 'high'))->toBe('high')
        ->and($catalog->clampEffort('haiku', 'high'))->toBeNull()
        ->and($catalog->clampEffort('opus', null))->toBeNull();
});

it('says every current model family runs in auto mode, and an unknown model too so it fails closed', function () {
    foreach (['opus', 'fable', 'sonnet', 'haiku', 'claude-haiku-5-5', null, 'some-other-model'] as $model) {
        expect(($this->catalog)()->supportsAutoMode($model))->toBeTrue();
    }
});

it('refreshes the list every day', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'yak:refresh-claude-models'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *');
});

it('sends the newest id of the alias to the runner', function () {
    $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'model' => 'sonnet']);
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $this->mock(AuthProxyPlaceholders::class)->shouldReceive('issue')->andReturn('yakph-test');

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Go.');

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start']['model'])->toBe('claude-sonnet-5-6');
});
