<?php

namespace Modules\Ecommerce\Tests\Feature;

use App\Http\Middleware\EnforceWarehouseAccess;
use App\Models\Customer;
use App\Models\Roles;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Modules\Ecommerce\Http\Middleware\Ecommerce;
use Modules\Ecommerce\Mail\Verify;
use Tests\TestCase;

class AuditBatch1bAuthenticationTest extends TestCase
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
        $this->ensureCustomerRole();
        auth()->logout();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_pending_customer_can_request_and_use_a_fresh_signed_verification_link(): void
    {
        $user = $this->customerUser('legacy-pending', false);

        $this->from(route('customer.login'))
            ->post(route('customer.verification.resend'), ['email' => strtoupper($user->email)])
            ->assertRedirect(route('customer.login'))
            ->assertSessionHas('verification_status');

        $url = $this->verificationUrlFor($user);
        $this->assertTrue(URL::hasValidSignature(request()->create($url)));

        $this->get($url)->assertRedirect(route('customer.login', ['verify' => 1]));
        $this->assertTrue((bool) $user->fresh()->is_active);
        $this->assertTrue((bool) Customer::where('user_id', $user->id)->value('is_active'));
    }

    public function test_resend_is_generic_and_does_not_mail_unknown_or_verified_accounts(): void
    {
        $verified = $this->customerUser('already-verified', true);
        $message = 'If an unverified customer account matches that email, a new verification link has been sent.';

        $this->post(route('customer.verification.resend'), ['email' => $verified->email])
            ->assertSessionHas('verification_status', $message);
        $this->post(route('customer.verification.resend'), ['email' => 'missing-'.$this->suffix.'@example.test'])
            ->assertSessionHas('verification_status', $message);

        Mail::assertNothingSent();
        $this->assertTrue((bool) $verified->fresh()->is_active);
    }

    public function test_verification_link_rejects_tampering_expiry_and_cross_account_changes(): void
    {
        $owner = $this->customerUser('link-owner', false);
        $other = $this->customerUser('link-other', false);
        $valid = URL::temporarySignedRoute('verify', now()->addMinutes(30), ['id' => $owner->id]);
        $changedId = preg_replace('#/verify/\d+#', '/verify/'.$other->id, $valid);

        $this->get($changedId)->assertForbidden();
        $this->get($valid.'&unexpected=1')->assertForbidden();

        $expired = URL::temporarySignedRoute('verify', now()->subSecond(), ['id' => $owner->id]);
        $this->get($expired)->assertForbidden();

        $this->assertFalse((bool) $owner->fresh()->is_active);
        $this->assertFalse((bool) $other->fresh()->is_active);
    }

    public function test_resend_is_throttled(): void
    {
        $payload = ['email' => 'absent-'.$this->suffix.'@example.test'];

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post(route('customer.verification.resend'), $payload)->assertRedirect();
        }

        $this->post(route('customer.verification.resend'), $payload)->assertTooManyRequests();
    }

    public function test_normal_email_signup_verification_and_login_remain_functional(): void
    {
        $email = 'email-signup-'.$this->suffix.'@example.test';

        $this->post(route('customerRegistration'), [
            'name' => 'Email Signup '.$this->suffix,
            'email' => $email,
            'password' => 'email-secret',
            'password_confirmation' => 'email-secret',
        ])->assertRedirect(route('customer.login', ['verify' => 0]));

        $user = User::where('email', $email)->firstOrFail();
        $this->assertFalse((bool) $user->is_active);
        $this->assertDatabaseHas('customers', ['user_id' => $user->id, 'email' => $email, 'is_active' => 0]);

        $this->get($this->verificationUrlFor($user))
            ->assertRedirect(route('customer.login', ['verify' => 1]));

        $this->post(route('customerLogin'), [
            'email' => $email,
            'password' => 'email-secret',
        ])->assertRedirect(route('customer.profile'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_mobile_signup_creates_linked_inactive_accounts_without_a_shared_secret(): void
    {
        $phoneBase = '1555'.str_pad((string) hexdec(substr($this->suffix, 0, 5)), 7, '0', STR_PAD_LEFT);
        $this->mobileSignUp('First', $phoneBase.'1', 'first-'.$this->suffix.'@example.test', 'first-secret');
        $this->mobileSignUp('Second', $phoneBase.'2', 'second-'.$this->suffix.'@example.test', 'second-secret');

        $first = User::where('email', 'first-'.$this->suffix.'@example.test')->firstOrFail();
        $second = User::where('email', 'second-'.$this->suffix.'@example.test')->firstOrFail();

        $this->assertFalse((bool) $first->is_active);
        $this->assertFalse((bool) $second->is_active);
        $this->assertFalse(Hash::check('demo', $first->password));
        $this->assertFalse(Hash::check('demo', $second->password));
        $this->assertTrue(Hash::check('first-secret', $first->password));
        $this->assertFalse(Hash::check('first-secret', $second->password));
        $this->assertDatabaseHas('customers', [
            'user_id' => $first->id,
            'email' => $first->email,
            'phone_number' => $first->phone,
            'is_active' => 0,
        ]);
    }

    public function test_mobile_signup_rejects_duplicate_email_and_phone(): void
    {
        $email = 'duplicate-'.$this->suffix.'@example.test';
        $phone = '15551'.hexdec(substr($this->suffix, 0, 7));
        $this->mobileSignUp('Original', $phone, $email, 'original-secret');

        $this->post(route('login.mobileSignUp'), [
            'guest_name' => 'Duplicate email',
            'guest_phone' => $phone.'9',
            'guest_email' => $email,
            'guest_password' => 'different-secret',
            'guest_password_confirmation' => 'different-secret',
        ])->assertSessionHasErrors('guest_email');

        $this->post(route('login.mobileSignUp'), [
            'guest_name' => 'Duplicate phone',
            'guest_phone' => $phone,
            'guest_email' => 'other-'.$this->suffix.'@example.test',
            'guest_password' => 'different-secret',
            'guest_password_confirmation' => 'different-secret',
        ])->assertSessionHasErrors('guest_phone');

        $this->assertSame(1, User::where('email', $email)->count());
        $this->assertSame(1, User::where('phone', $phone)->count());
    }

    public function test_inactive_legacy_mobile_demo_password_is_rotated_without_rewriting_identity(): void
    {
        $user = $this->legacyDemoCustomer('legacy-one');
        $inspection = app(\App\Services\LegacyEcommerceMobileCredentialRemediator::class)
            ->inspect()
            ->firstWhere('user_id', $user->id);
        $this->assertSame('eligible_inactive', $inspection['classification'], json_encode($inspection));

        $migration = require base_path('database/migrations/2026_10_05_120000_remediate_legacy_ecommerce_mobile_credentials.php');
        $migration->up();

        $user->refresh();
        $this->assertSame('demo', $user->email);
        $this->assertFalse(Hash::check('demo', $user->password));
        $this->assertFalse((bool) $user->is_active);
        $this->assertDatabaseHas('customers', ['user_id' => $user->id, 'email' => 'demo', 'is_active' => 0]);
    }

    public function test_mobile_account_cannot_login_until_signed_verification_then_can_login(): void
    {
        $email = 'mobile-flow-'.$this->suffix.'@example.test';
        $phone = '16661'.hexdec(substr($this->suffix, 0, 7));
        $this->mobileSignUp('Mobile Flow', $phone, $email, 'mobile-secret');
        $user = User::where('email', $email)->firstOrFail();

        $this->post(route('customer.mobileLogin'), [
            'phone' => $phone,
            'password' => 'mobile-secret',
        ]);
        $this->assertGuest();

        $this->get($this->verificationUrlFor($user))
            ->assertRedirect(route('customer.login', ['verify' => 1]));

        $this->post(route('customer.mobileLogin'), [
            'phone' => $phone,
            'password' => 'mobile-secret',
        ])->assertRedirect(route('customer.profile'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_ordinary_existing_customer_authenticates_unchanged_after_remediation(): void
    {
        $user = $this->customerUser('ordinary-existing', true);
        $originalEmail = $user->email;
        $originalHash = $user->password;

        app(\App\Services\LegacyEcommerceMobileCredentialRemediator::class)->remediate();

        $this->assertSame($originalEmail, $user->fresh()->email);
        $this->assertSame($originalHash, $user->fresh()->password);
        $this->post(route('customer.mobileLogin'), [
            'phone' => $user->phone,
            'password' => 'password',
        ])->assertRedirect(route('customer.profile'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_mobile_existence_response_is_identical_for_existing_and_unknown_numbers(): void
    {
        $user = $this->customerUser('enumeration-target', true);
        $expected = ['status' => true, 'message' => 'Mobile number request accepted.'];

        $this->postJson(route('login.mobileExistStatus'), ['phone' => $user->phone])
            ->assertOk()
            ->assertExactJson($expected);
        $this->postJson(route('login.mobileExistStatus'), ['phone' => '19999999999'])
            ->assertOk()
            ->assertExactJson($expected);
        $this->postJson(route('login.mobileExistStatus'), ['phone' => '+1 (999) 999-9999'])
            ->assertOk()
            ->assertExactJson($expected);
    }

    public function test_mobile_existence_endpoint_is_throttled(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson(route('login.mobileExistStatus'), ['phone' => '18888888888'])->assertOk();
        }

        $this->postJson(route('login.mobileExistStatus'), ['phone' => '18888888888'])
            ->assertTooManyRequests();
    }

    private function mobileSignUp(string $name, string $phone, string $email, string $password): void
    {
        $this->post(route('login.mobileSignUp'), [
            'guest_name' => $name,
            'guest_phone' => $phone,
            'guest_email' => $email,
            'guest_password' => $password,
            'guest_password_confirmation' => $password,
        ])->assertRedirect()->assertSessionHas('success');
    }

    private function verificationUrlFor(User $user): string
    {
        $url = null;
        Mail::assertSent(Verify::class, function (Verify $mail) use ($user, &$url) {
            if ((int) ($mail->data['user_id'] ?? 0) !== $user->id) {
                return false;
            }

            $url = $mail->data['verification_url'] ?? null;
            return is_string($url);
        });

        $this->assertIsString($url);
        return $url;
    }

    private function customerUser(string $label, bool $active): User
    {
        $user = User::create([
            'name' => $label.' '.$this->suffix,
            'email' => $label.'-'.$this->suffix.'@example.test',
            'phone' => '17'.hexdec(substr(hash('sha256', $label.$this->suffix), 0, 8)),
            'password' => Hash::make('password'),
            'role_id' => 5,
            'is_active' => $active,
            'is_deleted' => false,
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

    private function legacyDemoCustomer(string $label, bool $active = false): User
    {
        $user = User::create([
            'name' => $label.' '.$this->suffix,
            'email' => 'demo',
            'phone' => '18'.hexdec(substr(hash('sha256', $label.$this->suffix), 0, 8)),
            'password' => Hash::make('demo'),
            'role_id' => 5,
            'is_active' => $active,
            'is_deleted' => false,
        ]);

        Customer::create([
            'customer_group_id' => 1,
            'name' => $user->name,
            'email' => 'demo',
            'phone_number' => $user->phone,
            'address' => '',
            'city' => '',
            'user_id' => $user->id,
            'is_active' => $active,
        ]);

        return $user;
    }

    private function ensureCustomerRole(): void
    {
        if (!Roles::find(5)) {
            $role = new Roles();
            $role->id = 5;
            $role->name = 'Customer';
            $role->description = 'Audit fixture';
            $role->guard_name = 'web';
            $role->is_active = true;
            $role->save();
        }
    }
}
