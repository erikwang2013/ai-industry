<?php

namespace App\Domain\Auth\V1;

use InvalidArgumentException;

/**
 * RFC 6238 TOTP (SHA-1, 6 digits, 30-second period) with RFC 4648 base32
 * secrets, compatible with common authenticator apps.
 */
final class TotpService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const PERIOD = 30;

    public const DIGITS = 6;

    public function generateSecret(int $bytes = 20): string
    {
        return $this->base32Encode(random_bytes(max(10, $bytes)));
    }

    public function otpauthUri(string $secret, string $account, string $issuer = 'AI Industry'): string
    {
        $label = rawurlencode($issuer).':'.rawurlencode($account);
        $query = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);

        return 'otpauth://totp/'.$label.'?'.$query;
    }

    public function code(string $secret, ?int $timestamp = null, int $period = self::PERIOD, int $digits = self::DIGITS): string
    {
        $timestamp ??= now()->getTimestamp();
        $counter = intdiv($timestamp, max(1, $period));
        $binaryKey = $this->base32Decode($secret);

        if ($binaryKey === '') {
            throw new InvalidArgumentException('Invalid TOTP secret.');
        }

        $hash = hash_hmac('sha1', pack('J', $counter), $binaryKey, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);
        $modulo = 10 ** $digits;

        return str_pad((string) ($binary % $modulo), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Return the matched time step within +/- $window steps, or null.
     */
    public function verify(string $secret, string $code, ?int $timestamp = null, int $window = 1): ?int
    {
        $normalized = preg_replace('/\s+/', '', trim($code));

        if (! is_string($normalized) || preg_match('/^\d{'.self::DIGITS.'}$/', $normalized) !== 1) {
            return null;
        }

        $timestamp ??= now()->getTimestamp();
        $currentStep = intdiv($timestamp, self::PERIOD);

        for ($offset = -abs($window); $offset <= abs($window); $offset++) {
            $step = $currentStep + $offset;

            if ($step < 0) {
                continue;
            }

            $expected = $this->code($secret, $step * self::PERIOD);

            if (hash_equals($expected, $normalized)) {
                return $step;
            }
        }

        return null;
    }

    private function base32Encode(string $bytes): string
    {
        $bits = '';

        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $output = '';

        foreach (str_split($bits, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }

            $output .= self::ALPHABET[bindec($chunk)];
        }

        return $output;
    }

    private function base32Decode(string $secret): string
    {
        $clean = strtoupper(rtrim(preg_replace('/\s+/', '', trim($secret)) ?? '', '='));

        if ($clean === '') {
            return '';
        }

        $bits = '';

        foreach (str_split($clean) as $char) {
            $index = strpos(self::ALPHABET, $char);

            if ($index === false) {
                throw new InvalidArgumentException('Invalid base32 secret.');
            }

            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';

        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $bytes .= chr(bindec($byte));
            }
        }

        return $bytes;
    }
}
