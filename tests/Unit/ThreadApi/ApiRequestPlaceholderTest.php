<?php

use App\DataTransferObjects\ApiRequestInput;
use App\Exceptions\ApiRequestRefused;

it('keeps a placeholder in the path, fills it from its parameter and encodes the text around it', function () {
    $input = ApiRequestInput::fromArray(['method' => 'GET', 'path' => '/a b/{id}', 'parameters' => [['name' => 'id', 'value' => '7 8', 'isOn' => true]]]);

    expect($input->path)->toBe('/a%20b/{id}')
        ->and($input->url(80))->toBe('http://127.0.0.1:80/a%20b/7%208')
        ->and(fn () => ApiRequestInput::fromArray(['method' => 'GET', 'path' => '/a/{id}']))->toThrow(ApiRequestRefused::class, 'Fill in id.');
});
