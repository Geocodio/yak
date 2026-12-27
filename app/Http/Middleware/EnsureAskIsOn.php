<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** While Ask Yak is off, its addresses do not exist. */
class EnsureAskIsOn
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('yak.ask.enabled'), 404);

        return $next($request);
    }
}
