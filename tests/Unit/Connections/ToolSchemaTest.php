<?php

use App\Services\Connections\ToolSchema;

it('writes the empty objects of a tool schema back as objects and keeps empty lists of values', function (string $schema) {
    expect(json_encode(ToolSchema::restoreEmptyObjects(json_decode($schema, true))))->toBe($schema);
})->with([
    'no properties' => ['{"type":"object","properties":{}}'],
    'nested schemas and plain values' => ['{"type":"object","properties":{"anchor":{"type":"object","additionalProperties":{}},"required":{"type":"array","items":{},"default":[]},"type":{"anyOf":[{}],"enum":[]}},"required":[],"additionalProperties":false}'],
]);

it('writes an empty schema as an object', function () {
    expect(json_encode(ToolSchema::restoreEmptyObjects([])))->toBe('{}');
});
