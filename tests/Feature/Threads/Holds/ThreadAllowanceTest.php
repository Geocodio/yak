<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Models\ThreadAllowance;
use App\Models\ThreadEvent;
use App\Services\Threads\ThreadMessageSender;

require_once __DIR__ . '/../../../Support/HoldHelpers.php';

require_once __DIR__ . '/AnswerStepHoldTest.php';

it('removes an allowance, tells Claude once and says nothing the second time', function () {
    [$thread, $dana] = holdWorld();
    $allowance = ThreadAllowance::factory()->create(['thread_id' => $thread->id, 'scope' => 'Push to branches that start with yak/.']);
    $sent = [];
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturnUsing(function ($t, $u, ThreadMessageInput $input) use (&$sent) {
        $sent[] = [$input->text, $input->intent];

        return new ThreadMessageResult('sent', null, null);
    });

    $url = route('threads.allowances.destroy', [$thread, $allowance]);
    $this->actingAs($dana)->deleteJson($url)->assertNoContent();
    $this->actingAs($dana)->deleteJson($url)->assertNoContent();

    expect($sent)->toBe([['You may no longer push to branches that start with yak/.', 'allowed_list']])
        ->and($allowance->refresh()->removed_at)->not->toBeNull()->and($allowance->removed_by_user_id)->toBe($dana->id)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'allowances.removed')->get()->map->payload->all())->toBe([['id' => $allowance->public_id]]);
});

it('refuses a person without write access', function () {
    [$thread, $dana] = holdWorld('read');
    $allowance = ThreadAllowance::factory()->create(['thread_id' => $thread->id]);

    $this->actingAs($dana)->deleteJson(route('threads.allowances.destroy', [$thread, $allowance]))->assertForbidden();

    expect($allowance->refresh()->removed_at)->toBeNull();
});
