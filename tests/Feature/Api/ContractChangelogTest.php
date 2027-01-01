<?php

use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\ContractFixture;

// These tests set the variable themselves. A run that rewrites the fixtures keeps its value for the other files.
beforeEach(function () {
    $this->updateFixtures = getenv('UPDATE_CONTRACT_FIXTURES');
    putenv('UPDATE_CONTRACT_FIXTURES');
});

afterEach(function () {
    putenv('UPDATE_CONTRACT_FIXTURES' . ($this->updateFixtures === false ? '' : "={$this->updateFixtures}"));
});

it('has a changelog entry for the current protocol of each client API', function () {
    $changelog = file_get_contents(base_path('docs/api-changelog.md'));

    foreach (['cli' => 'CLI API', 'app' => 'App API'] as $api => $heading) {
        $protocol = (int) config("yak.{$api}.protocol");

        expect($changelog)->toContain("## {$heading}")
            ->and(preg_match("/^### Protocol {$protocol} /m", str($changelog)->after("## {$heading}")->before("\n## ")->toString()))->toBe(1, $api);
    }
});

it('fails when a response differs from its fixture, and masks volatile values by type', function () {
    $path = base_path('tests/Fixtures/app-api/v1/_selfcheck.json');
    $compare = fn (array $payload) => ContractFixture::assertMatches('app', '_selfcheck', $payload, ['a.*.id', 'a.*.on', 'c', 'd']);
    $payload = ['b' => 1, 'a' => [['id' => 7, 'on' => true], ['id' => 8, 'on' => false]], 'c' => 'x', 'd' => null];

    expect(fn () => ContractFixture::assertMatches('app', 'does-not-exist', ['a' => 1]))->toThrow(ExpectationFailedException::class);

    try {
        putenv('UPDATE_CONTRACT_FIXTURES=1');
        $compare($payload);
        putenv('UPDATE_CONTRACT_FIXTURES');

        $written = json_decode((string) file_get_contents($path), true);
        expect($written)->toBe(['a' => [['id' => '<volatile:int>', 'on' => '<volatile:bool>'], ['id' => '<volatile:int>', 'on' => '<volatile:bool>']], 'b' => 1, 'c' => '<volatile:string>', 'd' => '<volatile:null>'])
            ->and(array_keys($written))->toBe(['a', 'b', 'c', 'd'])
            ->and(fn () => $compare([...$payload, 'b' => 2]))->toThrow(ExpectationFailedException::class)
            ->and(fn () => $compare([...$payload, 'c' => 443]))->toThrow(ExpectationFailedException::class);
    } finally {
        putenv('UPDATE_CONTRACT_FIXTURES');
        @unlink($path);
    }
});
