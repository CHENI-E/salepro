<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Feature;

use Corecave\Zatca\Exceptions\ApiException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use Modules\ZatcaIntegrationKsa\Contracts\ZatcaEngine;
use Modules\ZatcaIntegrationKsa\Entities\{ZatcaDocument, ZatcaEgsUnit};
use Modules\ZatcaIntegrationKsa\Services\{ZatcaDocumentService, ZatcaModeService, ZatcaSaleSnapshotFactory, ZatcaRetryPolicy, ZatcaReturnDispatchRecovery, ZatcaHostingReadiness};
use Tests\TestCase;

/** Real isolated persistence/locks, fake transport; no authority credentials. */
class ZatcaRetryDatabaseTest extends TestCase
{
    use DatabaseTransactions;

    private ZatcaEgsUnit $egs;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('salepro_testing', DB::selectOne('SELECT DATABASE() AS name')->name);
        Http::preventStrayRequests();
        config(['zatcaintegrationksa.production_enabled' => false, 'zatcaintegrationksa.processing_lock_store' => 'file',
            'zatcaintegrationksa.retry.max_attempts' => 2, 'zatcaintegrationksa.retry.minimum_delay_seconds' => 60,
            'zatcaintegrationksa.retry.maximum_delay_seconds' => 3600, 'zatcaintegrationksa.retry.stale_after_seconds' => 300]);
        $this->egs = ZatcaEgsUnit::create(['warehouse_id' => 987654, 'environment' => 'simulation',
            'egs_uuid' => (string) Str::uuid(), 'organization_name' => 'TEST ONLY', 'organization_unit_name' => 'TEST',
            'common_name' => 'TEST', 'vat_number' => '300000000000003', 'seller_name' => 'TEST', 'crn' => '1234567890',
            'business_category' => 'TEST', 'street' => 'TEST', 'building_number' => '1234', 'district' => 'TEST',
            'city' => 'TEST', 'postal_code' => '12214', 'current_icv' => 10, 'previous_invoice_hash' => 'unchanged-chain']);
        $recovery = \Mockery::mock(ZatcaReturnDispatchRecovery::class);
        $recovery->shouldReceive('run')->andReturn(['attempted' => 0, 'documents_created' => 0, 'needs_attention' => 0]);
        $this->instance(ZatcaReturnDispatchRecovery::class, $recovery);
        $hosting = \Mockery::mock(ZatcaHostingReadiness::class);
        $hosting->shouldReceive('recordRetryCompletion')->andReturnTrue();
        $this->instance(ZatcaHostingReadiness::class, $hosting);
    }

    private function document(int $icv = 1, array $overrides = []): ZatcaDocument
    {
        return ZatcaDocument::create(array_replace(['uuid' => (string) Str::uuid(), 'egs_unit_id' => $this->egs->id,
            'warehouse_id' => $this->egs->warehouse_id, 'source_type' => 'sale', 'source_id' => $icv,
            'invoice_number' => 'TEST-ONLY-'.$icv, 'document_type' => 'invoice', 'invoice_subtype' => 'simplified',
            'environment' => 'simulation', 'icv' => $icv, 'previous_hash' => 'unchanged-predecessor',
            'status' => 'signed', 'signed_xml' => '<SyntheticOnly/>', 'invoice_hash' => 'unchanged-hash',
            'snapshot' => ['synthetic' => true], 'updated_at' => now()->subHours(2)], $overrides));
    }

    private function service($engine): ZatcaDocumentService
    {
        $service = new ZatcaDocumentService(new ZatcaModeService, new ZatcaSaleSnapshotFactory, $engine);
        $this->instance(ZatcaDocumentService::class, $service);
        return $service;
    }

    private function accepted(ZatcaDocument $document): array
    {
        return ['accepted' => true, 'status' => 'reported', 'response' => ['reportingStatus' => 'REPORTED'],
            'signed_xml' => $document->signed_xml, 'cleared_xml' => null, 'qr_code' => 'synthetic-qr', 'warnings' => [], 'errors' => []];
    }

    public function test_signing_failures_stop_at_cap_and_manual_retry_preserves_original_identity(): void
    {
        $document = $this->document(overrides: ['status' => 'pending', 'signed_xml' => null, 'invoice_hash' => null]);
        $identity = $document->only(['uuid', 'icv', 'previous_hash', 'source_id', 'snapshot']);
        $engine = \Mockery::mock(ZatcaEngine::class);
        $engine->shouldReceive('signDocument')->times(3)->andThrow(new \RuntimeException('Synthetic signing failure'));
        $engine->shouldNotReceive('submitDocument');
        $service = $this->service($engine);
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $this->artisan('zatca:retry-pending', ['--limit' => 1])->assertSuccessful();
            self::assertEquals($attempt, $document->fresh()->attempts);
            $document->refresh()->update(['updated_at' => now()->subHours(2)]);
        }
        $this->artisan('zatca:retry-pending', ['--limit' => 1])->expectsOutput('Processed 0 ZATCA document(s); 0 accepted.')->assertSuccessful();
        self::assertEquals(2, $document->fresh()->attempts);
        $checks = (new ZatcaHostingReadiness)->checks();
        self::assertSame('warning', collect($checks)->firstWhere('label', 'Automatic retry limit')['status']);
        $service->retryDocument($document); // Explicit operator retry, not an automatic cap bypass.
        self::assertEquals(3, $document->fresh()->attempts);
        self::assertNull($document->fresh()->submitted_at);
        self::assertSame($identity, $document->fresh()->only(array_keys($identity)));
        self::assertEquals(10, $this->egs->fresh()->current_icv);
        self::assertSame('unchanged-chain', $this->egs->fresh()->previous_invoice_hash);
    }

    public function test_stale_candidate_is_rechecked_under_lock_after_another_attempt(): void
    {
        $document = $this->document(overrides: ['status' => 'retryable_failure']);
        $staleCandidate = $document->fresh();
        $engine = \Mockery::mock(ZatcaEngine::class);
        $engine->shouldNotReceive('signDocument');
        $engine->shouldNotReceive('submitDocument');
        $service = $this->service($engine);
        $document->update(['attempts' => 1, 'updated_at' => now()]);
        self::assertEquals(1, $service->retryDocument($staleCandidate, automatic: true)->attempts);
        $document->update(['attempts' => 2, 'updated_at' => now()->subHours(2)]);
        self::assertEquals(2, $service->retryDocument($staleCandidate, automatic: true)->attempts);
    }

    public function test_candidates_in_backoff_do_not_starve_a_later_due_document(): void
    {
        config(['zatcaintegrationksa.retry.max_attempts' => 12]);
        for ($i = 1; $i <= 5; $i++) {
            $this->document($i, ['status' => 'retryable_failure', 'attempts' => 10, 'updated_at' => now()->subMinutes(2)]);
        }
        $due = $this->document(6);
        $engine = \Mockery::mock(ZatcaEngine::class);
        $engine->shouldNotReceive('signDocument');
        $engine->shouldReceive('submitDocument')->once()->withArgs(fn ($doc, $egs) => $doc->id === $due->id)->andReturn($this->accepted($due));
        $this->service($engine);
        $this->artisan('zatca:retry-pending', ['--limit' => 1])->expectsOutput('Processed 1 ZATCA document(s); 1 accepted.')->assertSuccessful();
        self::assertSame('reported', $due->fresh()->status);
        self::assertSame(5, ZatcaDocument::where('status', 'retryable_failure')->where('attempts', 10)->count());
    }

    public function test_lost_response_reuses_identical_payload_without_repeating_local_financial_effects(): void
    {
        $document = $this->document();
        $before = [DB::table('sales')->count(), DB::table('payments')->count(), DB::table('journal_entries')->count()];
        $sent = [];
        $engine = \Mockery::mock(ZatcaEngine::class);
        $engine->shouldNotReceive('signDocument');
        $engine->shouldReceive('submitDocument')->twice()->andReturnUsing(function ($doc) use (&$sent) {
            $sent[] = $doc->only(['uuid', 'invoice_hash', 'signed_xml', 'icv', 'previous_hash', 'snapshot']);
            if (count($sent) === 1) { throw ApiException::timeout(); } // Synthetic remote acceptance with lost reply.
            return $this->accepted($doc);
        });
        $service = $this->service($engine);
        self::assertSame('retryable_failure', $service->retryDocument($document, automatic: true)->status);
        $document->refresh()->update(['updated_at' => now()->subHours(2)]);
        self::assertSame('reported', $service->retryDocument($document, automatic: true)->status);
        $service->retryDocument($document, automatic: true);
        self::assertSame($sent[0], $sent[1]);
        self::assertEquals(2, $document->fresh()->attempts);
        self::assertNotNull($document->fresh()->accepted_at);
        self::assertSame($before, [DB::table('sales')->count(), DB::table('payments')->count(), DB::table('journal_entries')->count()]);
        self::assertSame(1, ZatcaDocument::count());
    }

    public function test_policy_obeys_time_boundaries_terminal_states_and_attempt_cap(): void
    {
        $this->freezeTime();
        $policy = new ZatcaRetryPolicy;
        $document = $this->document(overrides: ['status' => 'retryable_failure', 'attempts' => 1]);
        foreach (['reported', 'cleared', 'accepted_with_warnings', 'rejected'] as $status) {
            $document->status = $status;
            self::assertFalse($policy->eligible($document));
        }
        $document->status = 'retryable_failure';
        $document->updated_at = now()->subSeconds(59);
        self::assertFalse($policy->eligible($document));
        $document->updated_at = now()->subSeconds(60);
        self::assertTrue($policy->eligible($document));
        $document->attempts = 2;
        self::assertFalse($policy->eligible($document));
        $document->attempts = 0;
        $document->status = 'submitting';
        $document->updated_at = now()->subSeconds(299);
        self::assertFalse($policy->eligible($document));
        $document->updated_at = now()->subSeconds(300);
        self::assertTrue($policy->eligible($document));
    }

    public function test_exponential_backoff_caps_at_maximum_delay_without_mutating_the_clock(): void
    {
        $this->freezeTime();
        config(['zatcaintegrationksa.retry.max_attempts' => 12, 'zatcaintegrationksa.retry.maximum_delay_seconds' => 300]);
        $policy = new ZatcaRetryPolicy;
        $at = now();
        $clock = $at->toIso8601String();
        $document = $this->document(overrides: ['status' => 'retryable_failure', 'attempts' => 3]);
        foreach ([239 => false, 240 => true] as $seconds => $expected) {
            $document->updated_at = $at->copy()->subSeconds($seconds);
            self::assertSame($expected, $policy->eligible($document, $at));
        }
        $document->attempts = 10;
        foreach ([299 => false, 300 => true] as $seconds => $expected) {
            $document->updated_at = $at->copy()->subSeconds($seconds);
            self::assertSame($expected, $policy->eligible($document, $at));
        }
        self::assertSame($clock, $at->toIso8601String());
        $document->updated_at = now()->addMinute();
        self::assertFalse($policy->eligible($document));
    }
}
