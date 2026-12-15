<?php

use App\Enums\ApiResponseState;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\ThreadNote;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

it('removes requests and responses with the thread', function () {
    $response = ThreadApiResponse::factory()->create();
    $thread = Thread::withoutGlobalScopes()->findOrFail($response->thread_id);

    $thread->delete();

    expect(ThreadApiRequest::count())->toBe(0)->and(ThreadApiResponse::count())->toBe(0);
});

it('removes responses with their request', function () {
    $response = ThreadApiResponse::factory()->create();

    $response->request->delete();

    expect(ThreadApiResponse::count())->toBe(0);
});

it('keeps a copy when its source request is deleted', function () {
    $source = ThreadApiRequest::factory()->create();
    $copy = ThreadApiRequest::factory()->create(['thread_id' => $source->thread_id, 'source_request_id' => $source->id]);

    expect($copy->source->is($source))->toBeTrue();

    $source->delete();

    expect($copy->fresh()->source_request_id)->toBeNull();
});

it('gives each row a public id that route binding uses', function () {
    $request = ThreadApiRequest::factory()->create();

    expect($request->public_id)->toHaveLength(8)
        ->and($request->getRouteKeyName())->toBe('public_id')
        ->and(ThreadApiResponse::factory()->create()->public_id)->toHaveLength(8);
});

it('refuses a second response with the same client key in a thread', function () {
    $response = ThreadApiResponse::factory()->create();

    ThreadApiResponse::factory()->create(['thread_api_request_id' => $response->thread_api_request_id, 'client_key' => $response->client_key]);
})->throws(QueryException::class);

it('finds the first and the latest response', function () {
    $request = ThreadApiRequest::factory()->create();
    $responses = ThreadApiResponse::factory()->count(3)->create(['thread_api_request_id' => $request->id]);

    expect($request->firstResponse->is($responses->first()))->toBeTrue()
        ->and($request->latestResponse->is($responses->last()))->toBeTrue()
        ->and($request->responses->first()->is($responses->last()))->toBeTrue();
});

it('keeps the 10 newest responses', function () {
    $request = ThreadApiRequest::factory()->create();
    $responses = ThreadApiResponse::factory()->count(12)->create(['thread_api_request_id' => $request->id]);

    $request->trimResponses();

    expect($request->responses()->pluck('id')->sort()->values()->all())->toBe($responses->skip(2)->pluck('id')->all());
});

it('keeps the first response of a request made by Yak', function () {
    $request = ThreadApiRequest::factory()->byYak()->create();
    $responses = ThreadApiResponse::factory()->count(12)->create(['thread_api_request_id' => $request->id]);

    $request->trimResponses();

    expect($request->responses()->count())->toBe(11)
        ->and($request->responses()->where('id', $responses->first()->id)->exists())->toBeTrue()
        ->and($request->responses()->where('id', $responses[1]->id)->exists())->toBeFalse();
});

it('keeps a response that a note points to', function () {
    $request = ThreadApiRequest::factory()->create();
    $responses = ThreadApiResponse::factory()->count(12)->create(['thread_api_request_id' => $request->id]);
    ThreadNote::factory()->create(['thread_id' => $request->thread_id, 'anchor' => ['responseId' => $responses->first()->public_id]]);
    ThreadNote::factory()->create(['thread_id' => $request->thread_id, 'number' => 2, 'anchor' => ['responseId' => $responses[1]->id]]);

    $request->trimResponses();

    expect($request->responses()->count())->toBe(12);
});

it('never trims a response that is not final', function () {
    $request = ThreadApiRequest::factory()->create();
    $unfinished = ThreadApiResponse::factory()->inState(ApiResponseState::Sending)->create(['thread_api_request_id' => $request->id]);
    ThreadApiResponse::factory()->count(11)->create(['thread_api_request_id' => $request->id]);

    $request->trimResponses();

    expect($unfinished->fresh())->not->toBeNull()->and($request->responses()->count())->toBe(11);
});

it('knows which states are final', function () {
    expect(collect(ApiResponseState::cases())->filter->isFinal()->map->value->values()->all())->toBe(['answered', 'failed', 'canceled']);
});

it('runs the migrations twice and finishes a half-made table', function () {
    $paths = glob(database_path('migrations/2026_12_31_0000{28,29,30}_*.php'), GLOB_BRACE);

    Schema::table('thread_api_responses', fn ($table) => $table->dropUnique(['thread_id', 'client_key']));
    Schema::table('thread_api_responses', function ($table) {
        $table->dropForeign(['sent_by_user_id']);
    });
    Schema::table('threads', fn ($table) => $table->dropColumn('code_fingerprint'));

    foreach ([...$paths, ...$paths] as $path) {
        (require $path)->up();
    }

    expect(Schema::hasColumn('threads', 'code_fingerprint'))->toBeTrue()
        ->and(collect(Schema::getForeignKeys('thread_api_responses'))->contains(fn (array $key): bool => $key['columns'] === ['sent_by_user_id']))->toBeTrue()
        ->and(collect(Schema::getIndexes('thread_api_responses'))->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['thread_id', 'client_key']))->toBeTrue();
});

it('keeps the request and response rows when their user is deleted', function () {
    $user = User::factory()->create();
    $request = ThreadApiRequest::factory()->create(['created_by_user_id' => $user->id]);
    $response = ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'sent_by_user_id' => $user->id]);

    $user->delete();

    expect($request->fresh()->created_by_user_id)->toBeNull()->and($response->fresh()->sent_by_user_id)->toBeNull();
});

it('copies the thread of a response from its request', function () {
    $request = ThreadApiRequest::factory()->create();
    $response = ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'thread_id' => Thread::factory()->create()->id]);

    expect($response->fresh()->thread_id)->toBe($request->thread_id);
});

it('trims a request made by Yak that has no response', function () {
    $request = ThreadApiRequest::factory()->byYak()->create();

    $request->trimResponses();

    expect($request->responses()->count())->toBe(0);
});
