<?php

use App\Http\Middleware\RestrictToIngress;
use App\Models\User;
use Illuminate\Support\Facades\Route;

it('admits only the direct peer of a listed network, whatever the forwarded header says', function () {
    config()->set('yak.deployments.internal.ingress_ip_cidr', '10.0.0.0/24, 192.0.2.7/32');
    Route::middleware(RestrictToIngress::class)->get('/__test_restrict', fn () => response('ok'));

    foreach (['10.0.0.5' => 200, '10.0.0.255' => 200, '192.0.2.7' => 200, '10.0.1.0' => 403, '192.0.2.8' => 403] as $peer => $status) {
        $this->withServerVariables(['REMOTE_ADDR' => $peer])->get('/__test_restrict')->assertStatus($status);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->get('/__test_restrict', ['X-Forwarded-For' => '203.0.113.42'])->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.42'])->get('/__test_restrict', ['X-Forwarded-For' => '10.0.0.5'])->assertForbidden();
});

it('admits loopback and the Docker bridges by default, not the internet', function () {
    Route::middleware(RestrictToIngress::class)->get('/__test_restrict', fn () => response('ok'));

    foreach (['127.0.0.1' => 200, '172.18.0.1' => 200, '172.30.0.1' => 200, '172.32.0.1' => 403, '8.8.8.8' => 403] as $peer => $status) {
        $this->withServerVariables(['REMOTE_ADDR' => $peer])->get('/__test_restrict')->assertStatus($status);
    }
});

it('guards the internal preview endpoints', function (string $path) {
    // Signed in, because the status endpoint asks who you are before it looks at the network.
    $this->actingAs(User::factory()->create());

    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get($path)->assertForbidden();
})->with([
    '/internal/deployments/wake',
    '/internal/deployments/preview-auth',
    '/internal/deployments/status',
]);
