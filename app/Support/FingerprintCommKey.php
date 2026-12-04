<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * ZK UDP CMD_AUTH challenge response (commpro.c MakeKey convention).
 * Protocol reference: pyzk, zk/base.py, make_commkey (GPL reference;
 * this is an independent PHP implementation of the wire algorithm).
 * This legacy scrambling is NOT encryption of the network connection.
 */
final class FingerprintCommKey
{
    public const CMD_AUTH = 1102;

    public static function valid(string $key): bool
    {
        return PHP_INT_SIZE >= 8 && preg_match('/\A[0-9]{1,10}\z/', $key) === 1
            && (int) $key <= 4294967295;
    }

    public static function payload(string $key, int $session): string
    {
        if (! self::valid($key) || $session <= 0 || $session > 65535) {
            throw new InvalidArgumentException('Parameter autentikasi fingerprint tidak valid.');
        }
        $number = (int) $key;
        $reversed = 0;
        for ($i = 0; $i < 32; $i++) {
            $reversed = ($reversed << 1) | (($number >> $i) & 1);
        }
        $word = ($reversed + $session) & 0xffffffff;
        $bytes = pack('V', $word) ^ 'ZKSO';
        // The device expects two little-endian 16-bit words swapped, followed
        // by the fixed protocol tick (50). No guessed keys or multiple tries.
        $swapped = substr($bytes, 2, 2).substr($bytes, 0, 2);
        return ($swapped[0] ^ "\x32").($swapped[1] ^ "\x32")."\x32".($swapped[3] ^ "\x32");
    }
}
