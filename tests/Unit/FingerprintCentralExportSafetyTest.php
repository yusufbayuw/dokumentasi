<?php

namespace Tests\Unit;

use App\Exports\FingerprintCentralExport;
use PHPUnit\Framework\TestCase;

class FingerprintCentralExportSafetyTest extends TestCase
{
    public function test_csv_formula_prefixes_are_neutralized(): void
    {
        foreach (['=1+1', '+cmd', '-2+3', '@SUM(1)', " \t=1+1"] as $value) {
            $this->assertSame("'".$value, FingerprintCentralExport::csvText($value));
        }
        $this->assertSame('0007', FingerprintCentralExport::csvText('0007'));
        $this->assertSame('Operator', FingerprintCentralExport::csvText('Operator'));
    }
}
