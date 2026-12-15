<?php

namespace App\Http\Controllers\Repositories;

use App\Http\Controllers\Controller;
use App\Http\Requests\Repositories\EnableDatasetRequest;
use App\Jobs\AdvanceDatasetJob;
use App\Models\Dataset;
use App\Models\Repository;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RepositoryDatasetController extends Controller
{
    public function __construct(private readonly DatasetUpdates $updates) {}

    public function enable(EnableDatasetRequest $request, Repository $repository): RedirectResponse
    {
        $dataset = $this->updates->sync($repository);
        $config = DatasetConfig::fromRepository($repository);

        if ($dataset === null || $config === null) {
            throw ValidationException::withMessages(['settings' => 'The repository declares no data.']);
        }

        $names = $request->validated('secret_names');
        $wanted = $config->loginNames();
        sort($names);
        sort($wanted);

        $submittedSize = $request->input('size_gb') === null ? null : (int) $request->input('size_gb');
        $isSizeSame = $submittedSize === $config->sizeGb;

        if ($names !== $wanted || ! $isSizeSame) {
            throw ValidationException::withMessages(['settings' => 'The settings changed. Check them again.']);
        }

        if ($wanted !== [] && $repository->isPublicOnGitHub()) {
            throw ValidationException::withMessages(['settings' => DatasetUpdates::PUBLIC_LOGIN]);
        }

        $this->updates->enable($dataset, $request->user());

        return back()->with('success', 'Data turned on. An update is queued.');
    }

    public function disable(Request $request, Repository $repository): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $dataset = $repository->dataset;

        if ($dataset !== null) {
            $this->updates->disable($dataset);
        }

        return back()->with('success', 'Data updates turned off. Sandboxes keep the data they have.');
    }

    public function retry(Request $request, Repository $repository): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $dataset = $repository->dataset;

        if ($dataset === null || ! $dataset->isEnabled() || ($dataset->last_error === null && $dataset->failed_attempts === 0)) {
            throw ValidationException::withMessages(['retry' => 'There is no failed update to retry.']);
        }

        $isClaimed = $dataset->activeUpdate() === null && Dataset::query()->whereKey($dataset->id)
            ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '>', now()))
            ->update(['next_check_at' => now()]) === 1;

        if ($isClaimed) {
            AdvanceDatasetJob::dispatch($dataset->id);
        }

        return back()->with('success', 'An update is queued.');
    }
}
