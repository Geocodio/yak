<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\StepHoldAnswer;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadAllowanceData;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\ThreadAllowance;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Holds\EndedAllowances;
use App\Services\Threads\ThreadMessageSender;

require_once __DIR__ . '/../../../Support/HoldHelpers.php';

beforeEach(function () {
    freezeTestClock();
    [$this->thread, $this->dana] = holdWorld();
});

function holdRewriteAllowance(object $test, array $attributes = []): ThreadAllowance
{
    return ThreadAllowance::factory()->create(['thread_id' => $test->thread->id, 'user_id' => $test->dana->id, ...$attributes]);
}

it('removes an allowance, tells Claude once and says nothing the second time', function () {
    $allowance = holdRewriteAllowance($this, ['scope' => 'Push to branches that start with yak/.']);
    $sent = [];
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturnUsing(function ($thread, $user, ThreadMessageInput $input) use (&$sent) {
        $sent[] = [$input->text, $input->intent, $input->isHoldAnswer];

        return new ThreadMessageResult('sent', null, null);
    });
    $url = route('threads.allowances.destroy', [$this->thread, $allowance]);

    $this->actingAs($this->dana)->deleteJson($url)->assertNoContent();
    $this->actingAs($this->dana)->deleteJson($url)->assertNoContent();

    expect($sent)->toBe([['You may no longer push to branches that start with yak/.', 'allowed_list', true]])
        ->and($allowance->refresh())->removed_at->not->toBeNull()->removed_by_user_id->toBe($this->dana->id)
        ->and(ThreadEvent::query()->where('type', 'allowances.removed')->sole()->payload)->toBe(['id' => $allowance->public_id]);
});

it('keeps the allowance when Claude cannot be told', function () {
    $allowance = holdRewriteAllowance($this);
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andThrow(new RuntimeException('down'));

    $this->actingAs($this->dana)->deleteJson(route('threads.allowances.destroy', [$this->thread, $allowance]))->assertStatus(500);

    expect($allowance->refresh())->removed_at->toBeNull()->removed_by_user_id->toBeNull();
});

it('refuses to remove an allowance for a person without write access, of another thread or in a thread they cannot see', function () {
    $allowance = holdRewriteAllowance($this);
    $elsewhere = ThreadAllowance::factory()->create(['user_id' => $this->dana->id]);
    $this->mock(ThreadMessageSender::class)->shouldNotReceive('send');
    $sam = User::factory()->create();

    $this->actingAs($this->dana)->deleteJson(route('threads.allowances.destroy', [$this->thread, $elsewhere]))->assertNotFound();
    $this->actingAs($sam)->deleteJson(route('threads.allowances.destroy', [$this->thread, $allowance]))->assertForbidden();
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    $this->actingAs($sam)->deleteJson(route('threads.allowances.destroy', [$this->thread, $allowance]))->assertNotFound();

    expect($allowance->refresh()->removed_at)->toBeNull()
        ->and($elsewhere->refresh()->removed_at)->toBeNull();
});

it('sends the active allowances and the latest ended ones, with no more about a person than the page shows', function () {
    $active = holdRewriteAllowance($this, ['scope' => 'push to yak/fix-ci']);
    holdRewriteAllowance($this, ['removed_at' => now()]);
    $ended = collect(range(1, ThreadAllowanceData::ENDED_SHOWN + 1))->map(fn (): ThreadAllowance => holdRewriteAllowance($this, ['ended_at' => now()]));
    ThreadAllowance::factory()->create(['user_id' => $this->dana->id]);

    $data = ThreadAllowanceData::for($this->thread, $this->dana, hasHolds: true);

    expect(array_column($data['allowances'], 'id'))->toBe([$active->public_id])
        ->and($data['allowances'][0])->toHaveKeys(['scope', 'at'])
        ->and($data['allowances'][0]['scope'])->toBe('push to yak/fix-ci')
        ->and($data['allowances'][0]['canRemove'])->toBeTrue()
        ->and(array_keys($data['allowances'][0]['by']))->toBe(['id', 'name', 'firstName', 'initials', 'avatarUrl', 'colour'])
        ->and(array_column($data['endedAllowances'], 'id'))->toBe($ended->slice(1)->pluck('public_id')->all());
});

it('lets only a viewer with cached write access remove an allowance', function (?string $access) {
    holdRewriteAllowance($this);
    $sam = User::factory()->create(['github_id' => 502]);

    if ($access !== null) {
        RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $this->thread->repo)->sole(), $sam), $access);
    }

    expect(ThreadAllowanceData::for($this->thread, $sam, hasHolds: true)['allowances'][0]['canRemove'])->toBeFalse();
})->with(['read access' => 'read', 'nothing cached' => null]);

it('puts the allowances on the thread page only once the thread held a step', function () {
    $active = holdRewriteAllowance($this);

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('allowances', [])->where('endedAllowances', []));

    StepHold::factory()->create(['thread_id' => $this->thread->id]);
    $this->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('allowances.0.id', $active->public_id)->where('endedAllowances', []));
});

it('ends the active allowances and the held steps of this thread when its Claude session ends', function () {
    $active = holdRewriteAllowance($this);
    $removed = holdRewriteAllowance($this, ['removed_at' => now()]);
    $elsewhere = ThreadAllowance::factory()->create(['user_id' => $this->dana->id]);
    $hold = StepHold::factory()->create(['thread_id' => $this->thread->id]);

    expect(app(EndedAllowances::class)->endFor($this->thread))->toBe(1)
        ->and(app(EndedAllowances::class)->endFor($this->thread))->toBe(0)
        ->and($active->refresh()->ended_at)->not->toBeNull()
        ->and($removed->refresh()->ended_at)->toBeNull()
        ->and($elsewhere->refresh()->ended_at)->toBeNull()
        ->and($hold->refresh()->answer)->toBe(StepHoldAnswer::Ended)
        ->and(ThreadEvent::query()->where('type', 'allowances.ended')->sole()->payload)->toBe(['count' => 1, 'ids' => [$active->public_id]]);
});

it('words a scope so that it reads after "you may"', function () {
    expect(ThreadAllowance::phrase(' Push to Main. '))->toBe('push to Main')
        ->and(ThreadAllowance::phrase('run npm publish..'))->toBe('run npm publish.');
});
