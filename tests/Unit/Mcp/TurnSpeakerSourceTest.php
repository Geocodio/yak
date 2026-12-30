<?php

use App\DataTransferObjects\TurnSpeaker;
use App\Models\User;

it('keeps an unknown source on the speaker, so it never reads as typed in Yak', function () {
    $person = new User;

    expect(TurnSpeaker::person($person, 'something-new')->source)->toBe('something-new')
        ->and(TurnSpeaker::person($person, 'cli')->source)->toBe('thread');
});
