<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\SaveDatasetLoginRequest;
use App\Http\Resources\DatasetLoginData;
use App\Models\DatasetLogin;
use App\Support\Docs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DatasetLoginController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $opened = $request->query('login');

        return Inertia::render('Settings/DatasetLogins', [
            'logins' => fn (): array => DatasetLoginData::rows(),
            'opened' => is_string($opened) ? $opened : null,
            'docsUrl' => Docs::url('datasets.logins'),
        ]);
    }

    public function store(SaveDatasetLoginRequest $request): RedirectResponse
    {
        DatasetLogin::create(['name' => $request->validated('name'), 'value' => $request->validated('secret'), 'updated_by_user_id' => $request->user()?->id]);

        return to_route('settings.dataset-logins')->with('success', "{$request->validated('name')} saved.");
    }

    public function update(SaveDatasetLoginRequest $request, DatasetLogin $login): RedirectResponse
    {
        $login->update(['value' => $request->validated('secret'), 'updated_by_user_id' => $request->user()?->id]);

        return to_route('settings.dataset-logins')->with('success', "{$login->name} has a new value.");
    }

    public function destroy(Request $request, DatasetLogin $login): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $login->delete();

        return to_route('settings.dataset-logins')->with('success', "{$login->name} removed.");
    }
}
