<?php

namespace App\Filament\Helper;

use App\Models\AppUser;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class CustomLogin extends Login
{
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getEmailFormComponent(),
                $this->getPasswordFormComponent(),
            ]);
    }

    protected function getCredentialsFromFormData(array $data): array
    {
        return [
            'email' => $data['email'],
            'password' => $data['password'],
        ];
    }

    public function authenticate(): ?LoginResponse
    {
        $key = 'login-attempt:'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $seconds = RateLimiter::availableIn($key);

            Notification::make()
                ->title('Locked Out')
                ->body("Too many failed attempts. Please wait {$seconds}s.")
                ->danger()
                ->persistent()
                ->send();

            throw ValidationException::withMessages([
                'data.email' => 'These credentials do not match our records.',
            ]);
        }

        try {
            $data = $this->form->getState();

            // An unknown, inactive or password-less account gets the same answer as a wrong password.
            $appUser = AppUser::query()
                ->where('user_email', $data['email'])
                ->where('is_active', true)
                ->first();

            if ($appUser === null || blank($appUser->password) || ! Hash::check($data['password'], $appUser->password)) {
                RateLimiter::hit($key, 60);

                if (RateLimiter::attempts($key) >= 3) {
                    // Third failure: lock out for 60 seconds.
                    RateLimiter::clear($key);
                    RateLimiter::hit($key, 60);
                    RateLimiter::hit($key, 60);
                    RateLimiter::hit($key, 60);

                    Notification::make()
                        ->title('Too many failures')
                        ->body('You are now locked out for a full 60 seconds.')
                        ->danger()
                        ->send();
                } else {
                    Notification::make()
                        ->title('Invalid Login')
                        ->body('Email or password is incorrect. Attempts remaining: '.(3 - RateLimiter::attempts($key)))
                        ->warning()
                        ->send();
                }

                return null;
            }

            RateLimiter::clear($key);

            Filament::auth()->login($appUser);

            // New session id on login to prevent session fixation (also rotates the CSRF token).
            session()->regenerate();

            Notification::make()
                ->title('Welcome back!')
                ->body("Hello {$appUser->getFilamentName()}")
                ->success()
                ->send();

            return app(LoginResponse::class);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Login failed: '.$e->getMessage());
            RateLimiter::hit($key, 60);

            Notification::make()
                ->title('Error')
                ->body('Something went wrong during sign-in.')
                ->danger()
                ->send();

            throw ValidationException::withMessages([
                'data.email' => 'These credentials do not match our records.',
            ]);
        }
    }
}
