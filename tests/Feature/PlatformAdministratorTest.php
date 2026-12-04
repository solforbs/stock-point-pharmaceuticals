<?php

namespace Tests\Feature;

use App\Console\Commands\CreateAdminUser;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

/**
 * The System Administrator is a platform-level account: no institution, no
 * branch, home at /platform — and institution users are not affected.
 */
class PlatformAdministratorTest extends TestCase
{
    use BuildsBlueprintWorld;

    private const PASSWORD = 'a-long-enough-password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        (new PermissionSeeder)->run();
        (new RoleSeeder)->run();
    }

    private function createSystemAdministrator(): User
    {
        $this->artisan('user:create-admin', ['email' => 'sysadmin@stockpoint.test', '--password' => self::PASSWORD])->assertSuccessful();

        return User::where('email', 'sysadmin@stockpoint.test')->firstOrFail();
    }

    public function test_the_system_administrator_belongs_to_no_institution_branch_or_role(): void
    {
        $admin = $this->createSystemAdministrator();

        $this->assertNull($admin->organisation_id);
        $this->assertTrue($admin->is_platform_admin);
        $this->assertSame(0, DB::table(config('permission.table_names.model_has_roles'))->where('model_id', $admin->id)->count());
        $this->assertFalse(Role::withoutGlobalScopes()->where('name', CreateAdminUser::SYSTEM_ADMINISTRATOR)->exists(), 'no institution provisions the role any more');
    }

    public function test_it_signs_in_and_is_told_it_has_no_institution_so_the_app_opens_the_platform_console(): void
    {
        $this->createSystemAdministrator();

        $this->postJson('/auth/login', ['email' => 'sysadmin@stockpoint.test', 'password' => self::PASSWORD])->assertOk();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('is_platform_admin', true)
            ->assertJsonPath('organisation', null)
            ->assertJsonPath('organisation_id', null)
            ->assertJsonPath('subscription', null)
            ->assertJsonPath('active_branch_id', null)
            ->assertJsonPath('branches', [])
            ->assertJsonPath('modules', [])
            ->assertJsonPath('permissions', []);
    }

    public function test_it_runs_the_platform_console(): void
    {
        Sanctum::actingAs($this->createSystemAdministrator());

        $this->getJson('/api/platform/tenants')->assertOk();
        $this->getJson('/api/platform/quote-requests')->assertOk();
        $this->getJson('/api/platform/plans')->assertOk();
        $this->getJson('/api/platform/payments')->assertOk();
        $this->getJson('/api/admin/system-health')->assertOk();
        $this->getJson('/api/platform/administrators')->assertOk()->assertJsonPath('0.email', 'sysadmin@stockpoint.test');
        $this->getJson('/api/platform/audit-log')->assertOk()->assertJsonPath('data.0.action', 'PLATFORM_ADMIN_CREATED');
        $this->getJson('/api/platform/audit-log?platform_only=1')->assertOk();
    }

    public function test_it_cannot_reach_any_institutions_data(): void
    {
        Sanctum::actingAs($this->createSystemAdministrator());

        foreach (['/api/products', '/api/dashboard/summary', '/api/users', '/api/sales', '/api/finance/trial-balance'] as $path) {
            $this->getJson($path)->assertStatus(403)->assertJsonPath('error.code', 'NO_INSTITUTION');
        }
    }

    public function test_a_legacy_platform_account_still_attached_to_an_institution_is_kept_out_of_its_data(): void
    {
        $this->user->forceFill(['is_platform_admin' => true])->save();
        Sanctum::actingAs($this->user);

        $this->getJson('/api/products')->assertStatus(403)->assertJsonPath('error.code', 'NO_INSTITUTION');
        $this->getJson('/api/user')->assertOk()->assertJsonPath('organisation', null);
        $this->getJson('/api/platform/tenants')->assertOk();
    }

    public function test_institution_users_are_unaffected_and_cannot_open_the_console(): void
    {
        $this->grantPermissions(['product.view']);
        Sanctum::actingAs($this->user);

        $me = $this->getJson('/api/user')->assertOk()->assertJsonPath('organisation.id', $this->user->organisation_id)->json();
        $this->assertEmpty($me['is_platform_admin'] ?? false);
        $this->getJson('/api/user')->assertOk()->assertJsonPath('active_branch_id', $this->branch->id);
        $this->getJson('/api/products')->assertOk();
        $this->getJson('/api/platform/tenants')->assertStatus(403);
        $this->getJson('/api/platform/audit-log')->assertStatus(403);
    }

    public function test_the_console_command_will_not_turn_an_institution_account_into_a_system_administrator(): void
    {
        $this->artisan('platform:admin', ['email' => $this->user->email])->assertFailed();
        $this->assertFalse($this->user->fresh()->is_platform_admin);
    }

    public function test_an_institution_owner_still_comes_from_full_access_and_holds_no_platform_power(): void
    {
        $this->artisan('user:create-admin', ['email' => 'owner@stockpoint.test', '--password' => self::PASSWORD, '--full-access' => true])->assertSuccessful();
        $owner = User::where('email', 'owner@stockpoint.test')->firstOrFail();

        $this->assertSame($this->user->organisation_id, $owner->organisation_id);
        $this->assertFalse($owner->is_platform_admin);

        Sanctum::actingAs($owner);
        $this->getJson('/api/products')->assertOk();
        $this->getJson('/api/platform/tenants')->assertStatus(403);
    }

    public function test_the_migration_converts_old_system_administrators_but_leaves_working_directors_alone(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $role = fn (string $name) => Role::withoutGlobalScopes()->firstOrCreate(['organisation_id' => $this->user->organisation_id, 'name' => $name, 'guard_name' => 'web', 'branch_id' => null]);
        $make = function (string $email, array $roles) use ($registrar, $role): User {
            $user = User::create(['name' => $email, 'username' => $email, 'email' => $email, 'password' => self::PASSWORD]);
            $user->forceFill(['organisation_id' => $this->user->organisation_id, 'is_active' => true])->save();
            $registrar->setPermissionsTeamId($this->branch->id);
            foreach ($roles as $name) {
                $user->assignRole($role($name));
            }
            $registrar->setPermissionsTeamId(null);

            return $user;
        };
        $legacy = $make('old-sysadmin@stockpoint.test', [CreateAdminUser::SYSTEM_ADMINISTRATOR]);
        $busy = $make('director-sysadmin@stockpoint.test', [CreateAdminUser::SYSTEM_ADMINISTRATOR, 'Director']);

        (include database_path('migrations/2026_12_04_140649_convert_system_administrators_to_platform_accounts.php'))->up();

        $legacy->refresh();
        $this->assertNull($legacy->organisation_id);
        $this->assertTrue($legacy->is_platform_admin);
        $this->assertSame(0, DB::table(config('permission.table_names.model_has_roles'))->where('model_id', $legacy->id)->count());

        $busy->refresh();
        $this->assertSame($this->user->organisation_id, $busy->organisation_id);
        $this->assertFalse($busy->is_platform_admin);
    }
}
