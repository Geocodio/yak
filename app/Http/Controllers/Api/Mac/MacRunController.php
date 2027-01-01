<?php

namespace App\Http\Controllers\Api\Mac;

use App\Enums\MacRunState;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateBuildMac;
use App\Models\MacRun;
use App\Services\Macs\MacLine;
use App\Services\Macs\MacRunFiles;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The files, log, results and outcome of a run. A Mac reaches only the runs that it claimed. */
class MacRunController extends Controller
{
    public function __construct(private readonly MacRunFiles $files) {}

    public function files(Request $request, string $run): BinaryFileResponse
    {
        return response()->file($this->files->archivePath($this->runOf($request, $run)), ['Content-Type' => 'application/gzip'])->setPrivate();
    }

    public function log(Request $request, string $run): JsonResponse
    {
        $run = $this->runOf($request, $run);
        $this->requireRawBytes($request);

        return response()->json(['bytes' => $this->files->appendLog($run, $this->offset($request), $request->getContent(true))]);
    }

    public function results(Request $request, string $run): JsonResponse
    {
        $run = $this->runOf($request, $run);
        $this->requireRawBytes($request);

        return response()->json(['bytes' => $this->files->appendResults($run, $this->offset($request), $request->getContent(true))]);
    }

    public function finish(Request $request, string $run, MacLine $line): Response
    {
        $run = $this->runOf($request, $run);

        $outcome = $request->validate([
            'state' => ['required', Rule::enum(MacRunState::class)->only([MacRunState::Passed, MacRunState::Failed, MacRunState::Stopped])],
            'exit_code' => ['nullable', 'integer', 'between:-2147483648,2147483647'],
            'error' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            // A run that has ended already keeps its first outcome.
            $line->finish($run, MacRunState::from($outcome['state']), isset($outcome['exit_code']) ? (int) $outcome['exit_code'] : null, $outcome['error'] ?? null);
        } catch (LockTimeoutException) {
            abort(503, 'Yak is busy. Try again in a moment.');
        }

        return response()->noContent();
    }

    private function runOf(Request $request, string $id): MacRun
    {
        return MacRun::query()->where('build_mac_id', AuthenticateBuildMac::mac($request)->id)->findOrFail($id);
    }

    /** PHP takes a multipart body apart and leaves nothing to store, so only raw bytes are taken. */
    private function requireRawBytes(Request $request): void
    {
        abort_unless($request->header('Content-Type') === 'application/octet-stream', 415);
    }

    /** From the query alone: the body is the bytes of the part. */
    private function offset(Request $request): int
    {
        return (int) Validator::make($request->query(), ['offset' => ['required', 'integer', 'min:0']])->validate()['offset'];
    }
}
