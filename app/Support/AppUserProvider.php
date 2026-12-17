<?php

namespace App\Support;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Finds EMS users by the "email" the sign-in and password reset screens ask for, which is stored in user_email,
 * and only ever finds active users.
 */
class AppUserProvider extends EloquentUserProvider
{
    /**
     * @param  array<string, mixed>  $credentials
     */
    public function retrieveByCredentials(array $credentials): ?Authenticatable
    {
        if (array_key_exists('email', $credentials)) {
            $credentials['user_email'] = $credentials['email'];
            unset($credentials['email']);
        }

        $credentials['is_active'] = true;

        return parent::retrieveByCredentials($credentials);
    }
}
