<?php

namespace App\Models;

use App\Models\Concerns\LogsChanges;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class AppUser extends Authenticatable implements FilamentUser, HasAvatar, HasName
{
    use HasApiTokens, HasRoles, Notifiable;
    use LogsChanges;

    protected $table = 'app_users';

    protected $primaryKey = 'user_id';

    protected $fillable = [
        'user_fname',
        'user_mname',
        'user_lname',
        'user_email',
        'user_avatar',
        'user_contact_no',
        'user_fb_profile_link',
        'user_dep_id',
        'is_active',
        'notify_asset_movements',
        'google_access_token',
        'google_refresh_token',
        'google_token_expires_at',
    ];

    public $timestamps = false;

    protected $hidden = ['password'];

    /** Never written to the activity log (secrets / refreshed on every login). */
    protected array $activityExclude = [
        'last_seen_at',
        'last_active_at',
        'google_access_token',
        'google_refresh_token',
        'google_token_expires_at',
    ];

    public function activityLabel(): string
    {
        return trim("{$this->user_fname} {$this->user_lname}") ?: (string) $this->user_email;
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'notify_asset_movements' => 'boolean',
            'last_seen_at' => 'datetime',
            'last_active_at' => 'datetime',
            'google_access_token' => 'encrypted',
            'google_refresh_token' => 'encrypted',
            'google_token_expires_at' => 'datetime',
        ];
    }

    /**
     * Online while the last request (of any kind, see TrackUserActivity) is recent.
     */
    public function isOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->gte(now()->subSeconds((int) config('presence.online_seconds')));
    }

    /**
     * @param  Builder<AppUser>  $query
     * @return Builder<AppUser>
     */
    public function scopeOnline(Builder $query): Builder
    {
        return $query->where('last_seen_at', '>=', now()->subSeconds((int) config('presence.online_seconds')));
    }

    // This method tells Filament what to display in the user menu
    public function getFullNameAttribute(): string
    {
        return trim("{$this->user_fname} {$this->user_lname}");
    }

    public function getFilamentName(): string
    {
        return "{$this->user_fname} {$this->user_lname}";
        // Or simply: return $this->user_email;
    }

    /** The password reset screens call the email column "email". */
    public function getEmailForPasswordReset(): string
    {
        return (string) $this->user_email;
    }

    public function routeNotificationForMail(): string
    {
        return (string) $this->user_email;
    }

    /**
     * There is no remember-me column. Filament's reset screen does forceFill([name => token]),
     * and an empty name crashes Eloquent, so give it a name and ignore the value (see below).
     */
    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }

    /** Swallows the token so nothing is written to a column that does not exist. */
    public function setRememberTokenAttribute(mixed $value): void
    {
        //
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return (bool) $this->is_active;
    }

    /**
     * Only super admins may use the Impersonate action (filament-impersonate).
     */
    public function canImpersonate(): bool
    {
        return $this->hasRole('super_admin');
    }

    /**
     * Super admin accounts can never be impersonated, and inactive users can't be logged into.
     */
    public function canBeImpersonated(): bool
    {
        return $this->is_active && ! $this->hasRole('super_admin');
    }

    /**
     * Scope a query to only include active users.
     * Use this everywhere a list of users is fetched for
     * authentication, notifications, or emails.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'user_dep_id');
    }

    public function workOrders(): BelongsToMany
    {
        return $this->belongsToMany(WorkOrder::class, 'work_order_assignments', 'woa_worker_id', 'woa_wo_id', 'user_id', 'wo_id');
    }

    public function reportSubmissions(): BelongsToMany
    {
        return $this->belongsToMany(
            ReportSubmission::class,
            'worker_reports',
            'wr_worker_id',
            'wr_rs_id',
            'user_id',
            'rs_id'
        );
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->user_avatar ?: 'https://ui-avatars.com/api/?name='.urlencode($this->user_fname.' '.$this->user_lname).'&color=FFFFFF&background=03449d';
    }
}
