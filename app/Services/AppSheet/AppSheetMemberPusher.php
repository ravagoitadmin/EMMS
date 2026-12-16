<?php

namespace App\Services\AppSheet;

use App\Models\AppUser;
use App\Models\Department;
use App\Models\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the AppSheet "users", "roles" and "user_role" tabs in step with EMS: every active EMS user has a user row and
 * one user_role row per role. A role taken away (or the user deactivated or deleted) removes that user_role row, so
 * AppSheet stops giving them the work.
 *
 * Nothing else is ever deleted: user and role rows stay, as do user_role rows of roles EMS does not have. Departments
 * a user belongs to that AppSheet does not list yet are added.
 */
class AppSheetMemberPusher
{
    /** The roles a maintenance manager gives their own members on the Technicians screen. */
    public const ROLES = ['technician', 'verifier'];

    /**
     * Roles that may still be kept in AppSheet only: until someone in EMS holds one, people not holding it in EMS
     * keep it there.
     */
    private const KEPT_UNTIL_HELD = ['verifier'];

    public function __construct(private readonly AppSheetClient $client) {}

    /**
     * One sync at a time: two at once (the scheduled one and a job after a save) would both see a row missing and
     * add it twice.
     *
     * @template T
     *
     * @param  callable(): T  $sync
     * @return T
     */
    private function oneAtATime(callable $sync): mixed
    {
        return Cache::lock('appsheet:members', 300)->block(30, $sync);
    }

    /**
     * Brings one person (by email) up to date.
     *
     * @return array{added: int, removed: int, users: int, roles: int, departments: int}
     */
    public function syncEmail(string $email): array
    {
        $email = strtolower(trim($email));
        $condition = 'LOWER([ur_user_id]) = '.AppSheetClient::quote($email);

        return $this->oneAtATime(fn (): array => $this->reconcile(
            $this->wanted(fn ($query) => $query->whereRaw('lower(user_email) = ?', [$email])),
            // EMS asked for this address: it knows what it holds now, even when that is nothing.
            [$email],
            $this->client->find('user_role', $condition),
            $this->client->find('users', 'LOWER([user_email]) = '.AppSheetClient::quote($email)),
        ));
    }

    /**
     * Compares everyone: adds what is missing and removes roles people no longer hold in EMS.
     *
     * @return array{added: int, removed: int, users: int, roles: int, departments: int}
     */
    public function syncAll(): array
    {
        return $this->oneAtATime(function (): array {
            $knownEmails = AppUser::query()->whereNotNull('user_email')->pluck('user_email')
                ->map(fn (string $email): string => strtolower(trim($email)))
                ->all();

            return $this->reconcile($this->wanted(), $knownEmails, $this->client->find('user_role'), $this->client->find('users'));
        });
    }

    /**
     * @param  Collection<string, array{name: string, department: string, roles: list<string>}>  $wanted  by lowercased email
     * @param  list<string>  $knownEmails  lowercased emails EMS has an answer for
     * @param  list<array<string, mixed>>  $roleRows
     * @param  list<array<string, mixed>>  $userRows
     * @return array{added: int, removed: int, users: int, roles: int, departments: int}
     */
    private function reconcile(Collection $wanted, array $knownEmails, array $roleRows, array $userRows): array
    {
        // Role names and departments first: the user and user_role rows refer to them.
        $roles = $this->syncRoleNames();
        $departments = $this->addMissingDepartments($wanted);

        $emsRoles = Role::query()->pluck('name')->map(fn (string $name): string => strtolower($name))->all();

        $current = collect($roleRows)
            ->filter(fn (array $row): bool => in_array(strtolower((string) ($row['ur_role_id'] ?? '')), $emsRoles, true))
            ->map(fn (array $row): array => [
                'id' => (string) ($row['ur_id'] ?? ''),
                'email' => strtolower(trim((string) ($row['ur_user_id'] ?? ''))),
                'role' => strtolower((string) $row['ur_role_id']),
            ]);

        // A role nobody holds is only taken from people EMS knows, so an empty or half-loaded EMS removes nothing.
        $heldRoles = $this->rolesHeldInEms();
        $known = array_flip($knownEmails);

        $toRemove = $current
            ->reject(fn (array $row): bool => in_array($row['role'], $wanted->get($row['email'])['roles'] ?? [], true))
            ->filter(fn (array $row): bool => $row['id'] !== '' && (in_array($row['role'], $heldRoles, true)
                || (isset($known[$row['email']]) && ! in_array($row['role'], self::KEPT_UNTIL_HELD, true))));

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

        return [
            'added' => count($toAdd),
            'removed' => $toRemove->count(),
            'users' => count($newUsers) + count($changedUsers),
            'roles' => $roles,
            'departments' => $departments,
        ];
    }

    /**
     * Adds the EMS roles the "roles" tab lacks and renames the ones shown differently there.
     *
     * @return int rows added or renamed
     */
    private function syncRoleNames(): int
    {
        $existing = collect($this->client->find('roles'))->keyBy(fn (array $row): string => strtolower((string) ($row['role_id'] ?? '')));
        $new = [];
        $renamed = [];

        foreach (Role::query()->orderBy('id')->get() as $role) {
            $row = ['role_id' => $role->name, 'role_name' => $role->display_name ?: str($role->name)->headline()->toString()];
            $current = $existing->get(strtolower($role->name));

            if ($current === null) {
                $new[] = $row;
            } elseif ((string) ($current['role_name'] ?? '') !== $row['role_name']) {
                $renamed[] = ['role_id' => (string) $current['role_id']] + $row;
            }
        }

        $this->client->add('roles', $new);
        $this->client->edit('roles', $renamed);

        return count($new) + count($renamed);
    }

    /**
     * @param  Collection<string, array{name: string, department: string, roles: list<string>}>  $wanted
     * @return int rows added
     */
    private function addMissingDepartments(Collection $wanted): int
    {
        $codes = $wanted->pluck('department')->filter()->unique()->values();

        if ($codes->isEmpty()) {
            return 0;
        }

        $listed = collect($this->client->find('departments'))->map(fn (array $row): string => strtoupper((string) ($row['dep_code'] ?? '')))->all();
        $missing = $codes->reject(fn (string $code): bool => in_array(strtoupper($code), $listed, true))->all();

        $rows = $missing === [] ? [] : Department::query()->whereIn('dep_code', $missing)->orderBy('dep_id')->get()
            ->map(fn (Department $department): array => [
                'dep_code' => $department->dep_code,
                'dep_name' => $department->dep_name,
                'is_maintenance' => $department->is_maintenance ? 'TRUE' : 'FALSE',
            ])->all();

        $this->client->add('departments', $rows);

        return count($rows);
    }

    /**
     * @return list<string>
     */
    private function rolesHeldInEms(): array
    {
        return Role::query()
            ->whereHas('users', fn (Builder $query) => $query->where('is_active', true))
            ->pluck('name')
            ->map(fn (string $name): string => strtolower($name))
            ->all();
    }

    /**
     * Active EMS users, keyed by lowercased email.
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
            ->where('user_email', '!=', '')
            ->when($scope, $scope)
            ->orderBy('user_id')
            ->get()
            ->mapWithKeys(fn (AppUser $user): array => [strtolower(trim((string) $user->user_email)) => [
                'name' => trim("{$user->user_fname} {$user->user_lname}"),
                'department' => (string) $user->department?->dep_code,
                'roles' => $user->roles->pluck('name')->map(fn (string $name): string => strtolower($name))->values()->all(),
            ]]);
    }
}
