<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Corecave\Zatca\Certificate\CsrGenerator;
use Corecave\Zatca\Exceptions\ApiException;
use GuzzleHttp\Psr7\Response;
use Modules\ZatcaIntegrationKsa\Entities\ZatcaEgsUnit;
use Modules\ZatcaIntegrationKsa\Services\CorecaveZatcaEngine;
use Modules\ZatcaIntegrationKsa\Services\ZatcaOnboardingErrorMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZatcaOnboardingTest extends TestCase
{
    public static function environments(): array
    {
        return [
            'simulation uses its required template' => ['simulation', 'PREZATCA-Code-Signing'],
            'production keeps the production template' => ['production', 'ZATCA-Code-Signing'],
            'existing sandbox behavior is preserved' => ['sandbox', 'ZATCA-Code-Signing'],
        ];
    }

    #[DataProvider('environments')]
    public function test_generated_csr_contains_the_environment_template_and_correct_identity(string $environment, string $template): void
    {
        $egs = new ZatcaEgsUnit;
        $egs->setRawAttributes([
            'environment' => $environment,
            'organization_name' => 'SalePro Test Company',
            'organization_unit_name' => 'Test Branch',
            'common_name' => 'SalePro-test-EGS',
            'solution_version' => '1.0',
            'egs_uuid' => 'a660db0c-1b4d-4be6-b3da-7e14ee533489',
            'vat_number' => '300000000000003',
            'invoice_types' => '1100',
            'business_category' => 'Services',
            'city' => 'Riyadh',
        ]);

        $keys = (new CorecaveZatcaEngine)->generateCsr($egs);
        $der = base64_decode(preg_replace('/-----[^\r\n]+-----|\s+/', '', $keys['csr']), true);
        self::assertNotFalse($der);
        // Inspect the actual DER extension, not just the configuration text.
        self::assertStringContainsString("\x13".chr(strlen($template)).$template, $der);
        self::assertSame($environment === 'simulation', str_contains($der, 'PREZATCA-Code-Signing'));
        self::assertStringContainsString('300000000000003', $der);
        self::assertStringContainsString('Services', $der);
        self::assertTrue((new CsrGenerator)->verifyKeyPair($keys['csr'], $keys['private_key']));
        $subject = openssl_csr_get_subject($keys['csr']);
        self::assertSame('SalePro Test Company', $subject['O']);
        self::assertSame('Test Branch', $subject['OU']);
    }

    public function test_invalid_otp_from_the_observed_response_is_actionable(): void
    {
        $body = ['errors' => [['code' => 'Invalid-OTP', 'message' => 'The provided OTP is invalid']]];
        $exception = ApiException::fromResponse(new Response(400), $body);

        self::assertSame('ZATCA API request failed with status 400', $exception->getMessage());
        $message = ZatcaOnboardingErrorMessage::fromException($exception, '123456');
        self::assertStringContainsString('Invalid-OTP', $message);
        self::assertStringContainsString('Generate a fresh OTP', $message);
        self::assertStringContainsString('EGS environment and VAT account', $message);
        self::assertStringNotContainsString('123456', $message);
    }

    public function test_other_validation_errors_are_visible_without_response_secrets_or_echoed_otp(): void
    {
        $body = [
            'errors' => [['code' => 'Invalid-CSR', 'message' => '<b>Invalid CSR</b> for OTP 123456']],
            'secret' => 'must-not-appear',
            'binarySecurityToken' => 'must-not-appear-either',
        ];
        $message = ZatcaOnboardingErrorMessage::fromException(
            ApiException::fromResponse(new Response(400), $body),
            '123456'
        );

        self::assertSame('Invalid-CSR: Invalid CSR for OTP [redacted]', $message);
        self::assertStringNotContainsString('must-not-appear', $message);
    }

    public function test_network_or_unstructured_errors_keep_their_message(): void
    {
        self::assertSame(
            'ZATCA API request timed out.',
            ZatcaOnboardingErrorMessage::fromException(ApiException::timeout())
        );
    }
}
