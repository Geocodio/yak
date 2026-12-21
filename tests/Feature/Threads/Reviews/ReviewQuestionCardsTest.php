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
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    ['thread' => $this->thread, 'jane' => $this->jane] = addressScenario();
    $this->cards = app(ReviewQuestionCards::class);
});

/** A thread that holds no open pull request gets an answer as a message, as before the loop. */
function closeHeldPullRequest(): void
{
    ThreadRepository::query()->update(['pull_request_state' => 'closed']);
}

/** @return array<string, mixed> */
function askedQuestionStep(string $header, string $item = 'finding:1'): array
{
    return ['header' => $header, 'question' => "What about {$header}?", 'item' => $item, 'pr' => 214, 'why' => 'Two reasonable answers.', 'options' => [
        ['label' => 'Stream it', 'description' => 'Low memory.', 'recommended' => true],
        ['label' => 'Leave it', 'description' => ''],
    ]];
}

it('keeps the card on the server, versions it and marks steps added later as new', function (): void {
    expect($this->cards->ask($this->thread, null, [askedQuestionStep('Export')]))->toBe(['s1']);

    $card = $this->cards->open($this->thread);
    expect($card->version)->toBe(1)
        ->and($card->steps[0]['options'][0]['recommended'])->toBeTrue()
        ->and($card->steps[0]['why'])->toBe('Two reasonable answers.');

    expect($this->cards->ask($this->thread, null, [askedQuestionStep('Archived teams', 'finding:2')]))->toBe(['s2']);

    $card->refresh();
    expect($card->version)->toBe(2)
        ->and($card->steps[1]['addedInVersion'])->toBe(2)
        ->and($card->steps[0]['addedInVersion'])->toBe(1);
});

it('keeps answers when steps are added or removed, and refuses an answer to a removed step', function (): void {
    $this->cards->ask($this->thread, null, [askedQuestionStep('Export'), askedQuestionStep('Archived', 'finding:2')]);
    $card = $this->cards->open($this->thread);
    $this->cards->answer($card, $this->jane, ['s1' => ['choices' => ['Stream it']]]);

    expect($this->cards->removeFor($this->thread, 'finding:2', 'Deep review withdrew this finding.'))->toBe(1);
    $this->cards->ask($this->thread, null, [askedQuestionStep('Header row', 'thread:9')]);

    $card->refresh();
    expect($card->steps[0]['answer'])->toMatchArray(['choices' => ['Stream it'], 'byName' => 'Jane Cooper'])
        ->and($card->steps[1]['removedReason'])->toBe('Deep review withdrew this finding.')
        ->and($card->currentSteps())->toHaveCount(2)
        ->and($card->version)->toBe(3);

    expect(fn () => $this->cards->answer($card, $this->jane, ['s2' => ['choices' => ['Leave it']]]))
        ->toThrow(ThreadActionRefused::class, 'That question is no longer asked: Deep review withdrew this finding.');
});

/** @param array<string, mixed> $body */
function putReviewDraft(User $person, array $body): TestResponse
{
    $card = test()->cards->open(test()->thread);

    return test()->actingAs($person)->putJson(route('threads.review-questions.draft', [test()->thread, $card]), $body);
}

it('lets anyone who can drive the thread answer, and records who did', function (): void {
    $this->thread->update(['visibility' => ThreadVisibility::Team]);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->cards->ask($this->thread, null, [askedQuestionStep('Export')]);
    $card = $this->cards->open($this->thread);
    closeHeldPullRequest();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturn(new ThreadMessageResult('sent', 'u', null));

    putReviewDraft($priya, ['step' => 's1', 'choices' => ['Leave it'], 'other' => 'Only for now.'])->assertOk();
    $this->actingAs($priya)->post(route('threads.review-questions.send', [$this->thread, $card]), ['version' => 1])->assertSessionHasNoErrors();

    expect($card->refresh()->steps[0]['answer'])->toMatchArray(['choices' => ['Leave it'], 'other' => 'Only for now.', 'byName' => 'Priya Shah', 'byUserId' => $priya->id])
        ->and($card->drafts)->toBe([]);
});

it('keeps a long option label short enough to be picked', function (): void {
    $long = str_repeat('Stream the rows ', 8);
    $this->cards->ask($this->thread, null, [[...askedQuestionStep('Export'), 'options' => [['label' => $long, 'description' => ''], ['label' => 'Leave it', 'description' => '']]]]);
    $label = $this->cards->open($this->thread)->steps[0]['options'][0]['label'];

    putReviewDraft($this->jane, ['step' => 's1', 'choices' => [$label]])->assertOk();

    expect(mb_strlen($label))->toBeLessThanOrEqual(80)
        ->and($this->cards->open($this->thread)->drafts[(string) $this->jane->id]['s1']['choices'])->toBe([$label]);
});

it('refuses people who cannot drive the thread', function (): void {
    $this->thread->update(['visibility' => ThreadVisibility::Private]);
    $this->cards->ask($this->thread, null, [askedQuestionStep('Export')]);
    $stranger = User::factory()->create();

    expect(putReviewDraft($stranger, ['step' => 's1', 'choices' => ['Leave it']])->status())->toBeIn([403, 404]);
    expect($this->cards->open($this->thread)->drafts)->toBeNull();
});

it('sends the answers into the thread, and only once the sender saw the current version', function (): void {
    $this->cards->ask($this->thread, null, [askedQuestionStep('Export')]);
    $card = $this->cards->open($this->thread);
    putReviewDraft($this->jane, ['step' => 's1', 'choices' => ['Stream it']])->assertOk();
    $this->cards->ask($this->thread, null, [askedQuestionStep('Header', 'thread:3')]);

    closeHeldPullRequest();
    $this->mock(ThreadMessageSender::class, function ($mock): void {
        $mock->shouldReceive('send')->once()->withArgs(fn ($thread, $user, ThreadMessageInput $input): bool => str_contains($input->text, '[s1 finding:1] #214 · Export: What about Export? → Stream it (answered by Jane Cooper)')
            && ! str_contains($input->text, 's2')
            && str_contains($input->text, '1 more question stays open')
            && ! str_contains($input->text, 'the card is closed')
            && $input->answeredQuestions['questions'][0]['options'][0]['chosen'] === true
            && $input->intent === null)->andReturn(new ThreadMessageResult('sent', 'u', null));
    });

    $this->actingAs($this->jane)->post(route('threads.review-questions.send', [$this->thread, $card]), ['version' => 1])
        ->assertSessionHasErrors(['answers' => 'Yak changed the questions. Look at the new ones, then send.']);

    $this->actingAs($this->jane)->post(route('threads.review-questions.send', [$this->thread, $card]), ['version' => 2])->assertSessionHasNoErrors();

    expect($card->refresh()->state)->toBe('open')->and($card->steps[0]['sentAt'])->not->toBeNull()->and($card->steps[1]['sentAt'] ?? null)->toBeNull();
});

it('keeps each person their own private draft, and only a send makes it the answer', function (): void {
    $this->thread->update(['visibility' => ThreadVisibility::Team]);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->cards->ask($this->thread, null, [askedQuestionStep('Export')]);
    $card = $this->cards->open($this->thread);

    putReviewDraft($this->jane, ['step' => 's1', 'choices' => ['Stream it', 'Not an option'], 'other' => ' Use the team’s short name. '])->assertOk();
    putReviewDraft($priya, ['step' => 's1', 'choices' => ['Leave it'], 'other' => null])->assertOk();

    $steps = fn (User $viewer): array => ThreadReviewAddressData::for($this->thread, $viewer, app(ThreadReviews::class)->forThread($this->thread))['questions']['steps'];
    expect($steps($this->jane)[0]['draft'])->toBe(['choices' => ['Stream it'], 'other' => 'Use the team’s short name.'])
        ->and($steps($priya)[0]['draft'])->toBe(['choices' => ['Leave it'], 'other' => null])
        ->and($steps($this->jane)[0]['answer'])->toBeNull()
        ->and($steps($priya)[0]['answer'])->toBeNull();

    closeHeldPullRequest();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->withArgs(fn ($thread, $user, ThreadMessageInput $input): bool => str_contains($input->text, '→ Leave it (answered by Priya Shah)'))->andReturn(new ThreadMessageResult('sent', 'u', null));
    $this->cards->send($this->thread, $card, $priya, 1);

    expect($card->refresh()->steps[0]['answer'])->toMatchArray(['choices' => ['Leave it'], 'byName' => 'Priya Shah'])
        ->and($card->drafts)->toHaveKey((string) $this->jane->id)->not->toHaveKey((string) $priya->id);

    expect(fn () => $this->cards->saveDraft($card, $priya, 's1', ['other' => 'Late.']))->toThrow(ThreadActionRefused::class, 'These questions were already answered.');
});

it('puts the draft back when the answers could not be sent', function (): void {
    $this->cards->ask($this->thread, null, [askedQuestionStep('Export')]);
    $card = $this->cards->open($this->thread);
    putReviewDraft($this->jane, ['step' => 's1', 'choices' => ['Stream it']])->assertOk();
    closeHeldPullRequest();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andThrow(new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'Busy.', [], 422));

    expect(fn () => $this->cards->send($this->thread, $card, $this->jane, 1))->toThrow(ThreadActionRefused::class);

    $card->refresh();
    expect($card->state)->toBe('open')
        ->and($card->steps[0]['answer'])->toBeNull()
        ->and($card->drafts[(string) $this->jane->id]['s1']['choices'])->toBe(['Stream it']);
});

it('sends one of three answers and leaves two open to answer later', function (): void {
    $this->cards->ask($this->thread, null, [askedQuestionStep('One', 'finding:1'), askedQuestionStep('Two', 'finding:2'), askedQuestionStep('Three', 'finding:3')]);
    $card = $this->cards->open($this->thread);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    closeHeldPullRequest();
    $sender = $this->mock(ThreadMessageSender::class);
    $sender->shouldReceive('send')->times(3)->andReturn(new ThreadMessageResult('sent', 'u', null));

    $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Stream it']]);
    $this->cards->saveDraft($card, $this->jane, 's2', ['choices' => ['Leave it']]);
    $this->cards->send($this->thread, $card, $this->jane, 1, ['s1', 's3']);

    $card->refresh();
    expect($card->state)->toBe('open')
        ->and(ThreadReviewAddressData::for($this->thread, $this->jane, [])['questions']['steps'][0]['isSent'])->toBeTrue()
        ->and(ThreadReviewAddressData::for($this->thread, $this->jane, [])['questions']['steps'][1]['isSent'])->toBeFalse();

    // The sent step is locked, and sending it again sends nothing.
    expect(fn () => $this->cards->answer($card, $priya, ['s1' => ['choices' => ['Leave it']]]))->toThrow(ThreadActionRefused::class)
        ->and(fn () => $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Leave it']]))->toThrow(ThreadActionRefused::class)
        ->and(fn () => $this->cards->send($this->thread, $card, $this->jane, 1, ['s1']))->toThrow(ThreadActionRefused::class);

    // The two others are still answerable; the last send closes the card.
    $this->cards->send($this->thread, $card, $this->jane, 1);
    $card->refresh();
    expect($card->state)->toBe('open')->and($card->steps[2]['sentAt'] ?? null)->toBeNull();

    $this->cards->saveDraft($card, $priya, 's3', ['choices' => ['Stream it']]);
    $this->cards->send($this->thread, $card, $priya, 1);
    expect($card->refresh()->state)->toBe('sent');
});

it('lets two people send different steps and sends a step once', function (): void {
    $this->cards->ask($this->thread, null, [askedQuestionStep('One', 'finding:1'), askedQuestionStep('Two', 'finding:2')]);
    $card = $this->cards->open($this->thread);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    closeHeldPullRequest();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->twice()->andReturn(new ThreadMessageResult('sent', 'u', null));
    $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Stream it']]);
    $this->cards->saveDraft($card, $priya, 's2', ['choices' => ['Leave it']]);

    $this->cards->send($this->thread, $card, $this->jane, 1, ['s1']);
    $this->cards->send($this->thread, $card, $priya, 1, ['s2']);

    expect($card->refresh()->state)->toBe('sent')->and($card->steps[0]['answer']['byName'])->toBe('Jane Cooper')->and($card->steps[1]['answer']['byName'])->toBe('Priya Shah');
});

it('puts only the failed steps back to unsent when the message cannot be sent', function (): void {
    $this->cards->ask($this->thread, null, [askedQuestionStep('One', 'finding:1'), askedQuestionStep('Two', 'finding:2')]);
    $card = $this->cards->open($this->thread);
    closeHeldPullRequest();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andThrow(new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'Busy.', [], 422));
    $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Stream it']]);

    expect(fn () => $this->cards->send($this->thread, $card, $this->jane, 1, ['s1']))->toThrow(ThreadActionRefused::class);

    $card->refresh();
    expect($card->state)->toBe('open')->and($card->steps[0]['sentAt'])->toBeNull()->and($card->steps[0]['answer'])->toBeNull()
        ->and($card->drafts[(string) $this->jane->id]['s1']['choices'])->toBe(['Stream it']);
});

it('passes the named steps from the form to the send', function (): void {
    $this->cards->ask($this->thread, null, [askedQuestionStep('One', 'finding:1'), askedQuestionStep('Two', 'finding:2')]);
    $card = $this->cards->open($this->thread);
    closeHeldPullRequest();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturn(new ThreadMessageResult('sent', 'u', null));
    $this->cards->saveDraft($card, $this->jane, 's1', ['choices' => ['Stream it']]);
    $this->cards->saveDraft($card, $this->jane, 's2', ['choices' => ['Leave it']]);

    $this->actingAs($this->jane)->post(route('threads.review-questions.send', [$this->thread, $card]), ['version' => 1, 'steps' => ['s2']])->assertSessionHasNoErrors();

    expect($card->refresh()->steps[1]['sentAt'])->not->toBeNull()->and($card->steps[0]['sentAt'] ?? null)->toBeNull();
});

it('closes the question about a problem once Yak settles it, and keeps it while the fix is left or held', function (string $status, bool $isClosed): void {
    $review = addressReview(214);
    $asked = addressFinding($review, 'should_fix', ['resolution_status' => 'still_outstanding']);
    $again = addressFinding($review, 'should_fix', ['repeats_finding_id' => $asked->id]);
    $other = addressFinding($review, 'should_fix');
    $this->cards->ask($this->thread, null, [askedQuestionStep('Export', "finding:{$asked->id}"), askedQuestionStep('Archived', "finding:{$other->id}")]);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id]);
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'item_key' => "finding:{$again->id}", 'status' => 'fixing']);

    app(ReviewAddressItems::class)->mark($this->thread, "finding:{$again->id}", $status, null, 'Done.', false);

    expect(array_column($this->cards->open($this->thread)->currentSteps(), 'header'))->toBe($isClosed ? ['Archived'] : ['Export', 'Archived']);
})->with(['fixed' => ['fixed', true], 'handled' => ['handled', true], 'wont_fix' => ['wont_fix', true], 'skipped' => ['skipped', false], 'held' => ['held', false]]);
