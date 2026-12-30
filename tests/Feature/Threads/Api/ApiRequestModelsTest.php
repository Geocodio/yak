<?php

use App\Enums\ApiResponseState;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\ThreadNote;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

it('removes requests and responses with the thread', function (): void {
    $response = ThreadApiResponse::factory()->create();

    Thread::withoutGlobalScopes()->findOrFail($response->thread_id)->delete();

    expect(ThreadApiRequest::count())->toBe(0)->and(ThreadApiResponse::count())->toBe(0);
});

it('removes responses with their request and keeps a copy of the request', function (): void {
    $source = ThreadApiResponse::factory()->create()->request;
    $copy = ThreadApiRequest::factory()->create(['thread_id' => $source->thread_id, 'source_request_id' => $source->id]);

    expect($copy->source->is($source))->toBeTrue();

    $source->delete();

    expect(ThreadApiResponse::count())->toBe(0)->and($copy->fresh()->source_request_id)->toBeNull();
});

it('keeps the request and response rows when their user is deleted', function (): void {
    $user = User::factory()->create();
    $request = ThreadApiRequest::factory()->create(['created_by_user_id' => $user->id]);
    $response = ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'sent_by_user_id' => $user->id]);

    $user->delete();

    expect($request->fresh()->created_by_user_id)->toBeNull()->and($response->fresh()->sent_by_user_id)->toBeNull();
});

it('gives each row a public id, takes the thread of the request and refuses a client key twice', function (): void {
    $request = ThreadApiRequest::factory()->create();
    $response = ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'thread_id' => Thread::factory()->create()->id]);

    expect($request->public_id)->toHaveLength(8)
        ->and($response->public_id)->toHaveLength(8)
        ->and($request->getRouteKeyName())->toBe('public_id')
        ->and($response->fresh()->thread_id)->toBe($request->thread_id)
        ->and(fn () => ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'client_key' => $response->client_key]))->toThrow(QueryException::class);
});

it('finds the first and the latest response, leaving out a send to the default branch', function (): void {
    $request = ThreadApiRequest::factory()->create();
    $responses = ThreadApiResponse::factory()->count(3)->create(['thread_api_request_id' => $request->id]);
    $base = ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'code_fingerprint' => 'base:abc']);

    expect($request->firstResponse->is($responses->first()))->toBeTrue()
        ->and($request->latestResponse->is($responses->last()))->toBeTrue()
        ->and($request->responses->first()->is($base))->toBeTrue();
});

it('keeps the 10 newest responses, and the first one of a request made by Claude', function (string $createdBy, array $gone): void {
    $request = ThreadApiRequest::factory()->create(['created_by' => $createdBy]);
    $responses = ThreadApiResponse::factory()->count(12)->create(['thread_api_request_id' => $request->id]);

    $request->trimResponses();

    expect($responses->pluck('id')->diff($request->responses()->pluck('id'))->keys()->all())->toBe($gone);
})->with([
    'a person' => ['person', [0, 1]],
    'Claude' => ['yak', [1]],
]);

it('keeps an old response that a note points to or that has not finished', function (): void {
    $request = ThreadApiRequest::factory()->create();
    $unfinished = ThreadApiResponse::factory()->inState(ApiResponseState::Sending)->create(['thread_api_request_id' => $request->id]);
    $responses = ThreadApiResponse::factory()->count(13)->create(['thread_api_request_id' => $request->id]);
    ThreadNote::factory()->create(['thread_id' => $request->thread_id, 'anchor' => ['responseId' => $responses[0]->public_id]]);
    ThreadNote::factory()->create(['thread_id' => $request->thread_id, 'number' => 2, 'anchor' => ['responseId' => $responses[1]->id]]);

    $request->trimResponses();

    expect($request->responses()->count())->toBe(13)
        ->and($unfinished->fresh())->not->toBeNull()
        ->and($responses[0]->fresh())->not->toBeNull()
        ->and($responses[1]->fresh())->not->toBeNull()
        ->and($responses[2]->fresh())->toBeNull();
});

it('runs the migrations twice and finishes a half-made table', function (): void {
    $paths = glob(database_path('migrations/2026_12_31_0000{28,29,30}_*.php'), GLOB_BRACE);

    Schema::table('thread_api_responses', fn ($table) => $table->dropUnique(['thread_id', 'client_key']));
    Schema::table('thread_api_responses', fn ($table) => $table->dropForeign(['sent_by_user_id']));
    Schema::table('threads', fn ($table) => $table->dropColumn('code_fingerprint'));

    foreach ([...$paths, ...$paths] as $path) {
        (require $path)->up();
    }

    expect(Schema::hasColumn('threads', 'code_fingerprint'))->toBeTrue()
        ->and(collect(Schema::getForeignKeys('thread_api_responses'))->contains(fn (array $key): bool => $key['columns'] === ['sent_by_user_id']))->toBeTrue()
        ->and(collect(Schema::getIndexes('thread_api_responses'))->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['thread_id', 'client_key']))->toBeTrue();
});
