<?php

use App\Channels\Concerns\ChecksRequiredConfig;

it('is enabled only when every required key has a value', function (): void {
    $channelRequiring = fn (array $required) => new class($required)
    {
        use ChecksRequiredConfig;

        /** @param  list<string>  $required */
        public function __construct(private array $required) {}

        public function name(): string
        {
            return 'fake';
        }

        /** @return list<string> */
        public function requiredConfig(): array
        {
            return $this->required;
        }
    };

    $cases = [
        'all present' => [['api_key' => 'abc', 'secret' => 'def'], ['api_key', 'secret'], true],
        'one empty' => [['api_key' => 'abc', 'secret' => ''], ['api_key', 'secret'], false],
        'one missing' => [['api_key' => 'abc'], ['api_key', 'secret'], false],
        'no config' => [null, ['api_key'], false],
        'nothing required' => [null, [], true],
    ];

    foreach ($cases as $case => [$config, $required, $isEnabled]) {
        config()->set('yak.channels.fake', $config);
        $channel = $channelRequiring($required);

        expect($channel->config())->toBe($config ?? [], $case)
            ->and($channel->enabled())->toBe($isEnabled, $case);
    }
});
