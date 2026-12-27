<?php

namespace App\Http\Controllers;

use App\DataTransferObjects\SandboxReference;
use App\Http\Resources\ServersData;
use App\Models\User;
use App\Services\Sandboxes\SandboxServers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The machines that run Yak and its sandboxes: all of them, or one.
 */
class ServersController extends Controller
{
    public function __construct(private readonly SandboxServers $servers, private readonly ServersData $data) {}

    public function index(Request $request): Response
    {
        return $this->page($request, null);
    }

    public function show(Request $request, string $server): Response|RedirectResponse
    {
        abort_unless(in_array($server, $this->servers->names(), true), 404);

        // With one server there is no list to choose from.
        if ($server === SandboxReference::LOCAL && count($this->servers->names()) === 1) {
            return redirect()->route('servers.index');
        }

        return $this->page($request, $server);
    }

    private function page(Request $request, ?string $selected): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('System/Servers', $this->data->for($selected, $user));
    }
}
