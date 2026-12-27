<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Services\Linear\LinearTickets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The Linear tickets of the start screen. Nothing here waits on Linear, see {@see LinearTickets}.
 */
class LinearTicketController extends Controller
{
    public function __construct(private readonly LinearTickets $tickets) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->tickets->read($request->user() ?? abort(401), $request->boolean('retry')) ?? abort(404));
    }

    public function show(Request $request, string $identifier): JsonResponse
    {
        return response()->json($this->tickets->readTicket($request->user() ?? abort(401), $identifier, $request->boolean('retry')) ?? abort(404));
    }

    public function people(Request $request): JsonResponse
    {
        return response()->json($this->tickets->readPeople($request->user() ?? abort(401), $request->boolean('retry')) ?? abort(404));
    }

    /**
     * "Pick yourself": who this person is in Linear, when their address there is another one.
     */
    public function pickPerson(Request $request): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        $email = (string) $request->validate(['email' => ['required', 'string', 'max:255']])['email'];
        $people = $this->tickets->readPeople($user)['data'] ?? [];

        if (! in_array($email, array_column($people, 'email'), true)) {
            throw ValidationException::withMessages(['email' => 'Linear has no person with that address.']);
        }

        $user->forceFill(['linear_email' => strcasecmp($email, (string) $user->email) === 0 ? null : $email])->save();

        return back();
    }
}
