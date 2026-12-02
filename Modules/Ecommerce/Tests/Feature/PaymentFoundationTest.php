<?php

namespace Modules\Ecommerce\Tests\Feature;

use App\Models\Currency;
use App\Exceptions\SaleValidationException;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Sale;
use App\Services\AccountingResult;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Modules\Ecommerce\Services\Payments\PaymentProviderCredentials;
use Modules\Ecommerce\Services\Payments\OPayPaymentAdapter;
use Modules\Ecommerce\Services\Payments\PayPalPaymentAdapter;
use Modules\Ecommerce\Services\Payments\PaymobOmanPaymentAdapter;
use Modules\Ecommerce\Services\Payments\MpesaPaymentAdapter;
use Modules\Ecommerce\Services\Payments\ProviderCreationException;
use Modules\Ecommerce\Services\Payments\RazorpayPaymentAdapter;
use Modules\Ecommerce\Services\Payments\StripePaymentAdapter;
use Modules\Ecommerce\Services\StorefrontPaymentService;
use Tests\TestCase;

class PaymentFoundationTest extends TestCase
{
    use DatabaseTransactions;

    private StorefrontPaymentService $payments;
    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();
        session()->forget(['cart', 'total_qty', 'subTotal', 'ecommerce_payment_attempt', 'ecommerce_payment_sale_id']);
        $this->payments = app(StorefrontPaymentService::class);
        $this->currency = Currency::updateOrCreate(['code' => 'USD'], [
            'name' => 'US Dollar', 'symbol' => '$', 'exchange_rate' => 1, 'is_active' => 1,
        ]);
    }

    public function test_attempt_uses_persisted_sale_amount_currency_and_is_idempotent(): void
    {
        $sale = $this->sale(123.45);
        session(['grand_total' => 1, 'currency' => 'ZZZ']);

        $first = $this->payments->start($sale->id, 'Stripe');
        $second = $this->payments->start($sale->id, 'stripe');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('123.4500', $first->expected_amount);
        $this->assertSame(strtoupper($this->currency->code), $first->currency_code);
        $this->assertSame(1, DB::table('ecommerce_payment_attempts')->where('sale_id', $sale->id)->count());
        $this->assertSame(0, Payment::where('sale_id', $sale->id)->count());
    }

    public function test_unrepresentable_currency_amount_is_rejected_before_provider_start(): void
    {
        $sale = $this->sale(123.4567);

        $this->expectValidationError(fn () => $this->payments->start($sale->id, 'Stripe'), 'amount');
        $this->assertSame(0, DB::table('ecommerce_payment_attempts')->where('sale_id', $sale->id)->count());
    }

    public function test_reading_an_attempt_has_no_financial_side_effect(): void
    {
        $sale = $this->sale();
        $attempt = $this->payments->start($sale->id, 'PayPal');

        $read = $this->payments->read($attempt->public_id);

        $this->assertSame($attempt->id, $read->id);
        $this->assertSame(0, Payment::where('sale_id', $sale->id)->count());
        $this->assertSame(1, (int) $sale->fresh()->payment_status);
    }

    public function test_manual_qr_proof_is_pending_evidence_not_a_zero_value_payment(): void
    {
        $sale = $this->sale(75);
        $sale->update(['payment_mode' => 'qr_code']);

        $attempt = $this->payments->recordManualQrProof($sale->id, 'proof-image.png');

        $this->assertSame('qr_code', $attempt->provider);
        $this->assertSame('pending', $attempt->state);
        $this->assertSame('75.0000', $attempt->expected_amount);
        $this->assertSame('75.0000', $attempt->provider_amount);
        $this->assertSame('proof-image.png', $attempt->verification_data['payment_proof']);
        $this->assertFalse($attempt->verification_data['verified']);
        $this->assertSame(0, Payment::where('sale_id', $sale->id)->count());
        $this->assertSame(0.0, (float) $sale->fresh()->paid_amount);
        $this->assertSame(1, (int) $sale->fresh()->payment_status);
    }

    public function test_unsupported_provider_and_unsupported_currency_are_rejected(): void
    {
        $sale = $this->sale();
        $this->expectValidationError(fn () => $this->payments->start($sale->id, 'Moneipoint'), 'payment_mode');

        $sale->update(['currency_id' => $this->currencyWithCode('USD')->id]);
        $this->expectValidationError(fn () => $this->payments->start($sale->id, 'Mollie'), 'payment_mode');
    }

    public function test_unverified_or_mismatched_completion_cannot_change_financial_state(): void
    {
        $sale = $this->sale(75);
        $attempt = $this->payments->start($sale->id, 'Stripe');

        $this->expectValidationError(
            fn () => $this->payments->completeVerified($attempt->public_id, 'txn-a', 75, $attempt->currency_code, []),
            'payment'
        );
        $this->expectValidationError(
            fn () => $this->payments->completeVerified($attempt->public_id, 'txn-a', 74, $attempt->currency_code, ['verified' => true]),
            'amount'
        );
        $this->expectValidationError(
            fn () => $this->payments->completeVerified($attempt->public_id, 'txn-a', 75, 'ZZZ', ['verified' => true]),
            'currency'
        );

        $this->assertSame(0, Payment::where('sale_id', $sale->id)->count());
        $this->assertSame(1, (int) $sale->fresh()->payment_status);
        $this->assertSame('pending', $attempt->fresh()->state);
    }

    public function test_verified_completion_is_atomic_and_duplicate_delivery_is_idempotent(): void
    {
        $sale = $this->sale(75);
        $attempt = $this->payments->start($sale->id, 'Stripe');

        $first = $this->payments->completeVerified(
            $attempt->public_id,
            'stripe-transaction-1',
            75,
            $attempt->currency_code,
            ['verified' => true, 'source' => 'test-adapter']
        );
        $second = $this->payments->completeVerified(
            $attempt->public_id,
            'stripe-transaction-1',
            75,
            $attempt->currency_code,
            ['verified' => true, 'source' => 'test-adapter']
        );

        $this->assertSame($first->payment_id, $second->payment_id);
        $this->assertSame(1, Payment::where('sale_id', $sale->id)->count());
        $this->assertSame(4, (int) $sale->fresh()->payment_status);
        $this->assertSame(75.0, (float) $sale->fresh()->paid_amount);
        $this->assertSame('paid', $second->state);
        $payment = Payment::where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame('posted', $payment->fresh()->accounting_status);
        $this->assertTrue(JournalEntry::query()
            ->where('source_type', Payment::class)
            ->where('source_id', $payment->id)
            ->where('event_type', 'ecommerce_payment_created')
            ->exists());
    }

    public function test_verified_callback_does_not_reapply_checkout_availability_gate(): void
    {
        $sale = $this->sale(75);
        $attempt = $this->payments->start($sale->id, 'Stripe');

        $zatca = \Mockery::mock(\App\Services\ZatcaIntegrationService::class);
        $zatca->shouldNotReceive('assertStorefrontCheckoutAvailable');
        $this->app->instance(\App\Services\ZatcaIntegrationService::class, $zatca);

        $completed = $this->payments->completeVerified(
            $attempt->public_id,
            'verified-after-storefront-config-change',
            '75.00',
            $attempt->currency_code,
            ['verified' => true, 'source' => 'test-adapter']
        );

        $this->assertSame('paid', $completed->state);
        $this->assertSame(1, Payment::where('sale_id', $sale->id)->count());
    }

    public function test_accounting_failure_rolls_back_payment_sale_state_and_attempt_completion(): void
    {
        $sale = $this->sale(75);
        $attempt = $this->payments->start($sale->id, 'Stripe');
        $journalCount = JournalEntry::query()->count();

        $accounting = \Mockery::mock(AccountingService::class);
        $accounting->shouldReceive('recordPayment')->once()
            ->andReturn(AccountingResult::failed('Controlled A1 payment posting failure.'));
        $this->app->instance(AccountingService::class, $accounting);
        $payments = app(StorefrontPaymentService::class);

        $this->expectValidationError(
            fn () => $payments->completeVerified(
                $attempt->public_id,
                'failed-accounting-txn',
                75,
                $attempt->currency_code,
                ['verified' => true]
            ),
            'accounting'
        );

        $this->assertSame(0, Payment::where('sale_id', $sale->id)->count());
        $this->assertSame(0.0, (float) $sale->fresh()->paid_amount);
        $this->assertSame(1, (int) $sale->fresh()->payment_status);
        $this->assertSame('pending', $attempt->fresh()->state);
        $this->assertNull($attempt->fresh()->payment_id);
        $this->assertSame($journalCount, JournalEntry::query()->count());
    }

    public function test_provider_transaction_cannot_be_replayed_for_another_sale(): void
    {
        $first = $this->payments->start($this->sale(10)->id, 'Stripe');
        $secondSale = $this->sale(10);
        $second = $this->payments->start($secondSale->id, 'Stripe');
        $this->payments->completeVerified($first->public_id, 'replayed-txn', 10, $first->currency_code, ['verified' => true]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->payments->completeVerified($second->public_id, 'replayed-txn', 10, $second->currency_code, ['verified' => true]);
    }

    public function test_failure_is_idempotent_and_paid_attempt_cannot_fail(): void
    {
        $failed = $this->payments->start($this->sale()->id, 'Stripe');
        $this->assertSame('failed', $this->payments->fail($failed->public_id, 'declined')->state);
        $this->assertSame('failed', $this->payments->fail($failed->public_id, 'duplicate notice')->state);

        $paid = $this->payments->start($this->sale()->id, 'Stripe');
        $this->payments->completeVerified($paid->public_id, 'paid-txn', 100, $paid->currency_code, ['verified' => true]);
        $this->expectValidationError(fn () => $this->payments->fail($paid->public_id, 'late failure'), 'payment');
    }

    public function test_cart_clears_only_for_matching_verified_browser_attempt(): void
    {
        $sale = $this->sale();
        $attempt = $this->payments->start($sale->id, 'Stripe');
        session(['cart' => ['line'], 'ecommerce_payment_sale_id' => $sale->id + 1]);
        $this->assertFalse($this->payments->clearCartAfterVerifiedBrowserReturn($attempt->public_id));
        $this->assertNotEmpty(session('cart'));

        $this->payments->completeVerified($attempt->public_id, 'cart-txn', 100, $attempt->currency_code, ['verified' => true]);
        $this->assertFalse($this->payments->clearCartAfterVerifiedBrowserReturn($attempt->public_id));
        session(['ecommerce_payment_sale_id' => $sale->id]);
        $this->assertTrue($this->payments->clearCartAfterVerifiedBrowserReturn($attempt->public_id));
        $this->assertNull(session('cart'));
    }

    public function test_stripe_adapter_uses_attempt_values_and_verifies_server_retrieval(): void
    {
        DB::table('external_services')->where('name', 'Stripe')
            ->update([
                'active' => 1,
                'module_status' => json_encode(['ecommerce' => true]),
                'details' => 'Public Key,Private Key;pk_test_phase,sk_test_phase',
            ]);
        $attempt = $this->payments->start($this->sale(12.34)->id, 'Stripe');
        $intents = new class($attempt) {
            public array $created = [];
            public function __construct(private $attempt) {}
            public function create(array $data, array $options) {
                $this->created = compact('data', 'options');
                return (object) ['id' => 'pi_phase', 'client_secret' => 'secret_phase'];
            }
            public function retrieve() {
                return (object) [
                    'id' => 'pi_phase', 'status' => 'succeeded', 'amount' => 1234,
                    'amount_received' => 1234, 'currency' => strtolower($this->attempt->currency_code),
                    'metadata' => (object) ['ecommerce_payment_attempt' => $this->attempt->public_id],
                ];
            }
        };
        $adapter = new StripePaymentAdapter(app(PaymentProviderCredentials::class), (object) ['paymentIntents' => $intents]);

        $started = $adapter->initiate($attempt);
        $attempt = $this->payments->recordProviderReference($attempt->public_id, $started['provider_reference']);
        $verified = $adapter->verify($attempt, ['payment_intent_id' => 'pi_phase']);

        $this->assertSame(1234, $intents->created['data']['amount']);
        $this->assertSame($attempt->public_id, $intents->created['data']['metadata']['ecommerce_payment_attempt']);
        $this->assertSame($attempt->idempotency_key, $intents->created['options']['idempotency_key']);
        $this->assertSame(12.34, $verified['amount']);
        $this->assertTrue($verified['evidence']['verified']);
    }

    public function test_paypal_adapter_creates_and_captures_server_side_order(): void
    {
        DB::table('external_services')->where('name', 'PayPal')
            ->update([
                'active' => 1,
                'module_status' => json_encode(['ecommerce' => true]),
                'details' => 'Client ID,Client Secret;client_phase,secret_phase',
            ]);
        $attempt = $this->payments->start($this->saleWithCurrency(20, 'USD')->id, 'PayPal');
        Http::fake(function ($request) use ($attempt) {
            if (str_contains($request->url(), '/v1/oauth2/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }
            if (str_ends_with($request->url(), '/capture')) {
                return Http::response([
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'custom_id' => $attempt->public_id,
                        'payments' => ['captures' => [[
                            'id' => 'capture_phase', 'status' => 'COMPLETED',
                            'amount' => ['value' => '20.00', 'currency_code' => $attempt->currency_code],
                        ]]],
                    ]],
                ], 201);
            }
            return Http::response(['id' => 'paypal_order_phase'], 201);
        });
        $adapter = app(PayPalPaymentAdapter::class);

        $started = $adapter->initiate($attempt);
        $attempt = $this->payments->recordProviderReference($attempt->public_id, $started['provider_reference']);
        $verified = $adapter->verify($attempt, ['order_id' => 'paypal_order_phase']);

        $this->assertSame('paypal_order_phase', $started['order_id']);
        $this->assertSame('capture_phase', $verified['transaction_id']);
        $this->assertSame(20.0, $verified['amount']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/capture'));
    }

    public function test_razorpay_adapter_verifies_signature_and_captured_payment(): void
    {
        DB::table('external_services')->where('name', 'Razorpay')
            ->update([
                'active' => 1,
                'module_status' => json_encode(['ecommerce' => true]),
                'details' => 'Key,Secret;rzp_phase,secret_phase',
            ]);
        $attempt = $this->payments->start($this->saleWithCurrency(30, 'INR')->id, 'Razorpay');
        $orderApi = new class {
            public array $created = [];
            public function create(array $data) { $this->created = $data; return ['id' => 'order_phase']; }
        };
        $utility = new class {
            public bool $verified = false;
            public function verifyPaymentSignature(array $data) { $this->verified = true; }
        };
        $paymentApi = new class {
            public function fetch() {
                return ['id' => 'pay_phase', 'status' => 'captured', 'order_id' => 'order_phase', 'amount' => 3000, 'currency' => 'INR'];
            }
        };
        $adapter = new RazorpayPaymentAdapter(
            app(PaymentProviderCredentials::class),
            (object) ['order' => $orderApi, 'utility' => $utility, 'payment' => $paymentApi]
        );

        $started = $adapter->initiate($attempt);
        $attempt = $this->payments->recordProviderReference($attempt->public_id, $started['provider_reference']);
        $verified = $adapter->verify($attempt, [
            'razorpay_order_id' => 'order_phase',
            'razorpay_payment_id' => 'pay_phase',
            'razorpay_signature' => 'signature_phase',
        ]);

        $this->assertTrue($utility->verified);
        $this->assertSame($attempt->public_id, $orderApi->created['receipt']);
        $this->assertEquals(30.0, $verified['amount']);
    }

    public function test_only_implemented_provider_names_are_exposed(): void
    {
        $this->assertEqualsCanonicalizing(
            ['PayPal', 'Stripe', 'Razorpay', 'OPay', 'Paymob Oman', 'Mpesa'],
            $this->payments->exposedProviderNames()
        );
        $this->assertEqualsCanonicalizing(
            ['Stripe', 'OPay'],
            $this->payments->exposedProviderNames('NGN')
        );
        $this->assertEqualsCanonicalizing(
            ['Stripe', 'Paymob Oman'],
            $this->payments->exposedProviderNames('OMR')
        );
    }

    public function test_opay_ecommerce_adapter_requires_signed_callback_and_mocked_status_query(): void
    {
        DB::table('external_services')->where('name', 'OPay')->update([
            'active' => 1,
            'details' => 'Mode,Merchant_ID,Public_Key,Secret_Key,Country;test,merchant_phase,pub_phase,secret_phase,NG',
        ]);
        $attempt = $this->payments->start($this->saleWithCurrency(12.34, 'NGN')->id, 'OPay');

        Http::fake(function ($request) use ($attempt) {
            if (str_ends_with($request->url(), '/cashier/create')) {
                $this->assertSame('Bearer pub_phase', $request->header('Authorization')[0] ?? null);
                $this->assertSame('merchant_phase', $request->header('MerchantId')[0] ?? null);
                $this->assertSame(1234, (int) data_get($request->data(), 'amount.total'));
                $this->assertSame('NGN', data_get($request->data(), 'amount.currency'));
                return Http::response([
                    'code' => '00000',
                    'message' => 'SUCCESSFUL',
                    'data' => [
                        'reference' => 'ECOM-' . str_replace('-', '', $attempt->public_id),
                        'orderNo' => 'opay-order-phase',
                        'cashierUrl' => 'https://checkout.example/opay',
                    ],
                ], 200);
            }

            return Http::response([
                'code' => '00000',
                'message' => 'SUCCESSFUL',
                'data' => [
                    'reference' => 'ECOM-' . str_replace('-', '', $attempt->public_id),
                    'orderNo' => 'opay-order-phase',
                    'status' => 'SUCCESS',
                    'amount' => ['total' => 1234, 'currency' => 'NGN'],
                ],
            ], 200);
        });

        $adapter = app(OPayPaymentAdapter::class);
        $started = $adapter->initiate($attempt);
        $this->assertSame('https://checkout.example/opay', $started['redirect_url']);
        $attempt = $this->payments->recordProviderReference($attempt->public_id, $started['provider_reference']);

        $payload = [
            'amount' => '1234',
            'currency' => 'NGN',
            'reference' => $started['provider_reference'],
            'refunded' => false,
            'status' => 'SUCCESS',
            'timestamp' => '2026-10-16T00:00:00Z',
            'token' => 'opay-token-phase',
            'transactionId' => 'opay-txn-phase',
        ];
        $signaturePayload = sprintf(
            '{Amount:"%s",Currency:"%s",Reference:"%s",Refunded:%s,Status:"%s",Timestamp:"%s",Token:"%s",TransactionID:"%s"}',
            $payload['amount'], $payload['currency'], $payload['reference'], 'f', $payload['status'],
            $payload['timestamp'], $payload['token'], $payload['transactionId']
        );
        $request = Request::create('/callback', 'POST', [
            'payload' => $payload,
            'sha512' => hash_hmac('sha3-512', $signaturePayload, 'secret_phase'),
        ]);

        $verified = $adapter->webhook($request);
        $this->assertSame('paid', $verified['status']);
        $this->assertSame('opay-txn-phase', $verified['transaction_id']);
        $this->assertTrue($verified['evidence']['callback_signature']);
        $this->assertTrue($verified['evidence']['server_status']);
    }

    public function test_paymob_oman_ecommerce_adapter_uses_intention_and_hmac_verified_webhook(): void
    {
        DB::table('external_services')->where('name', 'Paymob Oman')->update([
            'active' => 1,
            'details' => 'Mode,Secret_Key,Public_Key,Integration_IDs,HMAC_Secret;test,sk_phase,pk_phase,12345,hmac_phase',
        ]);
        $sale = $this->saleWithCurrency(7.125, 'OMR');
        $sale->update([
            'billing_name' => 'Test Customer',
            'billing_email' => 'customer@example.test',
            'billing_phone' => '+96890000000',
            'billing_address' => 'Muscat',
            'billing_city' => 'Muscat',
            'billing_state' => 'Muscat',
            'billing_zip' => '100',
            'billing_country' => 'Oman',
        ]);
        $attempt = $this->payments->start($sale->id, 'Paymob Oman');

        Http::fake(function ($request) use ($attempt) {
            $this->assertSame('https://oman.paymob.com/v1/intention/', $request->url());
            $this->assertSame('Token sk_phase', $request->header('Authorization')[0] ?? null);
            $this->assertSame(7125, (int) $request->data()['amount']);
            $this->assertSame('OMR', $request->data()['currency']);
            $this->assertSame([12345], $request->data()['payment_methods']);
            $this->assertSame($attempt->public_id, $request->data()['special_reference']);
            return Http::response([
                'id' => 'pi_phase',
                'intention_order_id' => 778899,
                'client_secret' => 'client_secret_phase',
            ], 201);
        });

        $adapter = app(PaymobOmanPaymentAdapter::class);
        $started = $adapter->initiate($attempt);
        $this->assertStringContainsString('oman.paymob.com/unifiedcheckout/', $started['redirect_url']);
        $attempt = $this->payments->recordProviderReference($attempt->public_id, $started['provider_reference']);

        $object = [
            'amount_cents' => 7125,
            'created_at' => '2026-10-16T00:00:00.000000+04:00',
            'currency' => 'OMR',
            'error_occured' => false,
            'has_parent_transaction' => false,
            'id' => 998877,
            'integration_id' => 12345,
            'is_3d_secure' => true,
            'is_auth' => false,
            'is_capture' => false,
            'is_refunded' => false,
            'is_standalone_payment' => true,
            'is_voided' => false,
            'order' => ['id' => 778899, 'merchant_order_id' => $attempt->public_id],
            'owner' => 1,
            'pending' => false,
            'source_data' => ['pan' => '1234', 'sub_type' => 'Visa', 'type' => 'card'],
            'success' => true,
        ];
        $hmacKeys = [
            'amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction',
            'id', 'integration_id', 'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded',
            'is_standalone_payment', 'is_voided', 'order.id', 'owner', 'pending',
            'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success',
        ];
        $sign = function (array $callback) use ($hmacKeys): string {
            $hmacString = implode('', array_map(function (string $key) use ($callback) {
                $value = match ($key) {
                    'order.id' => data_get($callback, 'order.id'),
                    'source_data.pan' => data_get($callback, 'source_data.pan'),
                    'source_data.sub_type' => data_get($callback, 'source_data.sub_type'),
                    'source_data.type' => data_get($callback, 'source_data.type'),
                    default => $callback[$key] ?? '',
                };
                return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }, $hmacKeys));
            return hash_hmac('sha512', $hmacString, 'hmac_phase');
        };
        $hmac = $sign($object);
        $request = Request::create('/callback?hmac=' . $hmac, 'POST', [
            'type' => 'TRANSACTION',
            'obj' => $object,
        ]);

        $verified = $adapter->webhook($request);
        $this->assertSame('paid', $verified['status']);
        $this->assertSame('998877', $verified['transaction_id']);
        $this->assertEquals(7.125, $verified['amount']);
        $this->assertTrue($verified['evidence']['hmac']);

        $failed = array_replace($object, ['id' => 998878, 'success' => false]);
        $failedResult = $adapter->webhook(Request::create('/callback?hmac=' . $sign($failed), 'POST', [
            'type' => 'TRANSACTION', 'obj' => $failed,
        ]));
        $this->assertSame('pending', $failedResult['status']);

        $wrongIntegration = array_replace($object, ['id' => 998879, 'integration_id' => 99999]);
        $this->expectValidationError(
            fn () => $adapter->webhook(Request::create('/callback?hmac=' . $sign($wrongIntegration), 'POST', [
                'type' => 'TRANSACTION', 'obj' => $wrongIntegration,
            ])),
            'payment'
        );
    }

    public function test_failed_hosted_attempt_can_be_retried_without_creating_another_sale(): void
    {
        $sale = $this->saleWithCurrency(10, 'NGN');
        $attempt = $this->payments->start($sale->id, 'OPay');
        $this->payments->fail($attempt->public_id, 'declined');

        $retry = $this->payments->start($sale->id, 'OPay');

        $this->assertNotSame($attempt->id, $retry->id);
        $this->assertSame($sale->id, $retry->sale_id);
        $this->assertSame('pending', $retry->state);
        $this->assertStringContainsString(':retry:2', $retry->idempotency_key);
    }

    public function test_hosted_checkout_creation_is_reserved_and_resumable_from_encrypted_storage(): void
    {
        $attempt = $this->payments->start($this->saleWithCurrency(10, 'NGN')->id, 'OPay');
        $reserved = $this->payments->reserveProviderCreation($attempt->public_id);
        $this->assertSame(StorefrontPaymentService::CREATION_CREATING, $reserved->creation_state);

        $setup = [
            'provider_reference' => 'ECOM-' . str_replace('-', '', $attempt->public_id),
            'redirect_url' => 'https://checkout.example/resume-token',
        ];
        $created = $this->payments->completeProviderCreation(
            $attempt->public_id,
            $setup['provider_reference'],
            $setup
        );

        $this->assertSame(StorefrontPaymentService::CREATION_CREATED, $created->creation_state);
        $this->assertNotSame(json_encode($setup), $created->provider_checkout_data);
        $this->assertSame($setup, $this->payments->providerSetup($created));
        $this->assertSame($created->id, $this->payments->reserveProviderCreation($attempt->public_id)->id);
    }

    public function test_unknown_provider_creation_outcome_blocks_a_second_external_create(): void
    {
        $attempt = $this->payments->start($this->saleWithCurrency(10, 'NGN')->id, 'OPay');
        $this->payments->reserveProviderCreation($attempt->public_id);
        $this->payments->requireProviderCreationRecovery($attempt->public_id, 'network timeout after request write');

        $this->assertSame(StorefrontPaymentService::CREATION_RECOVERY, $attempt->fresh()->creation_state);
        $this->expectValidationError(
            fn () => $this->payments->reserveProviderCreation($attempt->public_id),
            'payment'
        );

        $recovered = $this->payments->recoverProviderCreation(
            $attempt->public_id,
            'ECOM-' . str_replace('-', '', $attempt->public_id),
            'https://sandboxcashier.opaycheckout.com/payment/recovered-token',
            'Matched the unique merchant reference in the provider dashboard.'
        );
        $this->assertSame(StorefrontPaymentService::CREATION_CREATED, $recovered->creation_state);
        $this->assertTrue($this->payments->providerSetup($recovered)['recovered']);
    }

    public function test_opay_and_paymob_transport_failures_are_classified_as_unknown_outcomes(): void
    {
        DB::table('external_services')->where('name', 'OPay')->update([
            'active' => 1,
            'module_status' => json_encode(['ecommerce' => true]),
            'details' => 'Mode,Merchant_ID,Public_Key,Secret_Key,Country;test,merchant_phase,pub_phase,secret_phase,NG',
        ]);
        DB::table('external_services')->where('name', 'Paymob Oman')->update([
            'active' => 1,
            'module_status' => json_encode(['ecommerce' => true]),
            'details' => 'Mode,Secret_Key,Public_Key,Integration_IDs,HMAC_Secret;test,sk_phase,pk_phase,12345,hmac_phase',
        ]);
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));

        foreach ([
            [app(OPayPaymentAdapter::class), $this->payments->start($this->saleWithCurrency(10, 'NGN')->id, 'OPay')],
            [app(PaymobOmanPaymentAdapter::class), tap(
                $this->payments->start($this->saleWithCurrency(10, 'OMR')->id, 'Paymob Oman'),
                fn ($attempt) => $attempt->sale()->update(['billing_phone' => '+96890000000'])
            )],
        ] as [$adapter, $attempt]) {
            try {
                $adapter->initiate($attempt);
                $this->fail('Expected an unknown provider creation outcome.');
            } catch (ProviderCreationException $exception) {
                $this->assertTrue($exception->outcomeUnknown);
            }
        }
    }

    public function test_mpesa_ecommerce_confirmation_is_exactly_once(): void
    {
        config(['app.url' => 'https://merchant.example']);
        \Illuminate\Support\Facades\URL::forceScheme('https');
        DB::table('external_services')->where('name', 'Mpesa')->update([
            'active' => 1,
            'module_status' => json_encode(['ecommerce' => true, 'pos' => true]),
            'details' => 'Mode,consumer_Key,consumer_Secret,passkey,shortcode,TillNumber,TransactionType;sandbox,key,secret,pass,174379,,CustomerPayBillOnline',
        ]);
        $sale = $this->saleWithCurrency(125, 'KES');
        $sale->update(['billing_phone' => '0712345678']);
        $attempt = $this->payments->start($sale->id, 'Mpesa');
        $checkoutId = 'ws_CO_161020261234567890';

        Http::fake(function ($request) use ($checkoutId) {
            if (str_contains($request->url(), '/oauth/')) {
                return Http::response(['access_token' => 'daraja-token'], 200);
            }
            if (str_contains($request->url(), '/stkpush/v1/processrequest')) {
                $this->assertSame(125, (int) $request->data()['Amount']);
                $this->assertSame('254712345678', $request->data()['PhoneNumber']);
                return Http::response([
                    'ResponseCode' => '0',
                    'MerchantRequestID' => 'merchant-request-1',
                    'CheckoutRequestID' => $checkoutId,
                ], 200);
            }
            return Http::response([
                'ResponseCode' => '0',
                'CheckoutRequestID' => $checkoutId,
                'ResultCode' => '0',
            ], 200);
        });

        $adapter = app(MpesaPaymentAdapter::class);
        $this->payments->reserveProviderCreation($attempt->public_id);
        $setup = $adapter->initiate($attempt);
        $this->payments->requireProviderCreationRecovery(
            $attempt->public_id,
            'Simulated local persistence failure after Daraja accepted the STK request.'
        );

        $payload = ['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'merchant-request-1',
            'CheckoutRequestID' => $checkoutId,
            'ResultCode' => 0,
            'ResultDesc' => 'Success',
            'CallbackMetadata' => ['Item' => [
                ['Name' => 'Amount', 'Value' => 125],
                ['Name' => 'MpesaReceiptNumber', 'Value' => 'QAG7TEST123'],
                ['Name' => 'PhoneNumber', 'Value' => 254712345678],
            ]],
        ]]];
        $service = app(\App\Services\Payment\MpesaService::class);
        $this->assertSame(200, $service->callback(Request::create('/payment/mpesa/callback', 'POST', $payload))->getStatusCode());
        $this->assertSame(200, $service->callback(Request::create('/payment/mpesa/callback', 'POST', $payload))->getStatusCode());

        $this->assertSame('paid', $attempt->fresh()->state);
        $this->assertSame(StorefrontPaymentService::CREATION_CREATED, $attempt->fresh()->creation_state);
        $this->assertSame($checkoutId, $attempt->fresh()->provider_reference);
        $this->assertSame(1, Payment::where('sale_id', $sale->id)->count());
        $this->assertSame('finalized', DB::table('mpesa_payment_attempts')->where('checkout_request_id', $checkoutId)->value('status'));
    }

    public function test_mpesa_operator_can_attach_confirmed_funds_once_to_an_exact_unpaid_sale(): void
    {
        $sale = $this->saleWithCurrency(125, 'KES');
        $operatorId = (int) DB::table('users')->value('id');
        DB::table('mpesa_payment_attempts')->insert([
            'checkout_request_id' => 'operator-attach-checkout',
            'merchant_request_id' => 'operator-merchant',
            'user_id' => $operatorId,
            'expected_amount' => 125,
            'currency' => 'KES',
            'phone' => '254712345678',
            'status' => 'confirmed',
            'receipt_number' => 'OPATTACH123',
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $recovery = app(\App\Services\Payment\MpesaOperatorRecoveryService::class);
        $resolved = $recovery->attach('operator-attach-checkout', $sale->id, $operatorId, 'Matched bank statement and customer order.');

        $this->assertSame('finalized', $resolved->status);
        $this->assertSame('attached', $resolved->resolution_state);
        $this->assertSame(1, Payment::where('sale_id', $sale->id)->where('paying_method', 'M-Pesa')->count());
        $this->assertSame(4, (int) $sale->fresh()->payment_status);
        $this->expectValidationError(
            fn () => $recovery->attach('operator-attach-checkout', $sale->id, $operatorId, 'Duplicate attempt.'),
            'checkout'
        );
    }

    public function test_mpesa_refund_recovery_requires_and_preserves_provider_evidence(): void
    {
        $operatorId = (int) DB::table('users')->value('id');
        DB::table('mpesa_payment_attempts')->insert([
            'checkout_request_id' => 'operator-refund-checkout',
            'merchant_request_id' => 'operator-refund-merchant',
            'user_id' => $operatorId,
            'expected_amount' => 125,
            'currency' => 'KES',
            'phone' => '254712345678',
            'status' => 'confirmed',
            'receipt_number' => 'OPREFUND123',
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $recovery = app(\App\Services\Payment\MpesaOperatorRecoveryService::class);
        $pending = $recovery->requireRefund('operator-refund-checkout', $operatorId, 'No safe sale can be reconstructed.');
        $this->assertSame('refund_required', $pending->resolution_state);
        $this->assertSame('confirmed', $pending->status);

        $refunded = $recovery->recordRefund(
            'operator-refund-checkout',
            $operatorId,
            'Safaricom reversal verified.',
            'DAR-REVERSAL-7788'
        );
        $this->assertSame('refunded', $refunded->status);
        $this->assertSame('DAR-REVERSAL-7788', $refunded->refund_reference);
        $this->assertSame(0, Payment::where('payment_reference', 'mpesa-recovery-OPREFUND123')->count());
    }

    public function test_pos_opay_and_paymob_cannot_post_from_browser_only_success_state(): void
    {
        $domain = app(\App\Services\Domain\SaleDomainService::class);
        foreach (['opay', 'paymob'] as $provider) {
            try {
                $domain->rejectUnverifiedProviderTender($provider, ucfirst($provider));
                $this->fail("{$provider} must not post without a persisted verified POS attempt.");
            } catch (SaleValidationException $exception) {
                $this->assertStringContainsString('persisted, server-verified payment attempt', $exception->getMessage());
            }
        }
    }

    private function sale(float $total = 100): Sale
    {
        return Sale::create([
            'reference_no' => 'P3B4A-' . uniqid(),
            'user_id' => (int) DB::table('users')->where('email', 'ecommerce-user@example.test')->value('id'),
            'customer_id' => (int) DB::table('customers')->where('email', 'ecommerce-customer@example.test')->value('id'),
            'warehouse_id' => (int) DB::table('warehouses')->where('name', 'Ecommerce Test Warehouse')->value('id'),
            'biller_id' => (int) DB::table('billers')->where('email', 'ecommerce-biller@example.test')->value('id'),
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => $total,
            'grand_total' => $total,
            'sale_status' => 2,
            'payment_status' => 1,
            'paid_amount' => 0,
            'sale_type' => 'online',
            'currency_id' => $this->currency->id,
            'exchange_rate' => 1,
        ]);
    }

    private function currencyWithCode(string $code): Currency
    {
        return Currency::create([
            'name' => 'Phase 3B.4A ' . $code . ' ' . uniqid(),
            'code' => $code,
            'symbol' => '$',
            'exchange_rate' => 1,
            'is_active' => 1,
        ]);
    }

    private function saleWithCurrency(float $total, string $code): Sale
    {
        $original = $this->currency;
        $this->currency = Currency::where('code', $code)->first() ?? $this->currencyWithCode($code);
        $sale = $this->sale($total);
        $this->currency = $original;
        return $sale;
    }

    private function expectValidationError(callable $callback, string $key): void
    {
        try {
            $callback();
            $this->fail("Expected validation error for {$key}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }
}
