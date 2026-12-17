<?php

namespace Tests\Feature;

use App\Filament\Helper\ChangePassword;
use App\Models\AppUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

class ChangePasswordTest extends TestCase
{
    private AppUser $user;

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

        $this->user = AppUser::create(['user_fname' => 'Jane', 'user_lname' => 'Doe', 'user_email' => 'jane@example.com', 'is_active' => true]);
        $this->user->forceFill(['password' => 'old-password'])->save();
    }

    public function test_password_update_writes_the_users_own_password(): void
    {
        $this->actingAs($this->user);

        $this->invokeHandleRecordUpdate($this->user, Hash::make('new-password'));

        $this->assertTrue(Hash::check('new-password', $this->user->fresh()->password));
        $this->assertFalse(Hash::check('old-password', $this->user->fresh()->password));
    }

    public function test_already_hashed_password_is_not_hashed_twice(): void
    {
        $this->actingAs($this->user);
        $hashedPassword = Hash::make('new-password');

        $this->invokeHandleRecordUpdate($this->user, $hashedPassword);

        $this->assertSame($hashedPassword, $this->user->fresh()->password);
    }

    public function test_form_fields_are_cleared_after_a_successful_submission(): void
    {
        $this->actingAs($this->user);

        Livewire::test(ChangePassword::class)
            ->fillForm([
                'password' => 'new-password',
                'passwordConfirmation' => 'new-password',
                'currentPassword' => 'old-password',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.password', null)
            ->assertSet('data.passwordConfirmation', null)
            ->assertSet('data.currentPassword', null);

        $this->assertTrue(Hash::check('new-password', $this->user->fresh()->password));
    }

    public function test_form_fields_are_kept_when_the_current_password_is_wrong(): void
    {
        $this->actingAs($this->user);

        Livewire::test(ChangePassword::class)
            ->fillForm([
                'password' => 'new-password',
                'passwordConfirmation' => 'new-password',
                'currentPassword' => 'wrong-password',
            ])
            ->call('save')
            ->assertHasFormErrors(['currentPassword'])
            ->assertSet('data.currentPassword', 'wrong-password');

        $this->assertTrue(Hash::check('old-password', $this->user->fresh()->password));
    }

    public function test_someone_who_signs_in_with_google_can_set_a_first_password_without_a_current_one(): void
    {
        $googleUser = AppUser::create(['user_fname' => 'Gina', 'user_lname' => 'Google', 'user_email' => 'gina@example.com', 'is_active' => true]);
        $this->actingAs($googleUser);

        Livewire::test(ChangePassword::class)
            ->fillForm(['password' => 'first-password', 'passwordConfirmation' => 'first-password'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(Hash::check('first-password', $googleUser->fresh()->password));
    }

    public function test_the_password_is_never_returned_when_the_user_is_converted_to_an_array(): void
    {
        $this->assertArrayNotHasKey('password', $this->user->toArray());
    }

    private function invokeHandleRecordUpdate(AppUser $appUser, string $hashedPassword): void
    {
        $method = new ReflectionMethod(ChangePassword::class, 'handleRecordUpdate');
        $method->invoke(new ChangePassword, $appUser, ['password' => $hashedPassword]);
    }
}
