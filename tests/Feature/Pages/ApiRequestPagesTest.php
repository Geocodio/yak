<?php

use App\DataTransferObjects\PreviewManifest;
use App\Enums\ApiRequestSender;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Api\OpenApiEndpoints;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Tests\Support\SavedPage;

/*
 * The thread page with the request client of the Preview panel, which tests/Pages/files/api-requests.test.ts opens.
 * UPDATE_PAGE_FIXTURES=1 saves it again.
 */
beforeEach(function (): void {
    SavedPage::start();
    URL::forceRootUrl('http://yak.test');
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'title' => 'Add min_total to the orders endpoint', 'repo' => 'acme/app', 'preview_hostname' => 't-acmeapp01.yak.example.com', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test']);
    Cache::put('thread-preview:state:' . $this->thread->id, 'ready');
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app']);
    app(ThreadPreviewDevServer::class)->cacheManifest($this->thread, PreviewManifest::fromArray([
        'port' => 3000,
        'api' => ['test_keys' => [
            ['label' => 'Test key', 'command' => 'make-key', 'in' => 'query', 'name' => 'api_key'],
            ['label' => 'Admin key', 'command' => 'make-key --lists', 'in' => 'query', 'name' => 'api_key'],
        ]],
    ]));
    $this->actingAs($this->jane);
});

/** A request that Yak made, with its one answer. */
function yakRequest(string $publicId, string $name, string $method, string $path, array $parameters, int $status, string $body, string $body_request = ''): ThreadApiRequest
{
    $request = ThreadApiRequest::factory()->byYak()->create(['thread_id' => test()->thread->id, 'public_id' => $publicId, 'name' => $name]);
    ThreadApiResponse::factory()->create([
        'thread_api_request_id' => $request->id, 'public_id' => $publicId . 'r', 'sent_by' => ApiRequestSender::Yak, 'method' => $method, 'path' => $path,
        'parameters' => array_map(fn (array $row): array => ['isOn' => true, ...$row], $parameters), 'body' => $body_request, 'key_label' => 'Test key',
        'status' => $status, 'expected_status' => $status, 'response_body' => $body, 'body_bytes' => strlen($body), 'duration_ms' => 84,
    ]);

    return $request;
}

/** The endpoints of the OpenAPI file: two changed in this thread, one with a list of 114 values, one that takes only an upload. */
function sampleEndpoints(): array
{
    $fields = ['cd', 'census', 'census2020', 'census2024', 'school', 'timezone', 'zip4', ...array_map(fn (int $number): string => sprintf('field_%03d', $number), range(1, 107))];
    $parameter = fn (string $name, array $extra = []): array => ['name' => $name, 'in' => 'query', 'isRequired' => false, 'description' => '', 'options' => [], 'isOptionsCut' => false, 'isList' => false, 'isRepeated' => false, 'hint' => '', 'isChanged' => false, ...$extra];
    $endpoint = fn (string $method, string $path, string $summary, array $extra = []): array => ['method' => $method, 'path' => $path, 'summary' => $summary, 'isCut' => false, 'isChanged' => false, 'parameters' => [], 'bodyTypes' => [], 'isUploadOnly' => false, 'bodyExamples' => [], ...$extra];

    return [
        'state' => 'ready', 'file' => 'resources/openapi.yml', 'error' => null, 'isCut' => false,
        'endpoints' => [
            $endpoint('GET', '/v1/orders', 'List orders', ['isChanged' => true, 'parameters' => [
                $parameter('q', ['isRequired' => true, 'description' => 'The address to look up.']),
                $parameter('min_total', ['description' => 'Drop orders below this total.', 'hint' => '0 to 1', 'isChanged' => true]),
                $parameter('limit', ['description' => 'How many results to return.']),
                $parameter('fields', ['description' => 'Extra data to append.', 'options' => $fields, 'isList' => true]),
            ]]),
            $endpoint('POST', '/v1/orders', 'Create orders in a batch', ['isChanged' => true, 'bodyTypes' => ['application/json'], 'bodyExamples' => [
                ['name' => 'Two orders', 'value' => "[\n  \"blue widget\",\n  \"red widget\"\n]", 'isCut' => false],
                ['name' => 'One order', 'value' => "[\n  \"blue widget\"\n]", 'isCut' => false],
            ]]),
            $endpoint('GET', '/v1/customers/{id}', 'Show one list', ['parameters' => [$parameter('id', ['in' => 'path', 'isRequired' => true])]]),
            $endpoint('GET', '/v1/refunds', 'Find the address at a coordinate'),
            $endpoint('POST', '/v1/orders/upload', 'Upload a spreadsheet', ['isUploadOnly' => true]),
            $endpoint('POST', '/v1/orders/import', 'Import a list', ['bodyTypes' => ['application/json'], 'bodyExamples' => [['name' => 'One row', 'value' => "[\n  \"1 widget\"\n]", 'isCut' => false]]]),
            $endpoint('GET', '/v1.2/search', 'Split an address into parts'),
        ],
    ];
}

it('saves a thread with the requests of the request client and the endpoints of its OpenAPI file', function (): void {
    $large = '{"results":[{"order_number":"A-1041","total":42}]}';
    $first = yakRequest('apireq01', 'Lists large orders', 'GET', '/v1/orders', [['name' => 'q', 'value' => 'blue widget'], ['name' => 'min_total', 'value' => '0.8']], 200, $large);
    $second = yakRequest('apireq02', 'Unchanged without the parameter', 'GET', '/v1/orders', [['name' => 'q', 'value' => 'blue widget']], 200, '{"results":[]}');
    $third = yakRequest('apireq03', 'Refuses a bad total', 'GET', '/v1/orders', [['name' => 'q', 'value' => 'blue widget'], ['name' => 'min_total', 'value' => '1.5']], 422, '{"error":"min_total must be a whole number."}');
    $fourth = yakRequest('apireq04', 'Works in a batch', 'POST', '/v1/orders', [['name' => 'min_total', 'value' => '0.8']], 200, '{"results":[]}', "[\n  \"blue widget\"\n]");
    $this->mock(OpenApiEndpoints::class)->shouldReceive('for')->andReturn(sampleEndpoints());

    $fetches = [route('threads.api-requests.index', $this->thread), route('threads.api-requests.endpoints', $this->thread)];

    foreach ([$first, $second, $third, $fourth] as $request) {
        $fetches[] = route('threads.api-requests.show', [$this->thread, $request]);
        $fetches[] = route('threads.api-requests.responses.show', [$this->thread, $request->responses()->first()]);
    }

    SavedPage::thread('thread/api-requests', $this->thread->refresh(), $fetches);

    $saved = json_decode((string) file_get_contents(base_path('tests/Fixtures/pages/thread/api-requests.json')), true);
    expect($saved['props']['thread']['preview']['state'])->toBe('ready')
        ->and($saved['answers']['/threads/thread01/api-requests']['requests'])->toHaveCount(4)
        ->and($saved['answers']['/threads/thread01/api-requests']['keys'])->toHaveCount(2)
        ->and($saved['answers']['/threads/thread01/api-endpoints']['endpoints'])->toHaveCount(7);
});
