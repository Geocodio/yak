<?php

use App\DataTransferObjects\TurnSpeaker;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Services\Threads\ThreadOrigin;
use App\Services\Threads\ThreadRequesters;

it('keeps the lists of sources that Yak writes in agreement', function (): void {
    $taskSources = (new ReflectionClassConstant(TurnSpeaker::class, 'YAK_SOURCES'))->getValue();
    $nobodySources = (new ReflectionClassConstant(TurnSpeaker::class, 'NOBODY_SOURCES'))->getValue();
    $gateSources = ThreadRequesters::SOURCES_ADDING_NOBODY;

    expect($nobodySources)->toBe(PendingSteeringMessage::YAK_SOURCES)
        ->and(array_diff(PendingSteeringMessage::YAK_SOURCES, $gateSources))->toBe([])
        ->and(array_values(array_diff($taskSources, $gateSources)))->toBe(ThreadRequesters::YAK_SOURCES_JUDGED_BY_THE_GATE)
        ->and(array_intersect($gateSources, ['slack', 'linear', 'github', 'github_review', 'email', 'thread']))->toBe([]);
});

it('keys a starter by the user, else by the outside name, else as Yak', function (): void {
    $key = fn (array $attributes): string => (new ThreadOrigin)->starterKey((new Thread)->forceFill($attributes));

    expect($key(['created_by_user_id' => 7, 'starter_name' => 'Ada']))->toBe('user:7')
        ->and($key(['starter_name' => 'Ada']))->toBe('name:Ada')
        ->and($key([]))->toBe('yak');
});
