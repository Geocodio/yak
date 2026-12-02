<?php

use App\Logging\SentryBeforeSend;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\HandlerInterface;
use Sentry\Breadcrumb;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Laravel\SentryHandler;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

it('stays off without a dsn', function () {
    expect(config('sentry.dsn'))->toBeEmpty()
        ->and(config('sentry.send_default_pii'))->toBeFalse()
        ->and(config('sentry.traces_sample_rate'))->toBe(0.0)
        ->and(app(HubInterface::class)->getClient()->getOptions()->getDsn())->toBeNull();
});

it('redacts a github token and url credentials before an event is sent', function () {
    $event = Event::createEvent();
    $event->setMessage('push to https://x-access-token:ghp_abcdefghijklmnopqrstuvwxyz0123456789@github.com/acme/app.git failed');
    $event->setExceptions([new ExceptionDataBag(new RuntimeException('bad token github_pat_11AAAAAAA0abcdefghijklmnop_xyz'))]);
    $event->setExtra(['remote' => 'https://user:hunter2@example.com/repo.git']);

    $processed = SentryBeforeSend::handle($event);
    $dump = $processed->getMessage() . $processed->getExceptions()[0]->getValue() . json_encode($processed->getExtra());

    expect($dump)->toContain('[redacted]')
        ->not->toContain('ghp_')
        ->not->toContain('github_pat_')
        ->not->toContain('hunter2')
        ->not->toContain('x-access-token:');
});

it('sends warnings from the yak channel and errors from the default channel', function () {
    $levelsOf = fn (string $channel): array => collect(Log::channel($channel)->getLogger()->getHandlers())
        ->filter(fn (HandlerInterface $handler): bool => $handler instanceof SentryHandler)
        ->map(fn (SentryHandler $handler): string => $handler->getLevel()->getName())
        ->all();

    expect($levelsOf('yak'))->toBe(['WARNING'])
        ->and($levelsOf('single'))->toBe(['ERROR']);

    config(['sentry.yak_log_warnings' => false]);
    Log::forgetChannel('yak');

    expect($levelsOf('yak'))->toBe(['ERROR']);
});

it('redacts tokens in frame arguments, the message and breadcrumbs of the event a transport receives', function () {
    $transport = new class implements TransportInterface
    {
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

    $client = ClientBuilder::create([
        'dsn' => 'https://key@o0.ingest.sentry.io/1',
        'before_send' => config('sentry.before_send'),
    ])->setTransport($transport)->getClient();
    $hub = new Hub($client);

    $token = 'ghp_abcdefghijklmnopqrstuvwxyz0123456789';
    $pushTo = function (string $remote): void {
        throw new RuntimeException('push failed for ' . $remote);
    };
    ini_set('zend.exception_ignore_args', '0');

    $hub->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'git', "cloning https://x:{$token}@github.com/a/b.git", ['remote' => "https://x:{$token}@github.com/a/b.git"]));

    $hub->configureScope(fn ($scope) => $scope->addEventProcessor(function (Event $event): Event {
        $event->setRequest([
            'url' => 'https://yak.test/webhooks/github',
            'headers' => ['X-Hub-Signature-256' => ['sha256=abc123sig'], 'Authorization' => ['Bearer abc'], 'Cookie' => ['s=cookiesecret'], 'X-Api-Key' => ['apikeyvalue'], 'User-Agent' => ['GitHub-Hookshot']],
            'query_string' => 'code=oauthcode123&page=2',
            'data' => ['password' => 'hunter2', 'nested' => ['client_secret' => 'nestedsecret'], 'action' => 'opened'],
        ]);

        return $event;
    }));

    try {
        $pushTo("https://x-access-token:{$token}@github.com/a/b.git");
    } catch (RuntimeException $exception) {
        $hub->captureException($exception);
    }

    expect($transport->sent)->toHaveCount(1);

    $event = $transport->sent[0];
    $frameVars = collect($event->getExceptions())
        ->flatMap(fn ($bag) => $bag->getStacktrace()?->getFrames() ?? [])
        ->map(fn ($frame) => json_encode($frame->getVars()))
        ->implode(' ');
    $breadcrumbs = collect($event->getBreadcrumbs())
        ->map(fn (Breadcrumb $breadcrumb) => $breadcrumb->getMessage() . json_encode($breadcrumb->getMetadata()))
        ->implode(' ');

    expect($frameVars)->toContain('[redacted]')->not->toContain($token)
        ->and($event->getExceptions()[0]->getValue())->not->toContain($token)
        ->and($breadcrumbs)->toContain('[redacted]')->not->toContain($token);

    $request = json_encode($event->getRequest());
    expect($request)->not->toContain('abc123sig')->not->toContain('cookiesecret')->not->toContain('apikeyvalue')
        ->not->toContain('oauthcode123')->not->toContain('hunter2')->not->toContain('nestedsecret')
        ->toContain('GitHub-Hookshot')->toContain('page=2')->toContain('opened');
    expect(config('sentry.max_request_body_size'))->toBe('never');
});
