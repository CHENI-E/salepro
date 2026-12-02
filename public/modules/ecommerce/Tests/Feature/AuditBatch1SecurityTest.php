<?php

namespace Modules\Ecommerce\Tests\Feature;

use App\Http\Middleware\EnforceWarehouseAccess;
use App\Models\Customer;
use App\Models\Roles;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Modules\Ecommerce\Http\Middleware\Ecommerce;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuditBatch1SecurityTest extends TestCase
{
    use DatabaseTransactions;

    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.user_verified' => true]);
        Cache::flush();
        DB::table('ecommerce_settings')->update(['storefront_enabled' => true]);
        $this->withoutMiddleware(EnforceWarehouseAccess::class);
        $this->withoutMiddleware(Ecommerce::class);
        $this->suffix = bin2hex(random_bytes(5));
        auth()->logout();
        session()->forget([
            'verification_code',
            'ecommerce_password_reset_challenge',
            'ecommerce_password_reset_authorization',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_c01_phone_identifier_alone_cannot_authenticate_another_customer(): void
    {
        $victim = $this->customerUser('victim');

        $this->post(route('customerLogin'), ['phone' => $victim->phone])
            ->assertSessionHasErrors('password');

        $this->assertGuest();
    }

    public function test_c01_mobile_login_requires_password_and_rejects_inactive_or_non_customer_accounts(): void
    {
        $active = $this->customerUser('mobile-active');
        $inactive = $this->customerUser('mobile-inactive', false);
        $staff = $this->userWithPermissions([]);

        $this->post(route('customer.mobileLogin'), ['phone' => $active->phone])->assertSessionHasErrors('password');
        $this->assertGuest();

        $this->post(route('customer.mobileLogin'), ['phone' => $inactive->phone, 'password' => 'password']);
        $this->assertGuest();

        $this->post(route('customer.mobileLogin'), ['phone' => $staff->phone, 'password' => 'password']);
        $this->assertGuest();
    }

    public function test_c01_valid_customer_email_and_phone_password_logins_still_work(): void
    {
        $customer = $this->customerUser('valid-login');

        $this->post(route('customerLogin'), [
            'email' => $customer->email,
            'password' => 'password',
        ])->assertRedirect(route('customer.profile'));
        $this->assertAuthenticatedAs($customer);

        auth()->logout();

        $this->post(route('customer.mobileLogin'), [
            'phone' => $customer->phone,
            'password' => 'password',
        ])->assertRedirect(route('customer.profile'));
        $this->assertAuthenticatedAs($customer);
    }

    public function test_c01_deleted_customer_is_rejected_even_with_the_correct_password(): void
    {
        $customer = $this->customerUser('deleted-login');
        $customer->update(['is_deleted' => true]);

        $this->post(route('customerLogin'), [
            'email' => $customer->email,
            'password' => 'password',
        ]);

        $this->assertGuest();
    }

    public function test_c02_password_reset_rejects_missing_or_invalid_proof(): void
    {
        $victim = $this->customerUser('reset-victim');
        $oldHash = $victim->password;

        $this->post(route('changePass'), [
            'id' => $victim->id,
            'password' => 'stolen-password',
            'password_confirmation' => 'stolen-password',
        ])->assertSessionHasErrors('code');

        $this->assertSame($oldHash, $victim->fresh()->password);

        $this->withSession($this->resetChallenge($victim, '123456'))
            ->post(route('getPass'), ['id' => $victim->id, 'code' => '654321'])
            ->assertSessionHasErrors('code');
    }

    public function test_c02_password_reset_proof_is_account_bound_and_expires(): void
    {
        $owner = $this->customerUser('reset-owner');
        $victim = $this->customerUser('reset-other');

        $this->withSession($this->resetChallenge($owner, '123456'))
            ->post(route('getPass'), ['id' => $victim->id, 'code' => '123456'])
            ->assertSessionHasErrors('code');

        Carbon::setTestNow(now()->addMinutes(16));
        $this->withSession($this->resetChallenge($owner, '123456', now()->subMinute()))
            ->post(route('getPass'), ['id' => $owner->id, 'code' => '123456'])
            ->assertSessionHasErrors('code');
    }

    public function test_c02_valid_password_reset_is_single_use(): void
    {
        $user = $this->customerUser('reset-valid');
        $session = $this->resetChallenge($user, '123456');

        $this->withSession($session)
            ->post(route('getPass'), ['id' => $user->id, 'code' => '123456'])
            ->assertRedirect(route('customer.changePasswordForm'));

        $this->post(route('changePass'), [
            'id' => $user->id,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertRedirect(route('customer.login'));

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));

        $firstHash = $user->fresh()->password;
        $this->post(route('changePass'), [
            'id' => $user->id,
            'password' => 'replayed-password',
            'password_confirmation' => 'replayed-password',
        ])->assertSessionHasErrors('code');
        $this->assertSame($firstHash, $user->fresh()->password);
    }

    public function test_c02_expired_reset_authorization_cannot_change_password(): void
    {
        $user = $this->customerUser('reset-expired-auth');
        $oldHash = $user->password;

        $this->withSession([
            'ecommerce_password_reset_authorization' => [
                'user_id' => $user->id,
                'expires_at' => now()->subSecond()->timestamp,
            ],
        ])->post(route('changePass'), [
            'id' => $user->id,
            'password' => 'expired-password',
            'password_confirmation' => 'expired-password',
        ])->assertSessionHasErrors('code');

        $this->assertSame($oldHash, $user->fresh()->password);
    }

    public function test_c03_verification_requires_a_valid_signature_bound_to_the_target(): void
    {
        $userA = $this->customerUser('verify-a', false);
        $userB = $this->customerUser('verify-b', false);

        $this->get(route('verify', ['id' => $userB->id]))->assertForbidden();
        $this->assertFalse((bool) $userB->fresh()->is_active);

        $signedForA = URL::temporarySignedRoute('verify', now()->addMinutes(30), ['id' => $userA->id]);
        $tampered = preg_replace('#/verify/\d+#', '/verify/'.$userB->id, $signedForA);
        $this->get($tampered)->assertForbidden();
        $this->assertFalse((bool) $userB->fresh()->is_active);

        $this->get($signedForA)->assertRedirect(route('customer.login', ['verify' => 1]));
        $this->assertTrue((bool) $userA->fresh()->is_active);
        $this->assertTrue((bool) Customer::where('user_id', $userA->id)->value('is_active'));
    }

    public function test_c03_expired_verification_is_rejected_and_valid_replay_is_harmless(): void
    {
        $user = $this->customerUser('verify-expiry', false);
        $expired = URL::temporarySignedRoute('verify', now()->subMinute(), ['id' => $user->id]);

        $this->get($expired)->assertForbidden();
        $this->assertFalse((bool) $user->fresh()->is_active);

        $valid = URL::temporarySignedRoute('verify', now()->addMinutes(30), ['id' => $user->id]);
        $this->get($valid)->assertRedirect(route('customer.login', ['verify' => 1]));
        $this->get($valid)->assertRedirect(route('customer.login', ['verify' => 1]));
        $this->assertTrue((bool) $user->fresh()->is_active);
    }

    public function test_sec01_self_profile_allows_personal_fields_but_ignores_privileged_fields(): void
    {
        $user = $this->userWithPermissions([]);
        $originalRole = $user->role_id;
        $originalWarehouse = $user->warehouse_id;

        $this->actingAs($user)->put(route('user.profileUpdate', $user->id), [
            'name' => 'Updated Personal Name',
            'email' => 'profile-'.$this->suffix.'@example.test',
            'phone' => '700'.$this->suffix,
            'company_name' => 'Updated Company',
            'role_id' => 1,
            'warehouse_id' => null,
            'is_active' => 0,
            'is_deleted' => 1,
            'password' => bcrypt('injected'),
        ])->assertRedirect();

        $user->refresh();
        $this->assertSame('Updated Personal Name', $user->name);
        $this->assertSame($originalRole, $user->role_id);
        $this->assertSame($originalWarehouse, $user->warehouse_id);
        $this->assertTrue((bool) $user->is_active);
        $this->assertFalse((bool) $user->is_deleted);
        $this->assertTrue(Hash::check('password', $user->password));
    }

    public function test_sec01_profile_and_password_routes_cannot_target_another_user(): void
    {
        $attacker = $this->userWithPermissions([]);
        $victim = $this->userWithPermissions([]);
        $victimHash = $victim->password;

        $this->actingAs($attacker)
            ->get(route('user.profile', $victim->id))
            ->assertForbidden();

        $this->actingAs($attacker)
            ->put(route('user.profileUpdate', $victim->id), ['name' => 'Compromised'])
            ->assertForbidden();

        $this->actingAs($attacker)
            ->put(route('user.password', $victim->id), [
                'current_pass' => 'password',
                'new_pass' => 'compromised-password',
                'confirm_pass' => 'compromised-password',
            ])->assertForbidden();

        $this->assertNotSame('Compromised', $victim->fresh()->name);
        $this->assertSame($victimHash, $victim->fresh()->password);
    }

    public function test_sec02_user_write_permissions_are_independently_enforced(): void
    {
        $none = $this->userWithPermissions([]);
        $indexOnly = $this->userWithPermissions(['users-index']);
        $addOnly = $this->userWithPermissions(['users-add']);
        $editOnly = $this->userWithPermissions(['users-edit']);
        $target = $this->userWithPermissions([]);

        $this->actingAs($none)->post(route('user.store'), [])->assertForbidden();
        $this->actingAs($none)->put(route('user.update', $target->id), ['name' => 'Nope'])->assertForbidden();
        $this->actingAs($none)->delete(route('user.destroy', $target->id))->assertForbidden();

        $this->actingAs($indexOnly)->post(route('user.store'), [])->assertForbidden();
        $this->actingAs($indexOnly)->put(route('user.update', $target->id), ['name' => 'Nope'])->assertForbidden();
        $this->actingAs($indexOnly)->delete(route('user.destroy', $target->id))->assertForbidden();

        $this->actingAs($addOnly)->put(route('user.update', $target->id), ['name' => 'Nope'])->assertForbidden();
        $this->actingAs($addOnly)->delete(route('user.destroy', $target->id))->assertForbidden();

        $this->actingAs($editOnly)->post(route('user.store'), [])->assertForbidden();
        $this->actingAs($editOnly)->delete(route('user.destroy', $target->id))->assertForbidden();
    }

    public function test_sec02_authorized_user_permissions_continue_to_work(): void
    {
        $manager = $this->userWithPermissions(['users-add', 'users-edit', 'users-delete']);
        $role = $this->roleWithPermissions([]);
        $warehouseId = (int) DB::table('warehouses')->where('is_active', true)->value('id');
        $email = 'managed-'.$this->suffix.'@example.test';

        $this->actingAs($manager)->post(route('user.store'), [
            'name' => 'Managed '.$this->suffix,
            'email' => $email,
            'password' => 'password',
            'phone_number' => '880'.$this->suffix,
            'role_id' => $role->id,
            'warehouse_id' => $warehouseId,
            'is_active' => 1,
        ])->assertRedirect('user');

        $created = User::where('email', $email)->firstOrFail();
        $this->actingAs($manager)->put(route('user.update', $created->id), [
            'name' => 'Managed Updated '.$this->suffix,
            'email' => $email,
            'phone' => $created->phone,
            'role_id' => $role->id,
            'warehouse_id' => $warehouseId,
            'is_active' => 1,
        ])->assertRedirect('user');
        $this->assertStringStartsWith('Managed Updated', $created->fresh()->name);

        $this->actingAs($manager)->delete(route('user.destroy', $created->id))->assertRedirect('user');
        $this->assertTrue((bool) $created->fresh()->is_deleted);
    }

    public function test_sec02_each_individual_permission_allows_only_its_intended_operation(): void
    {
        $indexOnly = $this->userWithPermissions(['users-index']);
        $addOnly = $this->userWithPermissions(['users-add']);
        $editOnly = $this->userWithPermissions(['users-edit']);
        $deleteOnly = $this->userWithPermissions(['users-delete']);
        $role = $this->roleWithPermissions([]);
        $warehouseId = (int) DB::table('warehouses')->where('is_active', true)->value('id');

        foreach (DB::table('users')->pluck('role_id')->filter()->unique() as $existingRoleId) {
            if (!Roles::find($existingRoleId)) {
                $this->roleFixtureWithId((int) $existingRoleId);
            }
        }

        $this->actingAs($indexOnly)->get(route('user.index'))->assertOk();

        $email = 'add-only-'.$this->suffix.'@example.test';
        $this->actingAs($addOnly)->post(route('user.store'), [
            'name' => 'Add Only '.$this->suffix,
            'email' => $email,
            'password' => 'password',
            'phone_number' => '660'.$this->suffix,
            'role_id' => $role->id,
            'warehouse_id' => $warehouseId,
            'is_active' => 1,
        ])->assertRedirect('user');
        $created = User::where('email', $email)->firstOrFail();

        $this->actingAs($editOnly)->put(route('user.update', $created->id), [
            'name' => 'Edit Only '.$this->suffix,
            'email' => $email,
            'phone' => $created->phone,
            'role_id' => $role->id,
            'warehouse_id' => $warehouseId,
            'is_active' => 1,
        ])->assertRedirect('user');
        $this->assertStringStartsWith('Edit Only', $created->fresh()->name);

        $this->actingAs($editOnly)->postJson(route('user.toggleStatus'), [
            'id' => $created->id,
            'is_active' => false,
        ])->assertOk();
        $this->assertFalse((bool) $created->fresh()->is_active);

        $this->actingAs($deleteOnly)
            ->post('/user/deletebyselection', ['userIdArray' => [$created->id]])
            ->assertOk();
        $this->assertTrue((bool) $created->fresh()->is_deleted);
    }

    public function test_sec02_bulk_delete_and_status_update_require_permissions(): void
    {
        $unauthorized = $this->userWithPermissions([]);
        $target = $this->userWithPermissions([]);

        $this->actingAs($unauthorized)
            ->post('/user/deletebyselection', ['userIdArray' => [$target->id]])
            ->assertForbidden();
        $this->actingAs($unauthorized)
            ->postJson(route('user.toggleStatus'), ['id' => $target->id, 'is_active' => false])
            ->assertForbidden();

        $this->assertTrue((bool) $target->fresh()->is_active);
        $this->assertFalse((bool) $target->fresh()->is_deleted);
    }

    public function test_sec02_unauthenticated_user_mutations_are_rejected(): void
    {
        $target = $this->userWithPermissions([]);
        auth()->logout();

        $this->post(route('user.store'), [])->assertRedirect(route('login'));
        $this->put(route('user.update', $target->id), [])->assertRedirect(route('login'));
        $this->delete(route('user.destroy', $target->id))->assertRedirect(route('login'));
    }

    public function test_sec03_only_administrative_roles_can_mutate_roles_or_permissions(): void
    {
        $staff = $this->userWithPermissions(['users-index', 'general_setting']);
        $target = $this->roleWithPermissions([]);

        $this->actingAs($staff)->post(route('role.store'), [
            'name' => 'Escalated '.$this->suffix,
            'description' => 'unauthorized',
            'is_active' => 1,
            'guard_name' => 'web',
        ])->assertForbidden();

        $this->actingAs($staff)->put(route('role.update', $target->id), [
            'role_id' => $target->id,
            'name' => 'Escalated '.$this->suffix,
        ])->assertForbidden();

        $this->actingAs($staff)->post(route('role.setPermission'), [
            'role_id' => $target->id,
            'users-add' => 1,
        ])->assertForbidden();

        $this->actingAs($staff)->delete(route('role.destroy', $target->id))->assertForbidden();
        $this->assertTrue((bool) $target->fresh()->is_active);
    }

    public function test_sec03_administrator_can_create_and_update_legitimate_role(): void
    {
        $admin = $this->userForRole(1);
        $name = 'Managed Role '.$this->suffix;

        $this->actingAs($admin)->post(route('role.store'), [
            'name' => $name,
            'description' => 'Created by administrator',
            'is_active' => 1,
            'guard_name' => 'web',
        ])->assertRedirect('role');

        $role = Roles::where('name', $name)->firstOrFail();
        $this->actingAs($admin)->put(route('role.update', $role->id), [
            'role_id' => $role->id,
            'name' => $name.' Updated',
            'description' => 'Updated by administrator',
        ])->assertRedirect('role');

        $this->assertSame($name.' Updated', $role->fresh()->name);
    }

    public function test_sec03_administrator_can_assign_permissions_and_delete_unassigned_custom_role(): void
    {
        $admin = $this->userForRole(1);
        $role = $this->roleWithPermissions([]);
        Permission::firstOrCreate(['name' => 'users-index', 'guard_name' => 'web']);

        $this->actingAs($admin)->post(route('role.setPermission'), [
            'role_id' => $role->id,
            'permissions' => ['users-index'],
        ])->assertRedirect('role');
        $this->assertTrue(Role::findOrFail($role->id)->permissions->contains('name', 'users-index'));

        $this->actingAs($admin)->delete(route('role.destroy', $role->id))->assertRedirect('role');
        $this->assertFalse((bool) $role->fresh()->is_active);
    }

    public function test_sec03_unauthenticated_role_mutations_are_rejected(): void
    {
        $role = $this->roleWithPermissions([]);

        $this->post(route('role.store'), [])->assertRedirect(route('login'));
        $this->put(route('role.update', $role->id), [])->assertRedirect(route('login'));
        $this->delete(route('role.destroy', $role->id))->assertRedirect(route('login'));
    }

    public function test_sec03_protected_or_assigned_roles_cannot_be_deleted_and_route_id_wins(): void
    {
        $admin = $this->userForRole(1);
        $assigned = $this->roleWithPermissions([]);
        $this->userForRole($assigned->id);
        $other = $this->roleWithPermissions([]);

        $this->actingAs($admin)->delete(route('role.destroy', 1))->assertStatus(422);
        $this->actingAs($admin)->delete(route('role.destroy', $assigned->id))->assertStatus(422);

        $originalOtherName = $other->name;
        $this->actingAs($admin)->put(route('role.update', $assigned->id), [
            'role_id' => $other->id,
            'name' => 'Route Bound '.$this->suffix,
        ])->assertSessionHasErrors('role_id');
        $this->assertSame($originalOtherName, $other->fresh()->name);
    }

    private function customerUser(string $label, bool $active = true): User
    {
        $user = $this->userForRole(5, [
            'name' => $label.' '.$this->suffix,
            'email' => $label.'-'.$this->suffix.'@example.test',
            'phone' => '9'.substr(hash('sha256', $label.$this->suffix), 0, 11),
            'is_active' => $active,
        ]);

        Customer::create([
            'customer_group_id' => DB::table('customer_groups')->value('id') ?? 1,
            'name' => $user->name,
            'email' => $user->email,
            'phone_number' => $user->phone,
            'address' => 'Test address',
            'city' => 'Test city',
            'user_id' => $user->id,
            'is_active' => $active,
        ]);

        return $user;
    }

    private function userWithPermissions(array $permissions): User
    {
        return $this->userForRole($this->roleWithPermissions($permissions)->id);
    }

    private function userForRole(int $roleId, array $attributes = []): User
    {
        $role = Roles::find($roleId);
        if (!$role) {
            $role = $this->roleFixtureWithId($roleId);
        }

        $warehouseId = (int) DB::table('warehouses')->where('is_active', true)->value('id');
        return User::create(array_merge([
            'name' => 'Audit User '.$this->suffix.' '.random_int(1000, 9999),
            'email' => 'audit-'.$this->suffix.'-'.random_int(1000, 999999).'@example.test',
            'phone' => '8'.random_int(1000000000, 1999999999),
            'password' => bcrypt('password'),
            'role_id' => $roleId,
            'warehouse_id' => in_array($roleId, [1, 2, 5], true) ? null : $warehouseId,
            'is_active' => true,
            'is_deleted' => false,
        ], $attributes));
    }

    private function roleWithPermissions(array $permissions): Roles
    {
        $role = Roles::create([
            'name' => 'Audit Role '.$this->suffix.' '.random_int(1000, 999999),
            'description' => 'Audit fixture',
            'guard_name' => 'web',
            'is_active' => true,
        ]);

        foreach ($permissions as $permissionName) {
            $permission = Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
            DB::table('role_has_permissions')->updateOrInsert([
                'permission_id' => $permission->id,
                'role_id' => $role->id,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(\App\Services\PermissionService::class)->clearRolePermissionsCache($role->id);

        return $role;
    }

    private function roleFixtureWithId(int $roleId): Roles
    {
        $role = new Roles();
        $role->id = $roleId;
        $role->name = $roleId === 1 ? 'Admin' : ($roleId === 5 ? 'Customer' : 'Role '.$roleId.' '.$this->suffix);
        $role->description = 'Audit fixture';
        $role->guard_name = 'web';
        $role->is_active = true;
        $role->save();

        return $role;
    }

    private function resetChallenge(User $user, string $code, ?Carbon $expiresAt = null): array
    {
        return [
            'ecommerce_password_reset_challenge' => [
                'user_id' => $user->id,
                'code_hash' => hash('sha256', $code),
                'expires_at' => ($expiresAt ?? now()->addMinutes(15))->timestamp,
            ],
        ];
    }
}
