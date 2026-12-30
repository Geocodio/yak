<?php

use App\Enums\TaskStatus;
use Illuminate\Support\Facades\Log;
use Sentry\Breadcrumb;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

beforeEach(function () {
    $this->transport = new class implements TransportInterface
    {
        /** @var list<Event> */
        public array $sent = [];

        public function send(Event $event): Result
        {
            $this->sent[] = $event;

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    };

    $this->logFile = tempnam(sys_get_temp_dir(), 'sentry-events-');
    config([
        'sentry.dsn' => 'https://key@o0.ingest.sentry.io/1',
        'logging.default' => 'stack',
        'logging.channels.stack.channels' => ['single'],
        'logging.channels.single.path' => $this->logFile,
        'logging.channels.yak.path' => $this->logFile,
    ]);

    app()->extend(ClientBuilder::class, fn (ClientBuilder $builder): ClientBuilder => $builder->setTransport($this->transport));
    app()->forgetInstance(HubInterface::class);
    app(HubInterface::class);

    foreach (['stack', 'single', 'yak'] as $channel) {
        Log::forgetChannel($channel);
    }
});

afterEach(function () {
    @unlink($this->logFile);
});

it('sends one event with a stack trace for a crash that Laravel reports and logs', function () {
    report(new RuntimeException('crash'));

    expect($this->transport->sent)->toHaveCount(1)
        ->and($this->transport->sent[0]->getExceptions()[0]->getValue())->toBe('crash')
        ->and($this->transport->sent[0]->getExceptions()[0]->getStacktrace()->getFrames())->not->toBeEmpty()
        ->and(file_get_contents($this->logFile))->toContain('RuntimeException: crash');
});

it('sends one event for a crash that was logged before it was reported', function (?string $channel) {
    $exception = new RuntimeException('crash');

    Log::channel($channel)->error('Step failed', ['exception' => $exception]);
    report($exception);

    expect($this->transport->sent)->toHaveCount(1);
})->with(['default' => null, 'yak' => 'yak']);

it('sends a caught exception that is only logged as an exception with its stack trace', function (?string $channel) {
    Log::channel($channel)->error('Step failed', ['exception' => new RuntimeException('caught'), 'step' => 'clone']);

    expect($this->transport->sent)->toHaveCount(1);

    $event = $this->transport->sent[0];
    expect($event->getExceptions()[0]->getValue())->toBe('caught')
        ->and($event->getExceptions()[0]->getStacktrace()->getFrames())->not->toBeEmpty()
        ->and($event->getExtra()['log_context'])->toBe(['exception' => RuntimeException::class, 'step' => 'clone']);
})->with(['default' => null, 'yak' => 'yak']);

it('sends a log line without an exception as a message', function (?string $channel, string $level, int $events) {
    Log::channel($channel)->log($level, 'Plain line', ['step' => 'clone']);

    expect($this->transport->sent)->toHaveCount($events);

    if ($events === 1) {
        expect($this->transport->sent[0]->getMessage())->toBe('Plain line')
            ->and($this->transport->sent[0]->getExceptions())->toBeEmpty()
            ->and($this->transport->sent[0]->getExtra()['log_context'])->toBe(['step' => 'clone']);
    }
})->with([
    'default error' => [null, 'error', 1],
    'default warning' => [null, 'warning', 0],
    'yak error' => ['yak', 'error', 1],
    'yak warning' => ['yak', 'warning', 1],
]);

it('keeps secrets out of the log file and the Sentry event', function (?string $channel) {
    $ignoreArguments = ini_set('zend.exception_ignore_args', '0');
    $token = 'ghp_abcdefghijklmnopqrstuvwxyz0123456789';
    $push = fn (string $credential): RuntimeException => new RuntimeException("push failed for {$credential}", 0, new LogicException("refused {$credential}"));

    Log::channel($channel)->error("Push with {$token} failed: {exception}", [
        'exception' => $push($token),
        'remote' => ['url' => "https://user:{$token}@example.com"],
        'tags' => ['credential' => $token],
        'user' => ['username' => $token],
        'fingerprint' => [$token],
    ]);
    ini_set('zend.exception_ignore_args', (string) $ignoreArguments);

    expect($this->transport->sent)->toHaveCount(1);

    $event = $this->transport->sent[0];
    $frameValues = collect($event->getExceptions())
        ->flatMap(fn ($exception) => $exception->getStacktrace()?->getFrames() ?? [])
        ->map(fn ($frame) => $frame->getVars());

    expect($frameValues->toJson())->toContain('[redacted]')
        ->and($event->getExceptions())->toHaveCount(2)
        ->and((new PayloadSerializer(app(HubInterface::class)->getClient()->getOptions()))->serialize($event))->toContain('[redacted]')->not->toContain($token)
        ->and(file_get_contents($this->logFile))->toContain('[redacted]')->not->toContain($token);
})->with(['default' => null, 'yak' => 'yak']);

it('keeps the public properties of a logged exception out of the event and its breadcrumbs', function () {
    $token = 'ghp_abcdefghijklmnopqrstuvwxyz0123456789';
    $exception = new class('refused') extends RuntimeException
    {
        public string $credential = '';
    };
    $exception->credential = $token;

    Log::error('Step failed', ['exception' => $exception]);
    app(HubInterface::class)->addBreadcrumb(Breadcrumb::fromArray(['level' => 'error', 'category' => 'log.error', 'message' => 'Step failed', 'data' => ['exception' => $exception]]));
    Log::error('Next step failed');

    $serializer = new PayloadSerializer(app(HubInterface::class)->getClient()->getOptions());

    expect($this->transport->sent)->toHaveCount(2)
        ->and($this->transport->sent[1]->getBreadcrumbs())->not->toBeEmpty()
        ->and($serializer->serialize($this->transport->sent[0]))->not->toContain($token)
        ->and($serializer->serialize($this->transport->sent[1]))->not->toContain($token);
});

it('keeps an event small when an error carries a huge value', function (Closure $sendError) {
    $ignoreArguments = ini_set('zend.exception_ignore_args', '0');
    $sendError();
    ini_set('zend.exception_ignore_args', (string) $ignoreArguments);

    $payload = (new PayloadSerializer(app(HubInterface::class)->getClient()->getOptions()))->serialize($this->transport->sent[0]);

    expect($this->transport->sent)->toHaveCount(1)
        ->and(strlen($payload))->toBeLessThan(1_000_000)
        ->and($payload)->toContain('[cut]');
})->with([
    'exception message' => fn () => report(new RuntimeException(str_repeat('x', 3_000_000))),
    'log message' => fn () => Log::error(str_repeat('x', 3_000_000)),
    'log context text' => fn () => Log::error('Step failed', ['error' => str_repeat('x', 3_000_000)]),
    'log context list' => fn () => Log::error('Step failed', ['rows' => array_fill(0, 100_000, ['id' => 1, 'name' => 'a row'])]),
    'breadcrumb' => function () {
        app(HubInterface::class)->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log.info', str_repeat('x', 3_000_000), ['output' => str_repeat('x', 3_000_000)]));
        Log::error('Step failed');
    },
    'stack trace argument' => function () {
        $fail = fn (array $rows) => throw new RuntimeException('failed');

        try {
            $fail(array_fill(0, 100, array_fill(0, 100, str_repeat('x', 1_000))));
        } catch (RuntimeException $exception) {
            report($exception);
        }
    },
]);

it('names an object in the log context by its class and keeps dates and enums', function () {
    Log::error('Step failed', [
        'nested' => ['object' => (object) ['rows' => ['private row']]],
        'at' => new DateTimeImmutable('2026-01-02 03:04:05'),
        'status' => TaskStatus::Pending,
    ]);

    $payload = (new PayloadSerializer(app(HubInterface::class)->getClient()->getOptions()))->serialize($this->transport->sent[0]);

    expect($payload)->toContain('"object":"stdClass"')
        ->toContain('2026-01-02 03:04:05')
        ->toContain('"status":"' . TaskStatus::Pending->value . '"')
        ->not->toContain('private row');
});
