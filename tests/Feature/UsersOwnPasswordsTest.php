<?php

namespace Tests\Feature;

use App\Models\AppUser;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UsersOwnPasswordsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);

        Schema::create('app_users', function (Blueprint $table): void {
            $table->id('user_id');
            $table->string('user_fname')->nullable();
            $table->string('user_lname')->nullable();
            $table->string('user_email')->nullable();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('user_dep_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    private function companyDirectory(array $rows): void
    {
        config(['database.connections.auth_db' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('auth_db');

        Schema::connection('auth_db')->create('usr', function (Blueprint $table): void {
            $table->string('userId')->primary();
            $table->string('email')->nullable();
            $table->string('userPassword')->nullable();
        });

        DB::connection('auth_db')->table('usr')->insert($rows);
    }

    public function test_import_copies_the_existing_password_hashes_by_email_and_changes_nothing_in_the_company_directory(): void
    {
        $hash = Hash::make('their-old-password');
        $this->companyDirectory([
            ['userId' => 'U1', 'email' => 'Jane@Example.com', 'userPassword' => $hash],
            ['userId' => 'U2', 'email' => 'nobody@example.com', 'userPassword' => Hash::make('x')],
            ['userId' => 'U3', 'email' => null, 'userPassword' => Hash::make('y')],
        ]);
        $jane = AppUser::create(['user_fname' => 'Jane', 'user_lname' => 'Doe', 'user_email' => 'jane@example.com']);
        $tech = AppUser::create(['user_fname' => 'Tech', 'user_lname' => 'Nician', 'user_email' => 'tech@gmail.com']);

        $this->artisan('users:import-passwords')->assertSuccessful();

        $this->assertSame($hash, $jane->fresh()->password);
        $this->assertNull($tech->fresh()->password);
        $this->assertSame(3, DB::connection('auth_db')->table('usr')->count());
        $this->assertSame($hash, DB::connection('auth_db')->table('usr')->where('userId', 'U1')->value('userPassword'));
    }

    public function test_import_never_replaces_a_password_that_was_already_set_in_ems(): void
    {
        $this->companyDirectory([['userId' => 'U1', 'email' => 'jane@example.com', 'userPassword' => Hash::make('company-password')]]);
        $jane = AppUser::create(['user_fname' => 'Jane', 'user_lname' => 'Doe', 'user_email' => 'jane@example.com']);
        $jane->forceFill(['password' => 'ems-password'])->save();

        $this->artisan('users:import-passwords')->assertSuccessful();

        $this->assertTrue(Hash::check('ems-password', $jane->fresh()->password));
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->companyDirectory([['userId' => 'U1', 'email' => 'jane@example.com', 'userPassword' => Hash::make('company-password')]]);
        $jane = AppUser::create(['user_fname' => 'Jane', 'user_lname' => 'Doe', 'user_email' => 'jane@example.com']);

        $this->artisan('users:import-passwords', ['--dry-run' => true])->expectsOutputToContain('1')->assertSuccessful();

        $this->assertNull($jane->fresh()->password);
    }

    public function test_the_password_reset_email_finds_the_user_by_email_and_goes_to_their_address(): void
    {
        Notification::fake();
        $user = AppUser::create(['user_fname' => 'Jane', 'user_lname' => 'Doe', 'user_email' => 'jane@gmail.com', 'is_active' => true]);

        $status = Password::broker()->sendResetLink(['email' => 'jane@gmail.com']);

        $this->assertSame(Password::RESET_LINK_SENT, $status);
        Notification::assertSentTo($user, ResetPassword::class, fn ($notification, array $channels): bool => $channels === ['mail']);
        $this->assertSame('jane@gmail.com', $user->routeNotificationFor('mail'));
    }

    public function test_an_unknown_or_inactive_email_gets_no_reset_link(): void
    {
        Notification::fake();
        AppUser::create(['user_fname' => 'Gone', 'user_lname' => 'User', 'user_email' => 'gone@gmail.com', 'is_active' => false]);

        $this->assertSame(Password::INVALID_USER, Password::broker()->sendResetLink(['email' => 'gone@gmail.com']));
        $this->assertSame(Password::INVALID_USER, Password::broker()->sendResetLink(['email' => 'who@gmail.com']));
        Notification::assertNothingSent();
    }

    public function test_the_reset_screen_can_rotate_the_remember_token_without_a_column(): void
    {
        $user = AppUser::create(['user_fname' => 'Jane', 'user_lname' => 'Doe', 'user_email' => 'jane@gmail.com', 'is_active' => true]);

        $user->forceFill([
            $user->getRememberTokenName() => 'rotated-token',
            'password' => 'brand-new-password',
        ])->save();

        $this->assertTrue(Hash::check('brand-new-password', $user->fresh()->password));
        $this->assertArrayNotHasKey('remember_token', $user->fresh()->getAttributes());
    }

    public function test_a_password_can_be_set_through_the_reset_link(): void
    {
        $user = AppUser::create(['user_fname' => 'Jane', 'user_lname' => 'Doe', 'user_email' => 'jane@gmail.com', 'is_active' => true]);
        $token = Password::broker()->createToken($user);

        $status = Password::broker()->reset(
            ['email' => 'jane@gmail.com', 'password' => 'brand-new-password', 'password_confirmation' => 'brand-new-password', 'token' => $token],
            function (AppUser $user, string $password): void {
                $user->setRememberToken('ignored');
                $user->forceFill(['password' => $password])->save();
            },
        );

        $this->assertSame(Password::PASSWORD_RESET, $status);
        $this->assertTrue(Hash::check('brand-new-password', $user->fresh()->password));
    }
}
