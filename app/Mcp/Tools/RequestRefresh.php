<?php

namespace App\Mcp\Tools;

use App\DataTransferObjects\RefreshResult;
use App\Mcp\ToolCaller;
use App\Services\Threads\RefreshTriggers;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Throwable;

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

    private const int MAX_BYTES = 20000;

    public function __construct(private readonly RefreshTriggers $refresh) {}

    /**
     * Runs the refresh commands the changed files call for, with build credentials in the exec environment only.
     */
    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());

        try {
            $results = $this->refresh->run($thread);

            if ($results === []) {
                return Response::text('Nothing to refresh.');
            }

            $text = implode("\n\n", array_map(
                fn (RefreshResult $result): string => "$ {$result->command}\nexit {$result->exitCode}\n{$result->output}",
                $results,
            ));

            $secrets = array_filter($this->refresh->storedCredentials($thread), fn (string $value): bool => $value !== '');
            $text = str_replace($secrets, '[redacted]', $text);
            $text = (string) preg_replace('#(://)[^/@\s]+@#', '$1[redacted]@', $text);
            $text = mb_strcut($text, 0, self::MAX_BYTES);

            return end($results)->succeeded() ? Response::text($text) : Response::error($text);
        } catch (Throwable $exception) {
            Log::warning('request_refresh failed', ['thread' => $thread->id, 'error' => $exception::class]);

            return Response::error('The refresh could not run.');
        }
    }
}
