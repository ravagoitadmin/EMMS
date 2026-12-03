<?php

namespace App\Services\AppSheet;

use App\Models\AppUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Keeps the AppSheet "users" and "user_role" tabs in step with the technicians and verifiers in EMS: an active EMS
 * user with the technician or verifier role has a user row and one user_role row per role there; a role taken away
 * (or the user deactivated or deleted) removes that user_role row, so AppSheet stops giving them the work.
 *
 * Only the technician and verifier roles are touched; managers and other rows in those tabs are left alone.
 */
class AppSheetMemberPusher
{
    public const ROLES = ['technician', 'verifier'];

    public function __construct(private readonly AppSheetClient $client) {}

    /**
     * Brings one person (by email) up to date.
     *
     * @return array{added: int, removed: int, users: int}
     */
    public function syncEmail(string $email): array
    {
        $email = strtolower(trim($email));
        $condition = 'LOWER([ur_user_id]) = '.AppSheetClient::quote($email);

        return $this->reconcile(
            $this->wanted(fn ($query) => $query->whereRaw('lower(user_email) = ?', [$email])),
            $this->client->find('user_role', $condition),
            $this->client->find('users', 'LOWER([user_email]) = '.AppSheetClient::quote($email)),
        );
    }

    /**
     * Compares everyone: adds what is missing and removes technician / verifier roles of people no longer in EMS.
     *
     * @return array{added: int, removed: int, users: int}
     */
    public function syncAll(): array
    {
        return $this->reconcile($this->wanted(), $this->client->find('user_role'), $this->client->find('users'));
    }

    /**
     * @param  Collection<string, array{name: string, department: string, roles: list<string>}>  $wanted  by lowercased email
     * @param  list<array<string, mixed>>  $roleRows
     * @param  list<array<string, mixed>>  $userRows
     * @return array{added: int, removed: int, users: int}
     */
    private function reconcile(Collection $wanted, array $roleRows, array $userRows): array
    {
        $current = collect($roleRows)
            ->filter(fn (array $row): bool => in_array(strtolower((string) ($row['ur_role_id'] ?? '')), self::ROLES, true))
            ->map(fn (array $row): array => [
                'id' => (string) ($row['ur_id'] ?? ''),
                'email' => strtolower(trim((string) ($row['ur_user_id'] ?? ''))),
                'role' => strtolower((string) $row['ur_role_id']),
            ]);

        // A role nobody holds in EMS yet (e.g. verifiers before they are set up) is never taken away in AppSheet,
        // so the people doing that work there keep it until EMS has its own list.
        $rolesHeldInEms = $this->rolesHeldInEms();

        $toRemove = $current
            ->reject(fn (array $row): bool => in_array($row['role'], $wanted->get($row['email'])['roles'] ?? [], true))
            ->filter(fn (array $row): bool => $row['id'] !== '' && in_array($row['role'], $rolesHeldInEms, true));

        $toAdd = [];

        foreach ($wanted as $email => $person) {
            foreach ($person['roles'] as $role) {
                if (! $current->contains(fn (array $row): bool => $row['email'] === $email && $row['role'] === $role)) {
                    $toAdd[] = ['ur_id' => AppSheetClient::newId(), 'ur_user_id' => $email, 'ur_role_id' => $role];
                }
            }
        }

        $existingUsers = collect($userRows)->keyBy(fn (array $row): string => strtolower(trim((string) ($row['user_email'] ?? ''))));
        $newUsers = [];
        $changedUsers = [];

        foreach ($wanted as $email => $person) {
            $row = ['user_email' => $email, 'user_fullname' => $person['name'], 'user_dep_code' => $person['department']];
            $existing = $existingUsers->get($email);

            if ($existing === null) {
                $newUsers[] = $row;
            } elseif ((string) ($existing['user_fullname'] ?? '') !== $row['user_fullname'] || strcasecmp((string) ($existing['user_dep_code'] ?? ''), $row['user_dep_code']) !== 0) {
                // Edit by the key AppSheet already has (its spelling of the email).
                $changedUsers[] = ['user_email' => (string) $existing['user_email']] + $row;
            }
        }

        // People first, then their roles; roles taken away last.
        $this->client->add('users', $newUsers);
        $this->client->edit('users', $changedUsers);
        $this->client->add('user_role', $toAdd);
        $this->client->delete('user_role', $toRemove->map(fn (array $row): array => ['ur_id' => $row['id']])->values()->all());

        return ['added' => count($toAdd), 'removed' => $toRemove->count(), 'users' => count($newUsers) + count($changedUsers)];
    }

    /**
     * @return list<string>
     */
    private function rolesHeldInEms(): array
    {
        return array_values(array_filter(self::ROLES, fn (string $role): bool => AppUser::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('name', $role))
            ->exists()));
    }

    /**
     * Active EMS technicians and verifiers, keyed by lowercased email.
     *
     * @param  (callable(Builder<AppUser>): mixed)|null  $scope
     * @return Collection<string, array{name: string, department: string, roles: list<string>}>
     */
    private function wanted(?callable $scope = null): Collection
    {
        return AppUser::query()
            ->with(['roles:id,name', 'department:dep_id,dep_code'])
            ->where('is_active', true)
            ->whereNotNull('user_email')
            ->whereHas('roles', fn ($query) => $query->whereIn('name', self::ROLES))
            ->when($scope, $scope)
            ->get()
            ->mapWithKeys(fn (AppUser $user): array => [strtolower(trim((string) $user->user_email)) => [
                'name' => trim("{$user->user_fname} {$user->user_lname}"),
                'department' => (string) $user->department?->dep_code,
                'roles' => $user->roles->pluck('name')->intersect(self::ROLES)->values()->all(),
            ]]);
    }
}
