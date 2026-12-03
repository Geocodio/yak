<?php

namespace App\Http\Controllers;

use App\Services\ReviewGraphics\ReviewPills;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReviewPillController extends Controller
{
    /**
     * Public: a pill holds a kind and a line label, nothing about a task or
     * a pull request, and the route lists nothing.
     */
    public function show(string $kind, string $label): BinaryFileResponse
    {
        abort_unless(ReviewPills::isValid($kind, $label), 404);

        $path = ReviewPills::path($kind, $label);
        abort_unless(Storage::disk('artifacts')->exists($path), 404);
        abort_unless(ReviewPills::isPng((string) Storage::disk('artifacts')->get($path)), 404);

        return response()->file(Storage::disk('artifacts')->path($path), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
