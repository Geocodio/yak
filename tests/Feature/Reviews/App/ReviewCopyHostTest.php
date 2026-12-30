<?php

use App\Enums\DeploymentStatus;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Models\ReviewCopy;
use App\Models\User;
use App\Services\PreviewAccess;
use App\Services\Reviews\App\ReviewCaseRunner;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewCopyHelpers.php';

beforeEach(function (): void {
    reviewWorld($this);
    Queue::fake();
    $this->copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'hostname' => 't-abcdefghij.yak.example.com', 'preview_manifest' => ['port' => 8000]]);
});

function askReviewCopyHost(object $test, User $person, string $path = '/internal/threads/preview/wake')
{
    $cookie = explode('=', explode(';', app(PreviewAccess::class)->setCookieHeader($test->copy->hostname, $person->id))[0], 2)[1];

    return $test->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, $cookie)->get($path, ['X-Forwarded-Host' => $test->copy->hostname]);
}

test('the host of a copy answers only its own person', function (): void {
    askReviewCopyHost($this, $this->person)->assertOk()->assertHeader('X-Upstream-Host', '10.0.0.5')->assertHeader('X-Upstream-Port', '8000');
    askReviewCopyHost($this, User::factory()->create())->assertNotFound();

    $url = $this->actingAs($this->person)->get('/reviews/acme/widgets/7/app/frame?path=/orders/12')->assertRedirect()->headers->get('Location');
    expect($url)->toStartWith('https://t-abcdefghij.yak.example.com/_yak/auth?ticket=')->toContain(urlencode('/orders/12'));
    $this->actingAs(User::factory()->create())->get('/reviews/acme/widgets/7/app/frame')->assertNotFound();
});

test('a visit wakes a sleeping copy', function (): void {
    $this->copy->update(['status' => DeploymentStatus::Hibernated]);

    askReviewCopyHost($this, $this->person)->assertStatus(425);
    askReviewCopyHost($this, $this->person)->assertStatus(425);

    Queue::assertPushed(RunReviewCopyJob::class, 1);
    askReviewCopyHost($this, $this->person, '/internal/threads/preview/status')->assertOk()->assertJsonPath('state', 'waking_sandbox');
});

test('a case opens signed in, and never touches a cookie of Yak', function (): void {
    $session = ReviewCaseRunner::clean(['ok' => true, 'session' => ['cookies' => [
        ['name' => 'app_session', 'value' => 'abc%3D', 'path' => '/', 'httpOnly' => true],
        ['name' => PreviewAccess::COOKIE_NAME, 'value' => 'stolen', 'path' => '/'],
        ['name' => "bad\r\nname", 'value' => 'x', 'path' => '/'],
    ], 'storage' => ['token' => '</script><b>']]])['session'];
    $this->copy->putState(['case' => ['set' => 1, 'key' => 'case-1', 'status' => 'ready', 'run' => 'run1', 'session' => Crypt::encryptString(json_encode($session))]]);
    $url = $this->actingAs($this->person)->get('/reviews/acme/widgets/7/app/frame?path=/orders/12&case=run1')->headers->get('Location');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->withUnencryptedCookie('old_session', 'x')
        ->get('/internal/deployments/preview-auth?' . http_build_query($query), ['X-Forwarded-Host' => $this->copy->hostname])->assertOk();

    $cookies = collect($response->headers->getCookies())->keyBy(fn ($cookie): string => $cookie->getName());
    expect($cookies->keys()->sort()->values()->all())->toBe([PreviewAccess::COOKIE_NAME, 'app_session', 'old_session'])
        ->and($cookies['app_session']->getValue())->toBe('abc%3D')
        ->and($cookies['app_session']->isHttpOnly())->toBeTrue()
        ->and($cookies['old_session']->isCleared())->toBeTrue()
        ->and($cookies[PreviewAccess::COOKIE_NAME]->getValue())->not->toBe('stolen')
        ->and($response->getContent())->not->toContain('</script><b>');
});
