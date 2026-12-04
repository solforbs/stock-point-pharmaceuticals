<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The System Administrator is a platform-level account that belongs to no
 * institution (users.is_platform_admin, organisation_id NULL) and signs in to
 * the platform console. Accounts that were provisioned the old way — holding
 * the per-institution "System Administrator" role, or flagged as a platform
 * administrator while attached to an institution — are converted when the
 * institution role they hold is nothing else: the institution and the role
 * assignments are removed and the platform flag is set.
 *
 * An account that also holds a real institution role (for example a Director)
 * is a person doing institution work, so it is left exactly as it is and
 * logged; detach it deliberately, or give that person a separate account.
 */
return new class extends Migration
{
    private const ROLE = 'System Administrator';

    public function up(): void
    {
        $pivot = config('permission.table_names.model_has_roles');
        $roles = config('permission.table_names.roles');

        $sysAdminRoleIds = DB::table($roles)->where('name', self::ROLE)->pluck('id');

        $candidateIds = DB::table($pivot)->whereIn('role_id', $sysAdminRoleIds)->where('model_type', 'App\Models\User')->pluck('model_id')
            ->merge(DB::table('users')->where('is_platform_admin', true)->whereNotNull('organisation_id')->pluck('id'))
            ->unique();

        foreach ($candidateIds as $userId) {
            $hasOtherRole = DB::table($pivot)
                ->join($roles, "{$roles}.id", '=', "{$pivot}.role_id")
                ->where("{$pivot}.model_id", $userId)->where("{$pivot}.model_type", 'App\Models\User')
                ->where("{$roles}.name", '!=', self::ROLE)
                ->exists();

            if ($hasOtherRole) {
                Log::warning("User {$userId} holds an institution role besides System Administrator; left attached to its institution.");

                continue;
            }

            DB::table($pivot)->where('model_id', $userId)->where('model_type', 'App\Models\User')->delete();
            DB::table('users')->where('id', $userId)->update(['organisation_id' => null, 'is_platform_admin' => true]);
        }

        // The institution copies of the role are no longer provisioned; drop
        // the ones nobody holds (RoleSeeder retires the rest on its next run).
        foreach ($sysAdminRoleIds as $roleId) {
            if (! DB::table($pivot)->where('role_id', $roleId)->exists()) {
                DB::table(config('permission.table_names.role_has_permissions'))->where('role_id', $roleId)->delete();
                DB::table($roles)->where('id', $roleId)->delete();
            }
        }
    }

    public function down(): void
    {
        // Not reversible: the converted accounts no longer record which
        // institution they were attached to.
    }
};
