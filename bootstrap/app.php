<?php

use App\Channels\Drone\PollCommand;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Exceptions\TeleportError;
use App\Exceptions\ThreadActionRefused;
use App\Http\Middleware\AppEmbedSession;
use App\Http\Middleware\AuthenticateBuildMac;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\ClientProtocol;
use App\Http\Middleware\DesktopSession;
use App\Http\Middleware\EnsureDeviceKind;
use App\Http\Middleware\EnsureNotDesktopSession;
use App\Http\Middleware\EnsureTaskDriveRights;
use App\Http\Middleware\EnsureThreadDriveRights;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RestrictToIngress;
use App\Http\Middleware\StampClientProtocol;
use App\Http\Middleware\VerifySessionStoreToken;
use App\Http\Middleware\VerifySshInternalToken;
use App\Http\Resources\ThreadActionRunsData;
use App\Http\Responses\CliError;
use App\Services\PreviewAccess;
use App\Services\Threads\Files\InvalidFilePath;
use App\Support\BroadcastOutage;
use App\Support\ClientApi;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(__DIR__ . '/../routes/channels.php', ['middleware' => ['web', 'auth']])
    ->withCommands([
        PollCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // In local development there is no Google sign-in to finish, so a guest goes to the dev sign-in.
        $middleware->redirectGuestsTo(fn (): string => app()->environment('local') ? route('letmein') : route('login'));
        $middleware->prepend(StampClientProtocol::class);
        // A saved file keeps its trailing newline and edge whitespace byte for byte.
        // A note keeps the lines it pins exactly as they are in the file, blank lines and indentation included. An API request is sent as typed: edge spaces, line breaks and an empty value are part of it.
        $keepsLinesAsTyped = fn (Request $request): bool => $request->isMethod('POST') && $request->is('threads/*/notes', 'threads/*/api-requests');
        // The quote of a review question is matched against the lines of the file, so its indentation stays.
        $middleware->trimStrings(except: [fn (Request $request): bool => $request->isMethod('PUT') && $request->is('threads/*/files/content', 'api/app/v1/threads/*/files/content'), fn (Request $request): bool => $request->isMethod('POST') && $request->is('reviews/*/questions'), $keepsLinesAsTyped]);
        $middleware->convertEmptyStringsToNull(except: [$keepsLinesAsTyped]);
        $middleware->trustProxies(at: ['127.0.0.1', '172.16.0.0/12']);
        $middleware->alias([
            'restrict-to-ingress' => RestrictToIngress::class,
            'session-store-token' => VerifySessionStoreToken::class,
            'ssh-internal-token' => VerifySshInternalToken::class,
            'client.protocol' => ClientProtocol::class,
            'auth.device' => AuthenticateDevice::class,
            'auth.mac' => AuthenticateBuildMac::class,
            'device.kind' => EnsureDeviceKind::class,
            'not.desktop' => EnsureNotDesktopSession::class,
            'task.drive' => EnsureTaskDriveRights::class,
            'thread.drive' => EnsureThreadDriveRights::class,
        ]);
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: ClientProtocol::class);
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: AuthenticateDevice::class);
        // The preview cookie is minted as a raw Set-Cookie header on the preview host, so it is never Laravel-encrypted.
        $middleware->encryptCookies(except: [PreviewAccess::COOKIE_NAME]);
        // The embed hand-off has no session yet; the single-use code in its body, the user agent and Sec-Fetch-Site guard it.
        $middleware->validateCsrfTokens(except: ['api/cli/*', 'api/app/*', 'api/mac/*', 'internal/*', 'app/embed/session', 'desktop/session']);
        $middleware->web(append: [
            AppEmbedSession::class,
            DesktopSession::class,
            HandleInertiaRequests::class,
        ]);
        // The embed guard must be the default before any route middleware (auth, bindings, policies) reads the user.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: AppEmbedSession::class);
        // The Mac's session is checked before anything reads the user, so the first request after its Mac is removed is already a guest.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: DesktopSession::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['secret', 'code']);
        Integration::handles($exceptions);

        $exceptions->dontReportWhen(BroadcastOutage::isBrief(...));

        // While Reverb is away, every live event fails to broadcast; browsers catch up over HTTP, so one report a minute is enough.
        $exceptions->throttle(fn (BroadcastException $e) => Limit::perMinute(1)->by('broadcast-failed'));

        // Internal endpoints (forward_auth targets) must return 401, not a login redirect.
        $exceptions->render(function (AuthenticationException $e, Request $request): Response|JsonResponse|SymfonyResponse|null {
            if ($request->is('internal/*')) {
                return response('Unauthenticated.', 401);
            }

            // The embedded web view reads this 401 to start a new hand-off; a login redirect would hide it.
            if ($request->is('app/embed/*')) {
                return $request->expectsJson() ? response()->json(['message' => 'Unauthenticated.'], 401) : response('Unauthenticated.', 401);
            }

            $api = ClientApi::for($request);

            if ($api !== null) {
                return response()->json(['error' => 'unauthenticated', 'message' => ClientApi::unauthenticatedMessage($api)], 401);
            }

            // An Inertia visit that finds the session gone would show the login page in an overlay; a full visit shows it as a page.
            if ($request->isMethod('GET') && $request->header('X-Inertia') !== null) {
                return Inertia::location($request->fullUrl());
            }

            return null;
        });

        // A tab still open on a thread that was just deleted lands on the home page with the delete's outcome, not on a 404 it would reload into.
        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => ThreadActionRunsData::redirectAfterDelete($request));

        // The CLI, app and build Mac APIs answer every error as {"error", "message", "details"?}.
        $exceptions->render(function (ValidationException $e, Request $request) {
            if (ClientApi::for($request) === null) {
                return null;
            }

            return response()->json([
                'error' => 'validation_failed',
                'message' => 'The request is not valid.',
                'details' => ['errors' => $e->errors()],
            ], 422);
        });
        $exceptions->render(function (InvalidFilePath $e, Request $request) {
            if (ClientApi::for($request) === null) {
                return null;
            }

            return response()->json([
                'error' => 'validation_failed',
                'message' => 'The request is not valid.',
                'details' => ['errors' => ['path' => [$e->getMessage()]]],
            ], 422);
        });
        // The client APIs answer it like every failed sandbox command, below.
        $exceptions->render(function (SandboxServerUnreachable $e, Request $request) {
            if (ClientApi::for($request) !== null || ! $request->expectsJson()) {
                return null;
            }

            return response()->json(['error' => SandboxServerUnreachable::CODE, 'message' => SandboxServerUnreachable::SENTENCE], 503);
        });
        $exceptions->render(function (SandboxCommandFailed $e, Request $request) {
            if (ClientApi::for($request) === null) {
                return null;
            }

            return response()->json(['error' => 'unavailable', 'message' => 'The sandbox did not answer. Try again in a moment.'], 503);
        });
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if (ClientApi::for($request) === null) {
                return null;
            }

            return response()->json([
                'error' => 'rate_limited',
                'message' => 'Too many requests. Try again shortly.',
            ], 429, $e->getHeaders());
        });
        $exceptions->render(function (TeleportError $e, Request $request) {
            if (ClientApi::for($request) === null) {
                return null;
            }

            return CliError::make($e->errorCode, $e->getMessage(), $e->status, $e->details);
        });
        $exceptions->render(function (ThreadActionRefused $e, Request $request) {
            if (ClientApi::for($request) === null) {
                if (! $request->routeIs('threads.*', 'projects.*')) {
                    return null;
                }

                return $request->expectsJson()
                    ? response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->status)
                    : back()->with('error', $e->getMessage());
            }

            return response()->json([
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
                ...($e->details === [] ? [] : ['details' => (object) $e->details]),
            ], $e->status);
        });
        $exceptions->render(function (AuthorizationException|AccessDeniedHttpException $e, Request $request) {
            if (ClientApi::for($request) === null) {
                return null;
            }

            return response()->json(['error' => 'forbidden', 'message' => 'You do not have access to this.'], 403);
        });
        $exceptions->render(function (QueryException|RedisException $e, Request $request) {
            if (ClientApi::for($request) === null) {
                return null;
            }

            return response()->json(['error' => 'unavailable', 'message' => 'Yak cannot answer right now. Try again in a moment.'], 503);
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (ClientApi::for($request) === null) {
                return null;
            }

            return response()->json(['error' => 'not_found', 'message' => 'Not found.'], 404);
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if (ClientApi::for($request) === null) {
                return null;
            }

            $status = $e->getStatusCode();
            // A 503 raised on purpose (a repeat that arrives while the first send runs) carries a sentence that says what to do.
            $message = match (true) {
                $status === 403 => 'You do not have access to this.',
                $status === 405 => 'This endpoint does not accept that method.',
                $status === 503 && $e->getMessage() !== '' => $e->getMessage(),
                default => 'Yak could not handle this request.',
            };

            return response()->json(['error' => ClientApi::errorCodeForStatus($status), 'message' => $message], $status, $e->getHeaders());
        });
        // Registered last: anything no renderer above claimed is a server error, and the client never sees HTML or the detail.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (ClientApi::for($request) === null || $e instanceof HttpResponseException) {
                return null;
            }

            return response()->json(['error' => 'server_error', 'message' => 'Yak could not handle this request. Try again.'], 500);
        });
    })->create();
