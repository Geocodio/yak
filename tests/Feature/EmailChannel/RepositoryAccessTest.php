<?php

use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Mail\EmailNotHandledMail;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserEmailAddress;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    config()->set('ai.providers.anthropic.key', '');
    config()->set('yak.intent_classifier.enabled', false);
    (new ChannelServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
    askGitHubWhoOpensRepositories();
    Mail::fake();
    Queue::fake()->except(ProcessWebhookJob::class);
    Process::fake(['*' => Process::result('["cc", "from", "subject", "to"]')]);

    $this->sender = User::factory()->create(['email' => 'alex@example.org']);
    UserEmailAddress::factory()->confirmed()->for($this->sender)->create(['email' => 'amorgan@example.com']);
    $this->api = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->site = Repository::factory()->create(['slug' => 'acme/site', 'github_full_name' => 'acme/site']);
    letOpen($this->site, RepositoryPermission::Write, User::factory()->withGitHub(102, 'priya')->create());
});

function emailAccessForward(string $note): void
{
    test()->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', postmarkPayload(['TextBody' => forwardedEmailBody('gmail', $note)]))->assertOk();
}

it('emails a sender without GitHub the way to connect it and starts nothing', function () {
    emailAccessForward('in acme/api: fix the error flood');

    expect(YakTask::count())->toBe(0);
    Queue::assertNotPushed(RunYakJob::class);
    Mail::assertQueued(EmailNotHandledMail::class, fn (EmailNotHandledMail $mail): bool => $mail->hasTo('amorgan@example.com')
        && $mail->reason === EmailNotHandledMail::REASON_REPOSITORY
        && $mail->connectUrl === route('settings.github.connect')
        && str_contains((string) $mail->refusalSentence, 'I need to know who you are on GitHub before I can start.')
        && str_contains($mail->render(), 'I need to know who you are on GitHub'));
});

it('emails a sender that a repository cannot be found when they cannot open it', function () {
    letOpen($this->api, RepositoryPermission::Write, $this->sender);

    emailAccessForward('in acme/site: fix the error flood');

    expect(YakTask::count())->toBe(0);
    Mail::assertQueued(EmailNotHandledMail::class, fn (EmailNotHandledMail $mail): bool => $mail->refusalSentence === 'I cannot find acme/site among the repositories that you can open on GitHub.'
        && $mail->connectUrl === null);
});

it('offers only the repositories that the sender can open in the question which repo', function () {
    letOpen($this->api, RepositoryPermission::Write, $this->sender);
    letOpen(Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']), RepositoryPermission::Read, $this->sender);
    Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);

    emailAccessForward('please look at this');

    $task = YakTask::sole();
    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->clarification_options)->toEqualCanonicalizing(['acme/api', 'acme/docs']);
});

it('starts work in a repository the sender can open', function () {
    letOpen($this->api, RepositoryPermission::Write, $this->sender);

    emailAccessForward('in acme/api: fix the error flood');

    expect(YakTask::sole()->repo)->toBe('acme/api');
    Queue::assertPushed(RunYakJob::class);
    Mail::assertNotQueued(EmailNotHandledMail::class);
});

it('asks which repository is meant when it cannot find a name that opens the note', function (string $name) {
    letOpen($this->api, RepositoryPermission::Write, $this->sender);
    Repository::factory()->create(['slug' => 'payroll', 'github_full_name' => 'acme/payroll', 'people_read_at' => now()]);

    emailAccessForward("in {$name}: fix the error flood");

    expect(YakTask::sole())->status->toBe(TaskStatus::AwaitingClarification)->clarification_options->toBe(['acme/api']);
    Queue::assertNotPushed(RunYakJob::class);
})->with(['payroll', 'nothing']);

it('leaves the name of a repository out of the request, and keeps a file in it', function (string $note, string $start) {
    letOpen($this->api, RepositoryPermission::Write, $this->sender);

    emailAccessForward($note);

    expect(YakTask::sole()->description)->toStartWith($start)
        ->and(json_decode(YakTask::sole()->context, true)['email']['instruction'])->toBe($start);
})->with([
    ['in acme/api: fix the error flood', 'fix the error flood'],
    ['in config/app.php: rename the key', 'in config/app.php: rename the key'],
]);
