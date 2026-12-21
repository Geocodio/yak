<?php

namespace App\Services\Connections;

use App\Exceptions\ConnectionNeedsSignIn;
use App\Exceptions\ConnectionRefused;
use App\Models\Connection;
use App\Models\User;
use Throwable;

/**
 * Asks the server of a connection which tools it has and keeps the answer on the row. A failure keeps the old list
 * and leaves the error in `last_error`.
 */
class ConnectionToolsChecker
{
    public function __construct(private readonly ConnectionClientFactory $clients) {}

    /**
     * Returns true when the server answered with a tool list.
     */
    public function check(Connection $connection, ?User $user): bool
    {
        try {
            $tools = $this->clients->for($connection, $user)->tools()->map(fn ($tool): array => [
                'name' => $tool->name,
                'description' => (string) $tool->description,
                'inputSchema' => $tool->inputSchema ?: ['type' => 'object'],
                'annotations' => (array) ($tool->annotations ?? []),
                'isReadOnly' => ($tool->annotations['readOnlyHint'] ?? false) === true,
            ])->values()->all();
        } catch (Throwable $exception) {
            $connection->forceFill(['last_error' => $this->sentence($connection, $exception)])->save();

            return false;
        }

        $connection->forceFill(['tools' => $tools, 'tools_checked_at' => now(), 'last_error' => null])->save();

        return true;
    }

    /**
     * Allows the tools that say they only read, the default of a new connection.
     */
    public function allowReadOnly(Connection $connection): void
    {
        $connection->forceFill(['allowed_tools' => array_values(array_map(
            fn (array $tool): string => $tool['name'],
            array_filter($connection->tools ?? [], fn (array $tool): bool => ($tool['isReadOnly'] ?? false) === true),
        ))])->save();
    }

    /**
     * The settings page shows the server's own words, so a failed check can be debugged from there.
     */
    private function sentence(Connection $connection, Throwable $exception): string
    {
        if ($exception instanceof ConnectionNeedsSignIn || $exception instanceof ConnectionRefused) {
            return $exception->getMessage();
        }

        // The page hides the URL from members, and its path or query string can carry a key: the message names only
        // the scheme and host.
        $url = (string) $connection->url;
        $parts = parse_url($url);
        $origin = is_array($parts) && isset($parts['scheme'], $parts['host']) ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : '';
        $message = $url === '' || $origin === '' ? $exception->getMessage() : str_replace([$url, rawurldecode($url)], $origin, $exception->getMessage());

        return mb_substr($connection->name . ': ' . trim(class_basename($exception) . ' ' . $message), 0, 2000);
    }
}
