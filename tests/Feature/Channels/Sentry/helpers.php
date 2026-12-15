<?php

use App\Models\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const SENTRY_API = 'https://us.sentry.io/api/0/organizations/acme';

function configureSentryAlerts(?string $appSlug = 'yak-app'): void
{
    config()->set('yak.channels.sentry', [
        'driver' => 'sentry',
        'auth_token' => 'token',
        'webhook_secret' => 'secret',
        'org_slug' => 'acme',
        'region_url' => 'https://us.sentry.io',
        'app_slug' => $appSlug,
    ]);
}

function linkedRepository(array $attributes = []): Repository
{
    return Repository::factory()->create(['sentry_projects' => ['backend'], ...$attributes]);
}

/**
 * @return list<Request>
 */
function sentrySent(string $method, string $pathContains): array
{
    return Http::recorded()->filter(fn (array $pair): bool => $pair[0]->method() === $method && str_contains($pair[0]->url(), $pathContains))->map(fn (array $pair) => $pair[0])->values()->all();
}

function fakeSentryWorkflows(array $existing = [], int $createdId = 777): void
{
    Http::fake([
        SENTRY_API . '/detectors/*' => Http::response([['id' => '1', 'type' => 'error'], ['id' => '4046664', 'type' => 'issue_stream']]),
        SENTRY_API . '/workflows/*/' => Http::response('', 204),
        SENTRY_API . '/workflows/' => fn (Request $request) => $request->method() === 'POST'
            ? Http::response(['id' => (string) $createdId], 201)
            : Http::response($existing),
    ]);
}
