<?php

use App\Channels\Linear\IssueImages;
use App\Enums\TaskStatus;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

const LINEARCHANNEL_UPLOAD = 'https://uploads.linear.app/workspace/org/image-one';

beforeEach(function (): void {
    Storage::fake('artifacts');
    $this->secret = enableLinearChannel();
    linearConnection();
});

function linearchannelImageBytes(string $format = 'png'): string
{
    ob_start();
    ('image' . $format)(imagecreatetruecolor(2, 2));

    return (string) ob_get_clean();
}

function linearchannelImageMarkdown(): string
{
    return '![junk-inbox.png](' . LINEARCHANNEL_UPLOAD . ')';
}

function linearchannelTaskWithImage(string $name = 'junk-inbox.png'): YakTask
{
    return YakTask::factory()->create([
        'source' => 'linear',
        'description' => 'Junk piles up. [Image #1]',
        'context' => json_encode(['linear_issue_id' => 'issue-1', 'linear_images' => [['reference' => 'Image #1', 'url' => LINEARCHANNEL_UPLOAD, 'name' => $name]]]),
    ]);
}

it('downloads a task image with the Linear token, without redirects, and attaches it under its label', function () {
    $options = [];
    Http::fake(['uploads.linear.app/*' => function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response(linearchannelImageBytes());
    }]);
    $task = linearchannelTaskWithImage();

    (new IssueImages)->storeForTask($task);

    $attachment = TaskAttachment::query()->where('yak_task_id', $task->id)->sole();
    expect($attachment->only(['reference', 'original_name', 'mime_type']))->toBe(['reference' => 'Image #1', 'original_name' => 'junk-inbox.png', 'mime_type' => 'image/png'])
        ->and($task->fresh()->description)->toBe('Junk piles up. [Image #1]')
        ->and(json_decode((string) $task->fresh()->context, true))->toBe(['linear_issue_id' => 'issue-1'])
        ->and($options['allow_redirects'])->toBeFalse();
    Storage::disk('artifacts')->assertExists($attachment->disk_path);
    Http::assertSent(fn (Request $request): bool => $request->url() === LINEARCHANNEL_UPLOAD && $request->hasHeader('Authorization'));
});

it('does not store an image twice when the job runs again', function () {
    $task = linearchannelTaskWithImage();
    TaskAttachment::storeContent('junk-inbox.png', linearchannelImageBytes(), 'image/png', ['yak_task_id' => $task->id, 'reference' => 'Image #1']);

    (new IssueImages)->storeForTask($task);

    expect(TaskAttachment::query()->where('yak_task_id', $task->id)->count())->toBe(1);
    Http::assertNothingSent();
});

it('converts an image that a browser cannot show to PNG', function () {
    Http::fake(['uploads.linear.app/*' => Http::response(linearchannelImageBytes('bmp'))]);
    $task = linearchannelTaskWithImage('capture.bmp');

    (new IssueImages)->storeForTask($task);

    $attachment = TaskAttachment::query()->where('yak_task_id', $task->id)->sole();
    expect($attachment->only(['mime_type', 'original_name']))->toBe(['mime_type' => 'image/png', 'original_name' => 'capture.png'])
        ->and(getimagesizefromstring((string) Storage::disk('artifacts')->get($attachment->disk_path))['mime'])->toBe('image/png');
});

it('says in the text when an image cannot be stored', function (int $status, string $body, array $limits) {
    config($limits);
    Http::fake(['uploads.linear.app/*' => Http::response($body === 'png' ? linearchannelImageBytes() : $body, $status)]);
    $task = linearchannelTaskWithImage();

    (new IssueImages)->storeForTask($task);

    expect(TaskAttachment::query()->count())->toBe(0)
        ->and($task->fresh()->description)->toBe('Junk piles up. _(Image not available: junk-inbox.png)_');
})->with([
    'refused' => [401, '', []],
    'a redirect' => [302, 'png', []],
    'an SVG with a script' => [200, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', []],
    'over the size limit' => [200, 'png', ['yak.attachments.max_file_kb' => 0]],
    'over the file limit' => [200, 'png', ['yak.attachments.max_files' => 0]],
]);

it('keeps the image data out of the task text of a new issue', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => []])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload(['description' => 'Junk piles up. ' . linearchannelImageMarkdown()]), $this->secret)->assertSuccessful();

    $task = YakTask::query()->sole();
    expect($task->description)->toContain('Junk piles up. [Image #1]')->not->toContain('uploads.linear.app')
        ->and(json_decode((string) $task->context, true)['linear_images'][0]['url'])->toBe(LINEARCHANNEL_UPLOAD);
});

it('attaches the images of a reply to the follow-up or to the steer', function (TaskStatus $status) {
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake([
        'uploads.linear.app/*' => Http::response(linearchannelImageBytes()),
        'api.linear.app/graphql' => Http::response(['data' => []]),
    ]);
    $task = YakTask::factory()->create(['source' => 'linear', 'status' => $status, 'linear_agent_session_id' => 'sess-images', 'pr_url' => $status === TaskStatus::Success ? 'https://github.com/acme/app/pull/1' : null]);

    postLinearWebhook((string) json_encode([
        'type' => 'AgentSessionEvent', 'action' => 'prompted', 'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-images'],
        'agentActivity' => ['user' => ['email' => TEST_LINEAR_PERSON_EMAIL], 'body' => 'Look at this ' . linearchannelImageMarkdown()],
    ]), $this->secret)->assertSuccessful();

    if ($status === TaskStatus::Success) {
        $followUp = YakTask::query()->where('parent_task_id', $task->id)->sole();
        expect($followUp->description)->toBe('Look at this [Image #1]')
            ->and(TaskAttachment::query()->where('yak_task_id', $followUp->id)->sole()->reference)->toBe('Image #1');

        return;
    }

    $steer = PendingSteeringMessage::query()->sole();
    expect($steer->text)->toBe('Look at this [Image #1]')
        ->and($steer->attachments()->sole()->reference)->toBe('Image #1');
})->with([TaskStatus::Success, TaskStatus::Running]);
