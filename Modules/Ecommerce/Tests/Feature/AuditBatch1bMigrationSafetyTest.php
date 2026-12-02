<?php

namespace Modules\Ecommerce\Tests\Feature;

use App\Models\Customer;
use App\Models\Roles;
use App\Models\User;
use App\Services\LegacyEcommerceMobileCredentialRemediator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class AuditBatch1bMigrationSafetyTest extends TestCase
{
    use DatabaseTransactions;

    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->suffix = bin2hex(random_bytes(5));
        $this->ensureRole(5, 'Customer');
    }

    public function test_cases_a_through_h_are_classified_without_false_positive_mutation(): void
    {
        $caseA = $this->legacyUser('case-a');
        $caseB = $this->legacyUser('case-b', active: true);
        $caseC = $this->legacyUser('case-c', password: 'different-password');
        $caseD = $this->legacyUser('case-d', email: 'real-'.$this->suffix.'@example.test');
        $caseE = $this->legacyUser('case-e', createCustomer: false);

        $this->ensureRole(4, 'Staff '.$this->suffix);
        $caseF = $this->legacyUser('case-f', roleId: 4);
        $caseG = $this->legacyUser('case-g', deleted: true);
        $caseH = $this->legacyUser('case-h');
        $this->linkedCustomer($caseH, 'duplicate-link');

        $byUser = app(LegacyEcommerceMobileCredentialRemediator::class)
            ->inspect()
            ->keyBy('user_id');

        $this->assertSame('eligible_inactive', $byUser[$caseA->id]['classification']);
        $this->assertSame('blocked_active', $byUser[$caseB->id]['classification']);
        $this->assertArrayNotHasKey($caseC->id, $byUser->all());
        $this->assertArrayNotHasKey($caseD->id, $byUser->all());
        $this->assertSame('blocked_ambiguous', $byUser[$caseE->id]['classification']);
        $this->assertArrayNotHasKey($caseF->id, $byUser->all());
        $this->assertSame('eligible_deleted', $byUser[$caseG->id]['classification']);
        $this->assertSame('blocked_ambiguous', $byUser[$caseH->id]['classification']);
        $this->assertSame(2, $byUser[$caseH->id]['linked_customers']);
    }

    public function test_active_or_ambiguous_records_abort_before_any_write(): void
    {
        $eligible = $this->legacyUser('eligible');
        $active = $this->legacyUser('active', active: true);
        $eligibleHash = $eligible->password;
        $activeHash = $active->password;

        try {
            app(LegacyEcommerceMobileCredentialRemediator::class)->remediate();
            $this->fail('Expected remediation to stop for an active legacy account.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('stopped before making changes', $exception->getMessage());
        }

        $this->assertSame($eligibleHash, $eligible->fresh()->password);
        $this->assertSame($activeHash, $active->fresh()->password);
        $this->assertTrue(Hash::check('demo', $eligible->fresh()->password));
        $this->assertTrue(Hash::check('demo', $active->fresh()->password));
    }

    public function test_inactive_and_deleted_high_confidence_records_rotate_passwords_only(): void
    {
        $inactive = $this->legacyUser('inactive');
        $deleted = $this->legacyUser('deleted', active: true, deleted: true);
        $inactiveCustomer = Customer::where('user_id', $inactive->id)->firstOrFail();
        $deletedCustomer = Customer::where('user_id', $deleted->id)->firstOrFail();

        $result = app(LegacyEcommerceMobileCredentialRemediator::class)->remediate();

        $this->assertSame(2, $result['rotated']);
        $inactive->refresh();
        $deleted->refresh();
        $this->assertFalse(Hash::check('demo', $inactive->password));
        $this->assertFalse(Hash::check('demo', $deleted->password));
        $this->assertNotSame($inactive->password, $deleted->password);
        $this->assertSame('demo', $inactive->email);
        $this->assertSame('demo', $deleted->email);
        $this->assertFalse((bool) $inactive->is_active);
        $this->assertTrue((bool) $deleted->is_active);
        $this->assertTrue((bool) $deleted->is_deleted);
        $this->assertSame($inactiveCustomer->id, Customer::where('user_id', $inactive->id)->value('id'));
        $this->assertSame($deletedCustomer->id, Customer::where('user_id', $deleted->id)->value('id'));
    }

    public function test_rotation_is_atomic_when_processing_fails_mid_batch(): void
    {
        $first = $this->legacyUser('atomic-first');
        $second = $this->legacyUser('atomic-second');
        $firstHash = $first->password;
        $secondHash = $second->password;

        try {
            app(LegacyEcommerceMobileCredentialRemediator::class)->remediate(
                function (array $record, int $alreadyRotated) {
                    if ($alreadyRotated === 1) {
                        throw new RuntimeException('Simulated second-record failure.');
                    }
                }
            );
            $this->fail('Expected the simulated rotation failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated second-record failure.', $exception->getMessage());
        }

        $this->assertSame($firstHash, $first->fresh()->password);
        $this->assertSame($secondHash, $second->fresh()->password);
    }

    public function test_migration_is_idempotent_and_down_does_not_restore_known_secrets(): void
    {
        $user = $this->legacyUser('idempotent');
        $migration = require base_path('database/migrations/2026_10_05_120000_remediate_legacy_ecommerce_mobile_credentials.php');

        $migration->up();
        $firstRotatedHash = $user->fresh()->password;
        $this->assertFalse(Hash::check('demo', $firstRotatedHash));

        $migration->down();
        $this->assertSame($firstRotatedHash, $user->fresh()->password);

        $migration->up();
        $this->assertSame($firstRotatedHash, $user->fresh()->password);
    }

    public function test_fresh_or_unrelated_databases_have_zero_mutations_and_malformed_hashes_are_ignored(): void
    {
        $ordinary = $this->legacyUser(
            'ordinary',
            email: 'ordinary-'.$this->suffix.'@example.test',
            password: 'ordinary-password'
        );
        $malformed = $this->legacyUser('malformed', password: 'temporary-password');
        DB::table('users')->where('id', $malformed->id)->update(['password' => 'not-a-password-hash']);
        $ordinaryHash = $ordinary->password;

        $result = app(LegacyEcommerceMobileCredentialRemediator::class)->remediate();

        $this->assertSame(0, $result['rotated']);
        $this->assertSame($ordinaryHash, $ordinary->fresh()->password);
        $this->assertSame('not-a-password-hash', $malformed->fresh()->password);
    }

    public function test_read_only_audit_command_reports_ids_without_password_material(): void
    {
        $user = $this->legacyUser('audit-command');

        $this->artisan('ecommerce:audit-legacy-mobile-credentials', ['--json' => true])
            ->expectsOutputToContain('"user_id": '.$user->id)
            ->doesntExpectOutputToContain($user->password)
            ->assertSuccessful();

        $this->assertTrue(Hash::check('demo', $user->fresh()->password));
    }

    private function legacyUser(
        string $label,
        bool $active = false,
        bool $deleted = false,
        string $email = 'demo',
        string $password = 'demo',
        int $roleId = 5,
        bool $createCustomer = true,
    ): User {
        $user = User::create([
            'name' => $label.' '.$this->suffix,
            'email' => $email,
            'phone' => '19'.hexdec(substr(hash('sha256', $label.$this->suffix), 0, 8)),
            'password' => Hash::make($password),
            'role_id' => $roleId,
            'is_active' => $active,
            'is_deleted' => $deleted,
        ]);

        if ($createCustomer) {
            $this->linkedCustomer($user, $label, $active);
        }

        return $user;
    }

    private function linkedCustomer(User $user, string $label, ?bool $active = null): Customer
    {
        return Customer::create([
            'customer_group_id' => 1,
            'name' => $user->name,
            'email' => 'demo',
            'phone_number' => $user->phone,
            'address' => '',
            'city' => '',
            'user_id' => $user->id,
            'is_active' => $active ?? (bool) $user->is_active,
        ]);
    }

    private function ensureRole(int $id, string $name): void
    {
        if (!Roles::find($id)) {
            $role = new Roles();
            $role->id = $id;
            $role->name = $name;
            $role->description = 'Migration safety fixture';
            $role->guard_name = 'web';
            $role->is_active = true;
            $role->save();
        }
    }
}
