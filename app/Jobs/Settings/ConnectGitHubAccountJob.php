<?php

namespace App\Jobs\Settings;

use App\Jobs\Concerns\ReportsToActionRun;
use App\Jobs\SpreadPersonGhTokenJob;
use App\Models\Repository;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\User;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Ssh\GitHubKeyDirectory;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Throwable;

/**
 * Finishes linking a GitHub account after the OAuth callback: trades the authorization code for the person's
 * GitHub id and login, links them to the Yak user (each GitHub account belongs to one user) and fetches the
 * account's SSH keys. The request already checked the OAuth state. The code sits only in the encrypted
 * payload; it never reaches a log or the run.
 */
class ConnectGitHubAccountJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public const RUN_KIND = 'github.connect';

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        #[\SensitiveParameter] private readonly string $code,
        public readonly int $userId,
        public readonly int $actionRunId,
    ) {
        $this->onQueue('default');
    }

    public function handle(GitHubKeyDirectory $keyDirectory): void
    {
        $run = $this->pendingRun();

        if ($run === null) {
            return;
        }

        $user = User::query()->find($this->userId);

        if ($user === null) {
            $run->fail('Your account could not be found.');

            return;
        }

        $run->heartbeat('Reading your GitHub account');

        try {
            ['user' => $githubUser, 'token' => $tokenResponse] = $this->githubUser();
        } catch (Throwable $exception) {
            Log::warning('GitHub account connect failed', ['exception' => $exception::class]);
            $run->fail('GitHub did not accept the sign-in. Try again.');

            return;
        }

        $owner = $this->ownerOtherThan($githubUser->getId(), $user);

        if ($owner === null) {
            try {
                $user->forceFill([
                    'github_id' => $githubUser->getId(),
                    'github_login' => $githubUser->getNickname(),
                    'github_linked_at' => now(),
                    'github_access_token' => $tokenResponse['access_token'],
                    'github_refresh_token' => $tokenResponse['refresh_token'] ?? null,
                    'github_access_token_expires_at' => isset($tokenResponse['expires_in']) ? now()->addSeconds((int) $tokenResponse['expires_in']) : null,
                    'github_refresh_token_expires_at' => isset($tokenResponse['refresh_token_expires_in']) ? now()->addSeconds((int) $tokenResponse['refresh_token_expires_in']) : null,
                ])->save();
            } catch (UniqueConstraintViolationException $exception) {
                $owner = $this->ownerOtherThan($githubUser->getId(), $user) ?? throw $exception;
            }
        }

        if ($owner !== null) {
            $login = (string) $owner->github_login;

            $run->forceFill(['result' => ['taken' => ['name' => $owner->name, 'login' => $login]]])->save();
            $run->fail("{$login} is linked to {$owner->name} in Yak. Each GitHub account can belong to one Yak user.");

            return;
        }

        // A turn already running in a sandbox whose gh is read-only picks the new token up.
        rescue(fn () => SpreadPersonGhTokenJob::dispatch($user->id));
        $this->closeLinkCards($user);

        $run->heartbeat('Fetching your SSH keys');
        $keyDirectory->refresh($user, true);

        $people = app(RepositoryPeople::class);
        rescue(fn () => $people->readFor($user));
        $run->succeed(['login' => $user->github_login, 'repositories' => Repository::selectable()->withoutVisibilityScope()->where('is_active', true)->get()->filter(fn (Repository $repository): bool => $people->canSee($user, $repository))->count()]);
    }

    /**
     * Linking answers every open Connect GitHub card of the person. Only the link that closes a card goes on with its
     * thread, so two links at the same moment start one turn.
     */
    private function closeLinkCards(User $user): void
    {
        foreach (ThreadGitHubLinkRequest::query()->where('user_id', $user->id)->where('state', 'open')->get() as $card) {
            if (ThreadGitHubLinkRequest::query()->whereKey($card->id)->where('state', 'open')->update(['state' => 'done']) === 0) {
                continue;
            }

            ThreadPageRevision::bump($card->thread_id);
            app(ConnectionReadyTurn::class)->startAfterGitHubLink($card);
        }
    }

    /**
     * @return array{user: SocialiteUser, token: array<string, mixed>}
     */
    private function githubUser(): array
    {
        /** @var AbstractProvider $driver */
        $driver = Socialite::driver('github');
        $token = $driver->getAccessTokenResponse($this->code);
        $accessToken = $token['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw new \RuntimeException('GitHub returned no access token.');
        }

        return ['user' => $driver->userFromToken($accessToken), 'token' => $token];
    }

    private function ownerOtherThan(mixed $githubId, User $user): ?User
    {
        return User::query()->where('github_id', $githubId)->where('id', '!=', $user->id)->first();
    }
}
