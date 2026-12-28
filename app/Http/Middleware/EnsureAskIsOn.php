<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While Ask Yak is off, its addresses do not exist. A page says whose it is, because another person can log in beside it in
 * the same browser: what it still wants to send must not go into the conversation of that person.
 */
class EnsureAskIsOn
{
    public const string PERSON_HEADER = 'X-Ask-Person';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('yak.ask.enabled'), 404);
        abort_if($request->hasHeader(self::PERSON_HEADER) && $request->header(self::PERSON_HEADER) !== (string) $request->user()?->id, 409);

        return $next($request);
    }
}
