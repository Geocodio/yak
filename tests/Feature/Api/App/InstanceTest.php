<?php

use Tests\Support\ContractFixture;

it('describes the instance to anyone, even an app that is too old', function (): void {
    config(['yak.instance_name' => 'Example Yak', 'yak.app.protocol' => 1, 'yak.app.min_protocol' => 1, 'yak.deployments.hostname_suffix' => 'previews.example.test']);

    $response = $this->getJson('/api/app/v1/instance', ['X-Yak-Protocol' => '0'])->assertOk()
        ->assertExactJson(['yak' => true, 'name' => 'Example Yak', 'api' => ['current' => 1, 'min' => 1], 'pairing' => ['qr' => true, 'address' => true], 'macApp' => true]);

    expect($response->getContent())->not->toContain('previews.example.test');
    ContractFixture::assertMatches('app', 'instance', $response->json());

    config(['yak.instance_name' => null, 'app.name' => 'Fallback Yak']);
    $this->getJson('/api/app/v1/instance')->assertOk()->assertJsonPath('name', 'Fallback Yak');
});
