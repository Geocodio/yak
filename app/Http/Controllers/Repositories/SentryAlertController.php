<?php

namespace App\Http\Controllers\Repositories;

use App\Http\Controllers\Controller;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Repository;
use Illuminate\Http\RedirectResponse;

class SentryAlertController extends Controller
{
    /**
     * Runs the alert sync of the repository again, for an alert that failed.
     */
    public function retry(Repository $repository): RedirectResponse
    {
        SyncSentryAlertsJob::dispatch($repository->id);

        return back()->with('success', 'Checking the Sentry alerts again.');
    }
}
