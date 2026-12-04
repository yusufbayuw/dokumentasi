<?php

namespace Tests\Unit;

use App\Support\FingerprintCommKey;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class FingerprintCommKeyTest extends TestCase
{
    public function test_reference_vectors_from_commpro_wire_algorithm(): void
    {
        $this->assertSame('617d32de', bin2hex(FingerprintCommKey::payload('0', 42855)));
        $this->assertSame('297f325e', bin2hex(FingerprintCommKey::payload('123456', 42855)));
        $this->assertSame('4136327d', bin2hex(FingerprintCommKey::payload('1234', 1234)));
        $this->assertSame(FingerprintCommKey::payload('001234', 1234), FingerprintCommKey::payload('1234', 1234));
    }

    public function test_only_explicit_numeric_uint32_keys_are_accepted(): void
    {
        foreach (['0', '001234', '4294967295'] as $key) {
            $this->assertTrue(FingerprintCommKey::valid($key));
        }
        foreach (['', '-1', '4294967296', '1e3', 'abcd', '1 2', "12\n"] as $key) {
            $this->assertFalse(FingerprintCommKey::valid($key));
        }
        $this->expectException(InvalidArgumentException::class);
        FingerprintCommKey::payload('1234', 0);
    }
}
