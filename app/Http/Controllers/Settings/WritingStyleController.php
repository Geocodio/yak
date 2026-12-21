<?php

namespace App\Http\Controllers\Settings;

use App\Enums\WritingStyle;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateWritingStyleRequest;
use App\Models\User;
use App\Services\Settings\WritingStyles;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

class WritingStyleController extends Controller
{
    public function update(UpdateWritingStyleRequest $request, #[CurrentUser] User $user, WritingStyles $styles): RedirectResponse
    {
        $styles->saveFor($user, $request->enum('style', WritingStyle::class) ?? WritingStyle::Default, $request->string('name')->toString(), $request->string('text')->toString());

        return back()->with('success', 'Saved. New threads use it from now on.');
    }
}
