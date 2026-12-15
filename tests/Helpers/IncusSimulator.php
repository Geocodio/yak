<?php

use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Support\Facades\Process;

/**
 * A small Incus: volumes, the one `data` disk of a container, and the status. Every command is answered the way
 * the measured server answers it. From the command number `failFrom` on, every command fails: the run died there.
 */
function simulateIncus(array $volumes = [], ?string $disk = null, string $status = 'STOPPED'): stdClass
{
    $incus = (object) ['volumes' => array_fill_keys($volumes, '2026-12-14T08:00:00Z'), 'disk' => $disk, 'path' => null, 'status' => $status, 'failFrom' => null, 'failOn' => [], 'failOnce' => [], 'commands' => [], 'listFails' => false, 'secondsPerCommand' => 0];
    Process::swap(new ProcessFactory);
    Process::fake(function ($process) use ($incus) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $incus->commands[] = $command;

        if ($incus->secondsPerCommand > 0) {
            Carbon\Carbon::setTestNow(now()->addSeconds($incus->secondsPerCommand));
        }

        if ($incus->failFrom !== null && count($incus->commands) >= $incus->failFrom) {
            return Process::result(errorOutput: 'Error: killed', exitCode: 1);
        }

        foreach ($incus->failOn as $needle) {
            if (str_contains($command, $needle)) {
                return Process::result(errorOutput: 'Error: refused', exitCode: 1);
            }
        }

        foreach ($incus->failOnce as $key => $needle) {
            if (str_contains($command, $needle)) {
                unset($incus->failOnce[$key]);

                return Process::result(errorOutput: 'Error: refused', exitCode: 1);
            }
        }

        $words = explode(' ', $command);
        $volume = fn (string $name): string => str_contains($name, '/') ? basename($name) : $name;

        return match (true) {
            str_starts_with($command, 'incus info') => Process::result("Name: c\nStatus: {$incus->status}\n"),
            str_contains($command, 'volume show') => isset($incus->volumes[$words[5]]) ? Process::result() : Process::result(errorOutput: 'Error: Storage pool volume not found', exitCode: 1),
            str_contains($command, 'volume list') => $incus->listFails ? Process::result(errorOutput: 'Error: no', exitCode: 1) : Process::result(json_encode(array_map(fn (string $name, string $at): array => ['name' => $name, 'type' => 'custom', 'created_at' => $at], array_keys($incus->volumes), $incus->volumes))),
            str_contains($command, 'volume copy') => (isset($incus->volumes[$volume($words[5])]) ? Process::result(errorOutput: 'Error: Volume by that name already exists', exitCode: 1) : tap(Process::result(), fn () => $incus->volumes[$volume($words[5])] = '2026-12-14T08:00:00Z')),
            str_contains($command, 'volume delete') => match (true) {
                ! isset($incus->volumes[$words[5]]) => Process::result(errorOutput: 'Error: Storage pool volume not found', exitCode: 1),
                $incus->disk === $words[5] => Process::result(errorOutput: 'Error: The storage volume is still in use', exitCode: 1),
                default => tap(Process::result(), function () use ($incus, $words) {
                    unset($incus->volumes[$words[5]]);
                }),
            },
            str_contains($command, 'device remove') => $incus->disk === null ? Process::result(errorOutput: "Error: Device “data” doesn't exist", exitCode: 1) : tap(Process::result(), fn () => $incus->disk = null),
            str_contains($command, 'device add') => $incus->disk !== null ? Process::result(errorOutput: 'Error: The device already exists', exitCode: 1) : tap(Process::result(), function () use ($incus, $words) {
                $incus->disk = str_replace('source=', '', $words[8]);
                $incus->path = str_replace('path=', '', $words[9]);
            }),
            default => Process::result(),
        };
    });

    return $incus;
}
