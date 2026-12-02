<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaComplianceRequirements as Requirements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZatcaComplianceRequirementsTest extends TestCase
{
    public static function maps(): array
    {
        return [
            'B2C only' => ['0100', ['simplified_invoice', 'simplified_credit_note', 'simplified_debit_note']],
            'B2B only' => ['1000', ['standard_invoice', 'standard_credit_note', 'standard_debit_note']],
            'both' => ['1100', ['standard_invoice', 'simplified_invoice', 'standard_credit_note', 'simplified_credit_note', 'standard_debit_note', 'simplified_debit_note']],
        ];
    }

    #[DataProvider('maps')]
    public function test_only_the_required_samples_are_selected(string $map, array $names): void
    {
        $samples = Requirements::samples($map);
        self::assertSame($names, array_column($samples, 0));
        self::assertSame(range(0, count($samples) - 1), array_keys($samples));
        foreach ($samples as [$name, $type, $simplified]) {
            self::assertSame(str_starts_with($name, 'simplified_'), $simplified);
            self::assertContains($type, ['invoice', 'credit', 'debit']);
        }
    }

    #[DataProvider('maps')]
    public function test_every_required_result_must_be_present_and_successful(string $map, array $names): void
    {
        $checks = array_fill_keys($names, ['passed' => true, 'status' => 'PASS', 'errors' => []]);
        self::assertTrue(Requirements::passed($map, $checks));
        self::assertFalse(Requirements::passed($map, null));
        self::assertFalse(Requirements::passed($map, []));
        foreach ($names as $name) {
            $missing = $checks;
            unset($missing[$name]);
            self::assertFalse(Requirements::passed($map, $missing));
            foreach ([
                ['passed' => false, 'status' => 'PASS', 'errors' => []],
                ['passed' => true, 'status' => 'ERROR', 'errors' => []],
                ['passed' => true, 'status' => 'UNKNOWN', 'errors' => []],
                ['passed' => true, 'status' => 'PASS', 'errors' => [['code' => 'REJECTED']]],
                ['passed' => 'true', 'status' => 'PASS', 'errors' => []],
                ['passed' => true, 'status' => 'PASS'],
                [],
            ] as $invalid) {
                $failed = $checks;
                $failed[$name] = $invalid;
                self::assertFalse(Requirements::passed($map, $failed));
            }
            $warning = $checks;
            $warning[$name] = ['passed' => true, 'status' => 'WARNING', 'errors' => [], 'warnings' => [['code' => 'REVIEW']]];
            self::assertTrue(Requirements::passed($map, $warning));
        }
    }

    public function test_b2c_cannot_satisfy_b2b_or_combined_requirements(): void
    {
        $checks = array_fill_keys(array_column(Requirements::samples('0100'), 0), ['passed' => true, 'status' => 'PASS', 'errors' => []]);
        self::assertTrue(Requirements::passed('0100', $checks));
        self::assertFalse(Requirements::passed('1000', $checks));
        self::assertFalse(Requirements::passed('1100', $checks));
        // Historical B2B permission failures do not replace or fail B2C requirements.
        foreach (Requirements::samples('1000') as [$name]) {
            $checks[$name] = ['passed' => false, 'status' => 'ERROR', 'errors' => [['code' => 'certificate-permissions']]];
        }
        self::assertTrue(Requirements::passed('0100', $checks));
        self::assertFalse(Requirements::passed('1100', $checks));
    }

    public function test_unknown_functionality_map_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Requirements::samples('0000');
    }

    #[DataProvider('maps')]
    public function test_already_completed_is_not_a_pass_until_operational_issuance(string $map, array $names): void
    {
        $checks = [];
        foreach ($names as $name) {
            $document = match ($name) {
                'standard_invoice' => 'STANDARD',
                'simplified_invoice' => 'SIMPLIFIED',
                default => strtoupper($name),
            };
            $checks[$name] = ['passed' => false, 'status' => 'HTTP_406', 'warnings' => [],
                'errors' => [['code' => 'Submitted before', 'message' => 'Compliance check already completed for '.$document.'.']]];
        }
        self::assertTrue(Requirements::canReconcile($map, $checks));
        self::assertFalse(Requirements::passed($map, $checks));
        $confirmed = Requirements::confirmedByOperationalCsid($map, $checks);
        self::assertTrue(Requirements::passed($map, $confirmed));
        foreach ($names as $name) {
            self::assertSame($checks[$name], $confirmed[$name]['previous_result']);
        }
        $missing = $checks;
        unset($missing[$names[0]]);
        self::assertFalse(Requirements::canReconcile($map, $missing));
        foreach ([
            ['code' => 'certificate-permissions', 'message' => 'Compliance check already completed for SIMPLIFIED.'],
            ['code' => 'Submitted before', 'message' => 'Unrecognized response'],
            ['code' => 'Submitted before', 'message' => 'Compliance check already completed for ANOTHER_TYPE.'],
        ] as $error) {
            $invalid = $checks;
            $invalid[$names[0]]['errors'] = [$error];
            self::assertFalse(Requirements::canReconcile($map, $invalid));
        }
        $additionalError = $checks;
        $additionalError[$names[0]]['errors'][] = ['code' => 'Invalid-CSR'];
        self::assertFalse(Requirements::canReconcile($map, $additionalError));
        $forged = $confirmed;
        unset($forged[$names[0]]['verified_by']);
        self::assertFalse(Requirements::passed($map, $forged));
        $confirmed[$names[0]]['previous_result']['errors'][0]['code'] = 'REJECTED';
        self::assertFalse(Requirements::passed($map, $confirmed));
    }

    public function test_missing_or_failed_results_cannot_be_reconciled(): void
    {
        self::assertFalse(Requirements::canReconcile('0100', null));
        self::assertFalse(Requirements::canReconcile('0100', []));
        $this->expectException(InvalidArgumentException::class);
        Requirements::confirmedByOperationalCsid('0100', []);
    }

    public function test_engine_controller_and_view_use_the_same_requirements(): void
    {
        $module = dirname(__DIR__, 2);
        $engine = file_get_contents($module.'/Services/CorecaveZatcaEngine.php');
        self::assertStringContainsString('$samples = ZatcaComplianceRequirements::samples', $engine);
        self::assertStringContainsString('foreach ($samples as $index', $engine);
        self::assertStringContainsString("'passed' => ZatcaComplianceRequirements::passed", $engine);
        $controller = file_get_contents($module.'/Http/Controllers/ZatcaController.php');
        self::assertStringContainsString('ZatcaComplianceRequirements::passed((string) $egs->invoice_types, $egs->compliance_checks)', $controller);
        self::assertStringNotContainsString('All six', $controller);
        self::assertLessThan(strpos($controller, '::confirmedByOperationalCsid('), strpos($controller, '$response = $this->engine->requestProductionCsid($egs);'));
        $view = file_get_contents($module.'/Resources/views/settings.blade.php');
        self::assertStringNotContainsString('/6 compliance', $view);
        self::assertStringNotContainsString('Run six compliance', $view);
        self::assertStringContainsString('ZatcaComplianceRequirements::samples', $view);
        // The shared dialog's click handler also matches ancestors. A form-level
        // attribute catches the button click as a form click and never submits.
        self::assertStringContainsString('type="submit" data-confirm-message="Ask ZATCA to verify prior completion', $view);
        self::assertStringNotContainsString('method="post" data-confirm-message="Ask ZATCA to verify prior completion', $view);
        self::assertDoesNotMatchRegularExpression('/<form\b[^>]*\bdata-confirm(?:-message)?=/', $view);
        self::assertStringContainsString('Prepare B2B + B2C EGS', $view);
    }
}
