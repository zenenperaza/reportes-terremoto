<?php

namespace Tests\Unit;

use App\Support\ReportPeriod;
use Illuminate\Translation\{ArrayLoader, Translator};
use Illuminate\Validation\Factory;
use PHPUnit\Framework\TestCase;

class ReportPeriodRulesTest extends TestCase
{
    public function test_numeric_gaps_empty_placeholders_and_legacy_single_periods_are_valid(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'es'));
        foreach ([null, '', '2026-10', 'unassigned', [], ['', '2026-10'], [null, '2026-10'], [1 => '2026-10'],
            [2 => '2026-09', 7 => '2026-10', 10 => 'unassigned'], array_fill(0, 240, '2026-10')] as $periods) {
            $this->assertTrue($factory->make(['reporting_period' => $periods], ['reporting_period' => ReportPeriod::rules()])->passes());
        }
        $this->assertSame(['2026-09', '2026-10'], ReportPeriod::selection([2 => null, 3 => '2026-09', 5 => '2026-10', 8 => '2026-09']));
    }

    public function test_invalid_periods_nested_values_associative_keys_and_limit_are_still_rejected(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'es'));
        foreach ([['wrong_key' => '2026-10'], [-1 => '2026-10'], [['2026-10']], [1 => ['2026-10']], ['2026-00'],
            ['2026-13'], ['October 2026'], [false], [202610], array_fill(0, 241, '2026-10')] as $periods) {
            $this->assertTrue($factory->make(['reporting_period' => $periods], ['reporting_period' => ReportPeriod::rules()])->fails());
        }
    }
}
