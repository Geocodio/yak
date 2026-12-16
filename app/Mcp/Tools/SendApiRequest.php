<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('send_api_request')]
#[Description("Send an HTTP request to the API of this thread's running app and read the answer. Yak starts the app when it is not running and waits up to 100 seconds. Use it to prove an API change: send the requests that cover the change before your first edit and the same names again after your last edit. Name each request by the behavior it shows, such as \"rejects a bad order id\" or \"returns the new field\". Yak compares the status of the answer with expected_status and shows the person the result; you do not need to judge it, but you read the status, headers and the first 32 KB of the body. The same name sends again and adds a response to the same request. keep true (the default) keeps the request in the list of the thread as evidence, at most 5 per turn; keep false only answers, to explore. shows lists up to 3 paths into a JSON answer, such as data.0.status, that the card shows the person. Yak adds the test key when it sends, so do not put it in the request yourself, and the answer you read has its exact value replaced. key is a label, or none for no key (the default is the first key). base_branch_port sends a GET to the default branch that you started on that port of 127.0.0.1, only while recording a walkthrough.")]
class SendApiRequest extends ThreadOnlyTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $pair = fn (): Type => $schema->object(['name' => $schema->string()->required(), 'value' => $schema->string()->required()]);

        return [
            'name' => $schema->string()->description('The behavior the request shows, in a few words.')->required(),
            'expected_status' => $schema->integer()->min(100)->max(599)->description('The status that a correct app answers with.')->required(),
            'method' => $schema->string()->enum(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])->default('GET'),
            'path' => $schema->string()->description('Starts with one /. No host and no scheme. A {name} in the path takes the value of the parameter with that name.')->required(),
            'parameters' => $schema->array()->items($pair())->max(50)->description('Query parameters, in order.'),
            'headers' => $schema->array()->items($pair())->max(50),
            'body' => $schema->string()->description('The request body as text, at most 1 MB.'),
            'key' => $schema->string()->description('The label of a test key, or none. Default: the first key.'),
            'keep' => $schema->boolean()->default(true)->description('Keep the request in the list as evidence.'),
            'shows' => $schema->array()->items($schema->string())->max(3),
            'app' => $schema->string()->description('The name of the app when the preview settings declare more than one.'),
            'base_branch_port' => $schema->integer()->min(1024)->max(65535)->description('Only in a walkthrough recording and only for GET: send the request to the default branch that you started on this port of 127.0.0.1, so the video can show the old answer next to the new one.'),
        ];
    }
}
