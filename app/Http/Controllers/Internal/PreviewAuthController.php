<?php

namespace App\Http\Controllers\Internal;

use App\Models\ReviewCopy;
use App\Services\PreviewAccess;
use App\Services\Reviews\App\ReviewCopyCases;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Trades a single-use ticket from the dashboard for the host-only preview
 * cookie, then sends the visitor back to the path they asked for.
 */
class PreviewAuthController
{
    public function __construct(private readonly PreviewAccess $previewAccess, private readonly ThreadPreviewHosts $hosts, private readonly ReviewCopyCases $cases) {}

    public function __invoke(Request $request): Response
    {
        $hostname = strtolower((string) ($request->header('X-Forwarded-Host') ?? $request->getHost()));

        $userId = $this->previewAccess->targetKind($hostname) !== null
            ? $this->previewAccess->redeemTicket($hostname, (string) $request->query('ticket', ''))
            : null;

        if ($userId === null) {
            return response('This preview link has expired. Reload the page to sign in again.', 401);
        }

        $to = (string) $request->query('to', '/');
        if (! $this->previewAccess->isSameHostPath($to)) {
            $to = '/';
        }

        $copy = $this->hosts->reviewCopyForHost($hostname);
        $run = $copy->review_state['case']['run'] ?? null;

        if ($copy !== null && $run !== null && $request->query('case') === $run) {
            return $this->signIn($request, $copy, $to, $this->previewAccess->setCookieHeader($hostname, $userId));
        }

        return response('', 302)
            ->header('Location', $to)
            ->header('Set-Cookie', $this->previewAccess->setCookieHeader($hostname, $userId));
    }

    /**
     * Puts the reviewer in the session that Yak made for the case: its cookies, and what the app keeps in the browser. The
     * session of an earlier case goes, so a case without a sign in opens signed out.
     */
    private function signIn(Request $request, ReviewCopy $copy, string $to, string $accessCookie): Response
    {
        $session = $this->cases->sessionOf($copy);
        $response = response()->view('reviews.case-session', ['storage' => $session['storage'], 'to' => $to])->withHeaders(['Cache-Control' => 'no-store'])->withCookie(Cookie::fromString($accessCookie));
        $names = array_column($session['cookies'], 'name');

        foreach (array_keys($request->cookies->all()) as $name) {
            if (! in_array($name, $names, true) && stripos((string) $name, '__Host-yak') !== 0 && preg_match('/^[A-Za-z0-9._-]{1,120}$/', (string) $name) === 1) {
                $response->withCookie(new Cookie((string) $name, '', 1, '/', null, true));
            }
        }

        foreach ($session['cookies'] as $cookie) {
            $response->withCookie(new Cookie($cookie['name'], $cookie['value'], 0, $cookie['path'], null, true, $cookie['httpOnly'], true, 'lax'));
        }

        return $response;
    }
}
