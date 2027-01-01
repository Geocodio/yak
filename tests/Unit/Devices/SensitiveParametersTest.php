<?php

use App\Http\Controllers\Devices\DeviceApprovalController;
use App\Http\Resources\AppDeviceData;
use App\Services\Devices\DeviceFlow;
use App\Services\Devices\DeviceTokens;
use App\Services\Devices\PairingCodes;

it('marks every parameter that carries a secret as sensitive', function (string $class, string $method, string $parameter): void {
    expect((new ReflectionParameter([$class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    [DeviceTokens::class, 'hash', 'token'],
    [DeviceTokens::class, 'resolve', 'bearerToken'],
    [PairingCodes::class, 'redeem', 'code'],
    [PairingCodes::class, 'redeem', 'requestId'],
    [PairingCodes::class, 'qrPayload', 'code'],
    [DeviceFlow::class, 'poll', 'deviceCode'],
    [DeviceFlow::class, 'poll', 'requestId'],
    [DeviceFlow::class, 'find', 'userCode'],
    [DeviceFlow::class, 'findInAnyState', 'userCode'],
    [DeviceApprovalController::class, 'backToPage', 'code'],
    [AppDeviceData::class, 'pairing', 'token'],
]);
