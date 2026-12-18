<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateAgentsMdRequest;
use App\Http\Resources\AgentsMdData;
use App\Models\User;
use App\Services\Settings\AgentsMd;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class AgentsMdController extends Controller
{
    public function edit(#[CurrentUser] User $user, AgentsMd $files): Response
    {
        return Inertia::render('Settings/AgentsMd', [
            'agentsMd' => fn (): array => AgentsMdData::for($user, $files),
        ]);
    }

    public function update(UpdateAgentsMdRequest $request, #[CurrentUser] User $user, AgentsMd $files, string $scope): RedirectResponse
    {
        $text = $request->string('text')->toString();

        if ($scope === 'team') {
            $files->saveTeam($text, $user);
        } else {
            $files->saveFor($user, $text);
        }

        return back()->with('success', 'Saved. New threads use it from now on.');
    }
}
