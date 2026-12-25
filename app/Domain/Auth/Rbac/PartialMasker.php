<?php

namespace App\Domain\Auth\Rbac;

/**
 * Scalar partial-mask algorithms shared by FieldMasker.
 */
final class PartialMasker
{
    public static function apply(mixed $value, string $type): mixed
    {
        if ($value === null || ! is_scalar($value)) {
            return $value;
        }

        $text = (string) $value;
        if ($text === '') {
            return $value;
        }

        $length = mb_strlen($text);

        return match ($type) {
            'email' => self::maskEmail($text),
            'id_card' => self::maskIdCard($text, $length),
            'mobile' => self::maskMobile($text, $length),
            default => self::maskGeneric($text, $length),
        };
    }

    private static function maskMobile(string $text, int $length): string
    {
        if ($length >= 8) {
            return mb_substr($text, 0, 3).'****'.mb_substr($text, -4);
        }
        if ($length >= 4) {
            return mb_substr($text, 0, 1).'****'.mb_substr($text, -1);
        }

        return '****';
    }

    private static function maskEmail(string $text): string
    {
        $at = mb_strpos($text, '@');
        if ($at === false) {
            return self::maskGeneric($text, mb_strlen($text));
        }

        $local = mb_substr($text, 0, $at);
        $domain = mb_substr($text, $at + 1);

        return ($local === '' ? '***' : mb_substr($local, 0, 1).'***').'@'.$domain;
    }

    private static function maskIdCard(string $text, int $length): string
    {
        if ($length >= 10) {
            return mb_substr($text, 0, 4).str_repeat('*', max(4, $length - 8)).mb_substr($text, -4);
        }
        if ($length >= 6) {
            return mb_substr($text, 0, 2).'****'.mb_substr($text, -2);
        }

        return self::maskGeneric($text, $length);
    }

    private static function maskGeneric(string $text, int $length): string
    {
        if ($length >= 6) {
            return mb_substr($text, 0, 2).'****'.mb_substr($text, -2);
        }
        if ($length >= 4) {
            return mb_substr($text, 0, 1).'****'.mb_substr($text, -1);
        }

        return '****';
    }
}
