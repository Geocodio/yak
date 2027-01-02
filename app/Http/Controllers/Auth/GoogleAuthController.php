<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    public function redirect(): RedirectResponse
    {
        /** @var RedirectResponse */
        return Socialite::driver('google')->redirect();
    }

    public function callback(): RedirectResponse
    {
        $googleUser = Socialite::driver('google')->user();

        $allowedDomains = $this->allowedDomains();

        $email = (string) $googleUser->getEmail();
        $atPos = mb_strpos($email, '@');
        $emailDomain = $atPos !== false ? mb_substr($email, $atPos + 1) : '';

        if (! in_array($emailDomain, $allowedDomains, true)) {
            return redirect()->route('login')->withErrors([
                'email' => 'Your email domain is not authorized to access this application.',
            ]);
        }

        $user = User::updateOrCreate(
            ['email' => $googleUser->getEmail()],
            [
                'name' => $googleUser->getName(),
                'avatar_url' => $googleUser->getAvatar(),
            ],
        );

        // Matches the address again: the person can change it on their profile while this sign-in runs.
        if ($googleUser instanceof AbstractUser && filter_var($googleUser->getRaw()['email_verified'] ?? false, FILTER_VALIDATE_BOOL)) {
            User::query()->whereKey($user->id)->where('email', $email)->update(['email_verified_at' => now()]);
        }

        if (
            $user->wasRecentlyCreated
            && config('claude-accounts.admin_user_ids') === []
            && User::query()->count() === 1
        ) {
            $user->forceFill(['is_admin' => true])->save();
        }

        Auth::login($user, remember: true);

        return redirect()->intended(route('home'));
    }

    /**
     * @return list<string>
     */
    private function allowedDomains(): array
    {
        $domains = array_map('trim', explode(',', (string) config('services.google.allowed_domains')));
        $domains = array_values(array_filter($domains, fn (string $domain): bool => $domain !== ''));

        abort_if($domains === [], 500, 'GOOGLE_OAUTH_ALLOWED_DOMAINS must be configured.');

        return $domains;
    }
}
