<?php

namespace App\Http\Controllers;

use App\Models\AskPicture;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Response;

class AskPictureController extends Controller
{
    /** The query starts at the person's own questions, so a picture of somebody else does not exist here. */
    public function __invoke(int $picture, #[CurrentUser] User $person): Response
    {
        $found = AskPicture::query()->whereIn('ask_message_id', $person->askMessages()->select('id'))->findOrFail($picture);

        return response($found->contents(), 200, [
            'Content-Type' => $found->is_drawing ? 'image/svg+xml; charset=utf-8' : 'image/webp',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            // Another person can log in to the same browser, so each view asks here again.
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
