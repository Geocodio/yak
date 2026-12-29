<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadReviewAddressData;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadReviews;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    ['thread' => $this->thread, 'jane' => $this->jane] = addressScenario();
    $this->cards = app(ReviewQuestionCards::class);
});

/** @return array<string, mixed> */
function cardStep(string $header, string $item = 'finding:1'): array
{
    return ['header' => $header, 'question' => "What about {$header}?", 'item' => $item, 'pr' => 214, 'why' => 'Two reasonable answers.', 'options' => [
        ['label' => 'Stream it', 'description' => 'Low memory.', 'recommended' => true],
        ['label' => 'Leave it', 'description' => ''],
    ]];
}

/** A thread that holds no open pull request sends an answer as a message, so the sender stands for the whole delivery. */
function expectSentAnswers(int $times, ?Closure $check = null): void
{
    ThreadRepository::query()->update(['pull_request_state' => 'closed']);
    $expectation = test()->mock(ThreadMessageSender::class)->shouldReceive('send')->times($times)->andReturn(new ThreadMessageResult('sent', 'u', null));

    if ($check !== null) {
        $expectation->withArgs($check);
    }
}

/** @param array<string, mixed> $body */
function putCardDraft(User $person, array $body): TestResponse
{
    return test()->actingAs($person)->putJson(route('threads.review-questions.draft', [test()->thread, test()->cards->open(test()->thread)]), $body);
}

it('keeps the card on the server, versions it, and keeps answers when steps come and go', function (): void {
    expect($this->cards->ask($this->thread, null, [cardStep('Export')]))->toBe(['s1']);
    $card = $this->cards->open($this->thread);
    expect($card->version)->toBe(1)
        ->and($card->steps[0]['options'][0]['recommended'])->toBeTrue()
        ->and($card->steps[0]['why'])->toBe('Two reasonable answers.')
        ->and($this->cards->ask($this->thread, null, [cardStep('Archived', 'finding:2')]))->toBe(['s2']);
    $card->refresh();
    expect($card->version)->toBe(2)
        ->and([$card->steps[0]['addedInVersion'], $card->steps[1]['addedInVersion']])->toBe([1, 2]);

    $this->cards->answer($card, $this->jane, ['s1' => ['choices' => ['Stream it']]]);
    expect($this->cards->removeFor($this->thread, 'finding:2', 'Deep review withdrew this finding.'))->toBe(1);
    $this->cards->ask($this->thread, null, [cardStep('Header row', 'thread:9')]);

    $card->refresh();
    expect($card->steps[0]['answer'])->toMatchArray(['choices' => ['Stream it'], 'byName' => 'Jane Cooper'])
        ->and($card->steps[1]['removedReason'])->toBe('Deep review withdrew this finding.')
        ->and($card->currentSteps())->toHaveCount(2)
        ->and($card->version)->toBeGreaterThanOrEqual(3)
        ->and(fn () => $this->cards->answer($card, $this->jane, ['s2' => ['choices' => ['Leave it']]]))
        ->toThrow(ThreadActionRefused::class, 'That question is no longer asked: Deep review withdrew this finding.');
});

it('lets anyone who can drive the thread answer, keeps drafts per person, and only a send makes the answer', function (): void {
    $this->thread->update(['visibility' => ThreadVisibility::Team]);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->cards->ask($this->thread, null, [cardStep('Export')]);
    $card = $this->cards->open($this->thread);

    putCardDraft($this->jane, ['step' => 's1', 'choices' => ['Stream it', 'Not an option'], 'other' => ' Use the short name. '])->assertOk();
    putCardDraft($priya, ['step' => 's1', 'choices' => ['Leave it'], 'other' => 'Only for now.'])->assertOk();

    $step = fn (User $viewer): array => ThreadReviewAddressData::for($this->thread, $viewer, app(ThreadReviews::class)->forThread($this->thread))['questions']['steps'][0];
    expect($step($this->jane)['draft'])->toBe(['choices' => ['Stream it'], 'other' => 'Use the short name.'])
        ->and($step($priya)['draft'])->toBe(['choices' => ['Leave it'], 'other' => 'Only for now.'])
        ->and($step($priya)['answer'])->toBeNull();

    expectSentAnswers(1, fn ($thread, $person, ThreadMessageInput $input): bool => str_contains($input->text, '(answered by Priya Shah)'));
    $this->actingAs($priya)->post(route('threads.review-questions.send', [$this->thread, $card]), ['version' => 1])->assertSessionHasNoErrors();

    expect($card->refresh()->steps[0]['answer'])->toMatchArray(['choices' => ['Leave it'], 'other' => 'Only for now.', 'byName' => 'Priya Shah', 'byUserId' => $priya->id])
        ->and(array_keys($card->drafts))->toBe([$this->jane->id])
        ->and(fn () => $this->cards->saveDraft($card, $priya, 's1', ['other' => 'Late.']))->toThrow(ThreadActionRefused::class, 'These questions were already answered.');
});

it('keeps a long option label short enough to be picked', function (): void {
    $this->cards->ask($this->thread, null, [[...cardStep('Export'), 'options' => [['label' => str_repeat('Stream the rows ', 8), 'description' => ''], ['label' => 'Leave it', 'description' => '']]]]);
    $label = $this->cards->open($this->thread)->steps[0]['options'][0]['label'];

    putCardDraft($this->jane, ['step' => 's1', 'choices' => [$label]])->assertOk();

    expect(mb_strlen($label))->toBeLessThanOrEqual(80)
        ->and($this->cards->open($this->thread)->drafts[(string) $this->jane->id]['s1']['choices'])->toBe([$label]);
});

it('sends the answers into the thread, and only once the sender saw the current version', function (): void {
    $this->cards->ask($this->thread, null, [cardStep('Export')]);
    $card = $this->cards->open($this->thread);
    $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Stream it']]);
    $this->cards->ask($this->thread, null, [cardStep('Header', 'thread:3')]);
    expectSentAnswers(1, fn ($thread, $person, ThreadMessageInput $input): bool => str_contains($input->text, '[s1 finding:1] #214 · Export: What about Export? → Stream it (answered by Jane Cooper)')
        && ! str_contains($input->text, 's2')
        && str_contains($input->text, '1 more question stays open')
        && ! str_contains($input->text, 'the card is closed')
        && $input->answeredQuestions['questions'][0]['options'][0]['chosen'] === true
        && $input->intent === null);
    $send = fn (int $version) => $this->actingAs($this->jane)->post(route('threads.review-questions.send', [$this->thread, $card]), ['version' => $version]);

    $send(1)->assertSessionHasErrors(['answers' => 'Yak changed the questions. Look at the new ones, then send.']);
    $send(2)->assertSessionHasNoErrors();

    expect($card->refresh()->state)->toBe('open')
        ->and($card->steps[0]['sentAt'])->not->toBeNull()
        ->and($card->steps[1]['sentAt'] ?? null)->toBeNull();
});

it('puts the steps and the draft back when the answers could not be sent', function (): void {
    $this->cards->ask($this->thread, null, [cardStep('One', 'finding:1'), cardStep('Two', 'finding:2')]);
    $card = $this->cards->open($this->thread);
    $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Stream it']]);
    ThreadRepository::query()->update(['pull_request_state' => 'closed']);
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andThrow(new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'Busy.', [], 422));

    expect(fn () => $this->cards->send($this->thread, $card, $this->jane, 1, ['s1']))->toThrow(ThreadActionRefused::class);

    $card->refresh();
    expect($card->state)->toBe('open')
        ->and($card->steps[0]['sentAt'])->toBeNull()
        ->and($card->steps[0]['answer'])->toBeNull()
        ->and($card->drafts[(string) $this->jane->id]['s1']['choices'])->toBe(['Stream it']);
});

it('sends one of three answers, locks it, and closes the card with the last one', function (): void {
    $this->cards->ask($this->thread, null, [cardStep('One', 'finding:1'), cardStep('Two', 'finding:2'), cardStep('Three', 'finding:3')]);
    $card = $this->cards->open($this->thread);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    expectSentAnswers(3);
    $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Stream it']]);
    $this->cards->saveDraft($card, $this->jane, 's2', ['choices' => ['Leave it']]);

    $this->cards->send($this->thread, $card, $this->jane, 1, ['s1', 's3']);

    $steps = ThreadReviewAddressData::for($this->thread, $this->jane, [])['questions']['steps'];
    expect($card->refresh()->state)->toBe('open')
        ->and(array_column($steps, 'isSent'))->toBe([true, false, false])
        ->and(fn () => $this->cards->answer($card, $priya, ['s1' => ['choices' => ['Leave it']]]))->toThrow(ThreadActionRefused::class)
        ->and(fn () => $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Leave it']]))->toThrow(ThreadActionRefused::class)
        ->and(fn () => $this->cards->send($this->thread, $card, $this->jane, 1, ['s1']))->toThrow(ThreadActionRefused::class);

    $this->cards->send($this->thread, $card, $this->jane, 1);
    expect($card->refresh()->state)->toBe('open')->and($card->steps[2]['sentAt'] ?? null)->toBeNull();

    $this->cards->saveDraft($card, $priya, 's3', ['choices' => ['Stream it']]);
    $this->cards->send($this->thread, $card, $priya, 1);

    expect($card->refresh()->state)->toBe('sent')
        ->and($card->steps[0]['answer']['byName'])->toBe('Jane Cooper')
        ->and($card->steps[2]['answer']['byName'])->toBe('Priya Shah');
});

it('passes the named steps from the form to the send', function (): void {
    $this->cards->ask($this->thread, null, [cardStep('One', 'finding:1'), cardStep('Two', 'finding:2')]);
    $card = $this->cards->open($this->thread);
    expectSentAnswers(1);
    $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Stream it']]);
    $this->cards->saveDraft($card, $this->jane, 's2', ['choices' => ['Leave it']]);

    $this->actingAs($this->jane)->post(route('threads.review-questions.send', [$this->thread, $card]), ['version' => 1, 'steps' => ['s2']])->assertSessionHasNoErrors();

    expect($card->refresh()->steps[1]['sentAt'])->not->toBeNull()->and($card->steps[0]['sentAt'] ?? null)->toBeNull();
});

it('closes the question about a problem once Yak settles it, and keeps it while the fix is left or held', function (): void {
    $review = addressReview(214);
    $asked = addressFinding($review, 'should_fix', ['resolution_status' => 'still_outstanding']);
    $again = addressFinding($review, 'should_fix', ['repeats_finding_id' => $asked->id]);
    $other = addressFinding($review);
    $this->cards->ask($this->thread, null, [cardStep('Export', "finding:{$asked->id}"), cardStep('Archived', "finding:{$other->id}")]);
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id])->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'item_key' => "finding:{$again->id}", 'status' => 'fixing']);

    foreach (['fixed' => true, 'handled' => true, 'wont_fix' => true, 'skipped' => false, 'held' => false] as $status => $isClosed) {
        DB::beginTransaction();

        app(ReviewAddressItems::class)->mark($this->thread, "finding:{$again->id}", $status, null, 'Done.', false);

        expect(array_column($this->cards->open($this->thread)->currentSteps(), 'header'))->toBe($isClosed ? ['Archived'] : ['Export', 'Archived'], $status);
        DB::rollBack();
    }
});
