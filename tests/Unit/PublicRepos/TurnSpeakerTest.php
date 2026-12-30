<?php

use App\DataTransferObjects\TurnSpeaker;
use App\Models\User;

it('keeps the real source of every text a person did not type, and runs it in their name', function (): void {
    $person = new User(['name' => 'Dana Lee']);

    foreach (['stack', 'system', 'ci', 'sentry', 'ci-failure', 'flaky-test', 'preview-repair', 'steering', 'agent', 'slack', 'whatever'] as $source) {
        expect(TurnSpeaker::person($person, $source)->writtenAs)->toBe($source);
    }

    foreach (['thread', 'dashboard', 'cli', 'teleport', 'app', 'manual', null] as $source) {
        expect(TurnSpeaker::person($person, $source)->writtenAs)->toBe('thread');
    }

    foreach (['stack', 'system', 'ci', 'sentry', 'ci-failure', 'flaky-test', 'preview-repair', 'steering'] as $source) {
        expect(TurnSpeaker::person($person, $source)->source)->toBe('thread');
    }

    expect(TurnSpeaker::person($person, 'slack')->source)->toBe('slack');
});
