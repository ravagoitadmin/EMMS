<?php

namespace Tests\Feature;

use App\Models\AppUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GoogleSignInScopesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'activitylog.enabled' => false,
            'services.google.client_id' => 'client-id',
            'services.google.client_secret' => 'client-secret',
            'services.google.redirect' => 'https://ems.test/auth/google/callback',
        ]);

        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();

        Schema::create('app_users', function (Blueprint $table): void {
            $table->id('user_id');
            $table->string('user_fname')->nullable();
            $table->string('user_lname')->nullable();
            $table->string('user_email')->nullable();
            $table->string('user_avatar')->nullable();
            $table->unsignedBigInteger('user_dep_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function user(string $email, bool $active = true): AppUser
    {
        return AppUser::create(['user_fname' => 'Test', 'user_lname' => 'User', 'user_email' => $email, 'is_active' => $active]);
    }

    private function googleReturns(string $email): void
    {
        $googleUser = (new SocialiteUser)
            ->setToken('new-access-token')
            ->map(['email' => $email, 'avatar' => null]);

        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    public function test_a_sign_in_asks_only_for_name_and_email_and_never_forces_the_consent_screen(): void
    {
        parse_str((string) parse_url((string) $this->get('/auth/google')->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame(['openid', 'profile', 'email'], explode(' ', $query['scope']));
        $this->assertArrayNotHasKey('prompt', $query);
        $this->assertArrayNotHasKey('access_type', $query);
    }

    public function test_an_active_ems_user_signs_in_with_google_with_any_email_address(): void
    {
        $technician = $this->user('someone@gmail.com');
        $this->googleReturns('someone@gmail.com');

        $this->get('/auth/google/callback')->assertRedirect();

        $this->assertAuthenticatedAs($technician);
    }

    public function test_an_email_that_is_not_an_ems_user_cannot_sign_in(): void
    {
        $this->googleReturns('stranger@gmail.com');

        $this->get('/auth/google/callback')->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_an_inactive_user_cannot_sign_in(): void
    {
        $this->user('gone@gmail.com', active: false);
        $this->googleReturns('gone@gmail.com');

        $this->get('/auth/google/callback')->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_the_mailbox_sign_in_link_no_longer_exists(): void
    {
        $this->get('/auth/google/mailbox')->assertNotFound();
    }
}
