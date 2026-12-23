<?php

use App\Http\Resources\ThreadComposerData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

beforeEach(function () {
    $this->freezeSecond();
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->create(['owner_user_id' => $this->owner->id]);
    $this->turn = ['yak_task_id' => YakTask::factory()->create(['thread_id' => $this->thread->id])->id, 'thread_id' => $this->thread->id];
});

it('sends the end of the oldest turn whose changes are not saved', function () {
    TaskRun::factory()->create($this->turn);
    expect(ThreadComposerData::for($this->thread, $this->owner)['savingSince'])->toBeNull();

    TaskRun::factory()->create([...$this->turn, 'saving_since' => now()->subMinutes(29)]);
    TaskRun::factory()->create([...$this->turn, 'saving_since' => now()->subMinute()]);
    expect(ThreadComposerData::for($this->thread, $this->owner)['savingSince'])->toBe(now()->subMinutes(29)->toIso8601String());
});

it('forgets a mark that no job will ever clear', function () {
    TaskRun::factory()->create([...$this->turn, 'saving_since' => now()->subHours(6)]);

    expect(ThreadComposerData::for($this->thread, $this->owner)['savingSince'])->toBeNull();
});
