<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Services\Threads\RefreshToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_refresh')]
#[Description('Ask Yak to refresh this sandbox environment.')]
class RequestRefresh extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'reason' => $schema->string(),
        ];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $router = app(RefreshToolRouter::class, ['inner' => app(YakToolRouter::class)]);

        return $this->response($router->refresh($caller->requireThread($this->name())));
    }
}
