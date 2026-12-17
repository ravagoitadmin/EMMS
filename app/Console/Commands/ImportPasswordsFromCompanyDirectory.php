<?php

namespace App\Console\Commands;

use App\Models\AppUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportPasswordsFromCompanyDirectory extends Command
{
    protected $signature = 'users:import-passwords {--dry-run : Count the passwords that would be copied without writing anything}';

    protected $description = 'Copies each existing password from the company users directory (read only) to the EMS user with the same email, once';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $copied = 0;
        $skipped = 0;

        $rows = DB::connection('auth_db')->table('usr')
            ->whereNotNull('email')->where('email', '!=', '')
            ->whereNotNull('userPassword')
            ->get(['email', 'userPassword']);

        foreach ($rows as $row) {
            $user = AppUser::query()->whereRaw('lower(user_email) = ?', [strtolower(trim($row->email))])->first();

            // Only real password hashes, and never over a password already set in EMS.
            if ($user === null || filled($user->password) || password_get_info($row->userPassword)['algo'] === null) {
                $skipped++;

                continue;
            }

            if (! $dryRun) {
                DB::table('app_users')->where('user_id', $user->user_id)->update(['password' => $row->userPassword]);
            }

            $copied++;
        }

        $this->info(($dryRun ? 'Would copy ' : 'Copied ')."{$copied} password(s); skipped {$skipped} (no EMS user, already set, or not a password hash).");

        return self::SUCCESS;
    }
}
