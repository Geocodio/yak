<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page that waits for access to a file asks for the file's address as an Inertia visit. A file is not an Inertia
 * page, so once it opens the browser is told to load the address in full.
 */
class OpenFileInFull
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        return $request->header('X-Inertia') !== null && $response->isSuccessful()
            ? Inertia::location($request->fullUrl())
            : $response;
    }
}
