<?php

namespace App\Http\Controllers\Api\Mac;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateBuildMac;
use App\Services\Macs\MacLine;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A Mac says how it is, and hears what to do. */
class MacReportController extends Controller
{
    public function __invoke(Request $request, MacLine $line): JsonResponse
    {
        /** @var array{version: string, macos: string, xcode: ?string, slots: int, memory_bytes: int, free_disk_bytes: int, problem: ?string, vms: list<string>, runs: list<array{id: int, state: string}>} $report */
        $report = $request->validate([
            'version' => ['required', 'string', 'max:64'],
            'macos' => ['required', 'string', 'max:64'],
            'xcode' => ['present', 'nullable', 'string', 'max:64'],
            'slots' => ['required', 'integer', 'between:1,2'],
            'memory_bytes' => ['required', 'integer', 'min:0'],
            'free_disk_bytes' => ['required', 'integer', 'min:0'],
            'problem' => ['present', 'nullable', 'string', 'max:500'],
            'vms' => ['present', 'array', 'list', 'max:10'],
            'vms.*' => ['required', 'string', 'max:64'],
            'runs' => ['present', 'array', 'list', 'max:10'],
            'runs.*.id' => ['required', 'integer'],
            'runs.*.state' => ['required', 'in:starting,running'],
        ]);

        try {
            $orders = $line->ordersFor(AuthenticateBuildMac::mac($request), $report);
        } catch (LockTimeoutException) {
            // An HTTP exception is not reported: the Mac asks again in a few seconds.
            abort(503, 'Yak is busy. Try again in a moment.');
        }

        $run = $orders['run'];

        return response()->json([
            'run' => $run === null ? null : [
                'id' => $run->id,
                'thread' => $run->thread?->public_id,
                'command' => $run->command,
                'setup' => $run->setup,
                'minutes' => $run->minutes,
                'paths' => $run->paths,
                'files_bytes' => $run->files_bytes,
                'files_sha256' => $run->files_sha256,
            ],
            'stop_runs' => $orders['stopRuns'],
            'delete_vms' => $orders['deleteVms'],
        ]);
    }
}
