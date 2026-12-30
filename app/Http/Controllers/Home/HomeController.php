<?php

namespace App\Http\Controllers\Home;

use App\Http\Controllers\Controller;
use App\Http\Resources\NewThreadData;
use App\Http\Resources\WelcomeData;
use App\Services\Linear\LinearTickets;
use App\Services\Threads\ExistingWork\OpenWorkList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Guests are sent to the login page. Signed-in people always land on the Welcome page: the setup checklist until a repository and a Claude account exist, then the
 * start screen. Their threads are one click away in the sidebar.
 */
class HomeController extends Controller
{
    public function __invoke(Request $request, OpenWorkList $work, LinearTickets $tickets): RedirectResponse|Response
    {
        $user = $request->user();

        if ($user === null) {
            // Local development has no Google sign-in to finish, so a guest is signed in as the dev user.
            return redirect()->route(app()->environment('local') ? 'letmein' : 'login');
        }

        return Inertia::render('Home/Welcome', [
            'welcome' => WelcomeData::forUser($user),
            ...NewThreadData::for($user),
            'myPullRequests' => fn (): array => $work->readMine($user),
            'linearTickets' => fn (): ?array => $tickets->read($user),
        ]);
    }
}
