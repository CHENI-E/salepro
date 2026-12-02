<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZatcaTaxCategoryTest extends TestCase
{
    public function test_standard_tax_is_explicit_and_has_no_exemption_reason(): void
    {
        self::assertSame(['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null],
            (new ZatcaTaxCategory)->normalize(['category' => 'S'], '15'));
    }

    #[DataProvider('reasons')]
    public function test_each_reason_belongs_to_its_explicit_zero_rate_category(string $code, string $category): void
    {
        $result = (new ZatcaTaxCategory)->normalize(['category' => $category, 'reason_code' => $code,
            'reason_text' => "\u{00A0}سبب الضريبة\u{00A0}"], '0');
        self::assertSame(['category' => $category, 'rate' => '0.00', 'reason_code' => $code, 'reason_text' => 'سبب الضريبة'], $result);
        self::assertSame(in_array($code, ['VATEX-SA-EDU', 'VATEX-SA-HEA'], true), (new ZatcaTaxCategory)->requiresCitizenBuyer($result));
    }

    public static function reasons(): iterable
    {
        foreach (ZatcaTaxCategory::REASONS as $code => $reason) { yield $code => [$code, $reason['category']]; }
    }

    #[DataProvider('invalidMappings')]
    public function test_ambiguous_or_invalid_classifications_are_rejected(array $input, mixed $rate): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaTaxCategory)->normalize($input, $rate);
    }

    public static function invalidMappings(): iterable
    {
        $zero = ['category' => 'Z', 'reason_code' => 'VATEX-SA-32', 'reason_text' => 'Documented supply'];
        yield 'no category' => [[], '0'];
        yield 'unknown category' => [array_replace($zero, ['category' => 'X']), '0'];
        yield 'category array' => [array_replace($zero, ['category' => []]), '0'];
        yield 'unknown field' => [$zero + ['confirmed' => true], '0'];
        yield 'zero standard' => [['category' => 'S'], '0'];
        yield 'over 100 standard' => [['category' => 'S'], '101'];
        yield 'negative standard' => [['category' => 'S'], '-15'];
        yield 'rounding not allowed' => [['category' => 'S'], '15.001'];
        yield 'standard with reason code' => [array_replace($zero, ['category' => 'S']), '15'];
        yield 'standard with reason text' => [['category' => 'S', 'reason_text' => 'Not exempt'], '15'];
        yield 'positive nonstandard' => [$zero, '15'];
        yield 'reason from wrong category' => [array_replace($zero, ['category' => 'E']), '0'];
        yield 'unrecognized reason' => [array_replace($zero, ['reason_code' => 'VATEX-SA-FAKE']), '0'];
        yield 'no code' => [array_replace($zero, ['reason_code' => null]), '0'];
        yield 'array code' => [array_replace($zero, ['reason_code' => []]), '0'];
        yield 'no explanation' => [array_replace($zero, ['reason_text' => null]), '0'];
        yield 'unicode blank explanation' => [array_replace($zero, ['reason_text' => "\u{00A0}\u{2003} \n"]), '0'];
        yield 'oversize explanation' => [array_replace($zero, ['reason_text' => str_repeat('ع', 501)]), '0'];
        yield 'invalid xml control' => [array_replace($zero, ['reason_text' => "text\x01"]), '0'];
        yield 'invalid utf8' => [array_replace($zero, ['reason_text' => "text\xFF"]), '0'];
        yield 'array explanation' => [array_replace($zero, ['reason_text' => []]), '0'];
        yield 'outside without its own reason' => [array_replace($zero, ['category' => 'O']), '0'];
    }
}
