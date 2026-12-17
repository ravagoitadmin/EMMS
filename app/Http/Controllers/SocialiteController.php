<?php

namespace App\Http\Controllers;

use App\Models\AppUser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;

class SocialiteController extends Controller
{
    /**
     * Sign-in asks only for the name, email and photo (Socialite's default openid, profile and email scopes), so
     * Google asks for consent once and does not show its permission screens on every login.
     */
    public function redirectToGoogle()
    {
        /** @var GoogleProvider $googleProvider */
        $googleProvider = Socialite::driver('google');

        return $googleProvider->redirect();
    }

    /**
     * Any active EMS user can sign in with the Google account that has their EMS email address.
     */
    public function handleGoogleCallback()
    {
        $key = 'google-login-attempt:'.request()->ip();
        $maxAttempts = 3;
        $decaySeconds = 60;

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);

            Notification::make()
                ->title('Locked Out')
                ->body("Too many failed attempts. Please wait {$seconds}s.")
                ->danger()
                ->persistent()
                ->send();

            return redirect('/login');
        }

        try {
            $googleUser = Socialite::driver('google')->user();
            $appUser = AppUser::query()->where('user_email', $googleUser->getEmail())->first();

            if (! $appUser) {
                RateLimiter::hit($key, $decaySeconds);

                $remaining = $maxAttempts - RateLimiter::attempts($key);
                $lockedOut = RateLimiter::tooManyAttempts($key, $maxAttempts);

                Notification::make()
                    ->title($lockedOut ? 'Too Many Failures' : 'Invalid Login')
                    ->body(
                        $lockedOut
                            ? "You are now locked out for {$decaySeconds} seconds."
                            : "User not found. Attempts remaining: {$remaining}"
                    )
                    ->when($lockedOut, fn ($n) => $n->danger())
                    ->when(! $lockedOut, fn ($n) => $n->warning())
                    ->send();

                return redirect('/login');
            }

            if (! $appUser->is_active) {
                Notification::make()
                    ->title('Account Inactive')
                    ->body('Your account is currently inactive. Please contact your administrator.')
                    ->danger()
                    ->send();

                return redirect('/login');
            }

            if ($googleUser->getAvatar() && $appUser->user_avatar !== $googleUser->getAvatar()) {
                $appUser->update(['user_avatar' => $googleUser->getAvatar()]);
            }

            RateLimiter::clear($key);

            Filament::auth()->login($appUser);

            // Full session regeneration to prevent session fixation
            request()->session()->regenerate();

            Notification::make()
                ->title('Welcome back!')
                ->body("Hello {$appUser->getFilamentName()}")
                ->success()
                ->send();

            return redirect()->intended(Filament::getPanel('admin')->getUrl());
        } catch (\Exception $e) {
            Log::error('Google login failed', [
                'message' => $e->getMessage(),
                'ip' => request()->ip(),
            ]);

            RateLimiter::hit($key, $decaySeconds);

            Notification::make()
                ->title('Error')
                ->body('Something went wrong during Google sign-in.')
                ->danger()
                ->send();

            return redirect('/login');
        }
    }
}
