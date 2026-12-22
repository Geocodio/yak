<?php

use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    askGitHubWhoOpensRepositories();
    $this->secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);

    $this->api = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->site = Repository::factory()->create(['slug' => 'acme/site', 'github_full_name' => 'acme/site']);
    $this->jane = User::factory()->withGitHub(101, 'jane')->create(['email' => 'jane@example.com']);
    letOpen($this->api, RepositoryPermission::Write, $this->jane);
    letOpen($this->site, RepositoryPermission::Write, User::factory()->withGitHub(102, 'priya')->create());
});

function linearPromptFromJane(string $body): string
{
    return (string) json_encode([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'session-uuid-001'],
        'agentActivity' => ['user' => ['name' => 'Jane', 'email' => 'jane@example.com'], 'body' => $body],
    ]);
}

function linearSaid(string $needle): void
{
    Http::assertSent(fn (Request $request): bool => str_contains((string) json_encode($request->data(), JSON_UNESCAPED_SLASHES), $needle));
}

it('asks somebody without GitHub to connect it and starts nothing', function () {
    postLinearWebhook(agentSessionCreatedPayload(['description' => '--repo=acme/api']), $this->secret)->assertSuccessful()->assertWebhookJsonPath('skipped', 'repository_refused');

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
    linearSaid('I need to know who you are on GitHub before I can start. Connect GitHub at ' . route('settings.github.connect') . ', then send your request again.');
});

it('says that a repository cannot be found when the creator cannot open it', function () {
    postLinearWebhook(agentSessionCreatedPayload(['creatorEmail' => 'jane@example.com', 'description' => '--repo=acme/site']), $this->secret)->assertSuccessful();

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
    linearSaid('I cannot find acme/site among the repositories that you can open on GitHub.');
});

it('says the same about a repository that Yak does not have, with and without an owner', function (string $name) {
    Repository::factory()->create(['slug' => 'payroll', 'github_full_name' => 'acme/payroll', 'people_read_at' => now()]);

    postLinearWebhook(agentSessionCreatedPayload(['creatorEmail' => 'jane@example.com', 'description' => "repo: {$name}"]), $this->secret)->assertSuccessful();

    expect(YakTask::count())->toBe(0);
    linearSaid("I cannot find {$name} among the repositories that you can open on GitHub.");
})->with(['acme/nothing', 'nothing', 'payroll']);

it('takes a link to GitHub and a name with a dot after repo:', function (string $repository, string $description) {
    letOpen(Repository::factory()->create(['slug' => 'acme/geocod.io', 'github_full_name' => 'acme/geocod.io']), RepositoryPermission::Write, $this->jane);

    postLinearWebhook(agentSessionCreatedPayload(['creatorEmail' => 'jane@example.com', 'description' => $description]), $this->secret)->assertSuccessful();

    expect(YakTask::sole()->repo)->toBe($repository);
})->with([
    ['acme/api', 'Repo: https://github.com/acme/api'],
    ['acme/geocod.io', 'repo: acme/geocod.io'],
]);

it('does not refuse an issue because of the word repo in a sentence', function () {
    postLinearWebhook(agentSessionCreatedPayload(['creatorEmail' => 'jane@example.com', 'description' => 'Something broke in the repo: the login fails.']), $this->secret)->assertSuccessful();

    expect(YakTask::sole()->repo)->toBe('acme/api');
});

it('waits for the answer to "which repo?" with no repository on the task', function () {
    letOpen(Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']), RepositoryPermission::Read, $this->jane);
    postLinearWebhook(agentSessionCreatedPayload(['creatorEmail' => 'jane@example.com', 'description' => 'The login is broken.']), $this->secret)->assertSuccessful();

    expect(YakTask::sole()->repo)->toBe('unknown');

    postLinearWebhook(linearPromptFromJane('acme/docs'), $this->secret)->assertSuccessful();

    expect(YakTask::sole()->repo)->toBe('acme/docs');
});

it('lists only the repositories that the creator can open in the question which repo', function () {
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    letOpen(Repository::where('slug', 'acme/docs')->sole(), RepositoryPermission::Read, $this->jane);

    postLinearWebhook(agentSessionCreatedPayload(['creatorEmail' => 'jane@example.com']), $this->secret)->assertSuccessful();

    $task = YakTask::sole();
    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->clarification_options)->toEqualCanonicalizing(['acme/api', 'acme/docs']);
});

it('starts work in a repository the creator can open', function () {
    postLinearWebhook(agentSessionCreatedPayload(['creatorEmail' => 'jane@example.com', 'description' => '--repo=acme/api']), $this->secret)->assertSuccessful();

    expect(YakTask::sole()->repo)->toBe('acme/api');
});

it('takes no prompt from a person who cannot open the repository of the task', function () {
    $task = YakTask::factory()->running()->create(['source' => 'linear', 'repo' => 'acme/site', 'linear_agent_session_id' => 'session-uuid-001']);
    linkLinearIssue($task);
    $task->thread->update(['repo' => 'acme/site']);

    postLinearWebhook(linearPromptFromJane('also add a test'), $this->secret)->assertSuccessful()->assertWebhookJsonPath('skipped', 'no thread access');

    expect(PendingSteeringMessage::count())->toBe(0);
});

it('does not take a repository pick from a person who cannot open it', function () {
    $task = YakTask::factory()->create([
        'source' => 'linear', 'repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'session_id' => null,
        'linear_agent_session_id' => 'session-uuid-001', 'clarification_options' => ['acme/api', 'acme/site'], 'clarification_expires_at' => now()->addDay(),
    ]);
    linkLinearIssue($task);

    postLinearWebhook(linearPromptFromJane('acme/site'), $this->secret)->assertSuccessful();

    expect($task->fresh()->repo)->toBe('unknown')->and($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
});
