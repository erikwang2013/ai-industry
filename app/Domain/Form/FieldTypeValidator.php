<?php

namespace App\Domain\Form;

/**
 * Type/length/precision checks per manifest entity field type (design 00 §3.3).
 * Empty optional values are filtered by FormValidator before this runs.
 */
class FieldTypeValidator
{
    /**
     * @param  array<string, mixed>  $field
     */
    public function validate(string $fieldKey, array $field, mixed $value): ?string
    {
        $type = is_string($field['type'] ?? null) ? $field['type'] : 'string';

        return match ($type) {
            'string' => $this->validateString($fieldKey, $field, $value),
            'text' => is_string($value) ? null : "Field [{$fieldKey}] must be text.",
            'integer' => $this->validateInteger($fieldKey, $value, false),
            'bigint' => $this->validateInteger($fieldKey, $value, true),
            'decimal' => $this->validateDecimal($fieldKey, $field, $value),
            'boolean' => $this->validateBoolean($fieldKey, $value),
            'date' => $this->validateDate($fieldKey, $value),
            'datetime' => $this->validateDateTime($fieldKey, $value),
            'enum' => is_string($value) ? null : "Field [{$fieldKey}] must be a string enum value.",
            'reference' => $this->isPositiveId($value) ? null : "Field [{$fieldKey}] must be a valid reference id.",
            'attachment' => $this->validateAttachment($fieldKey, $value),
            'json' => is_array($value) ? null : "Field [{$fieldKey}] must be a JSON object or array.",
            'computed' => "Field [{$fieldKey}] is read-only.",
            default => throw new FormException('FORM_FIELD_TYPE_UNSUPPORTED', 422, "Field [{$fieldKey}] has unsupported type [{$type}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function validateString(string $fieldKey, array $field, mixed $value): ?string
    {
        if (! is_string($value)) {
            return "Field [{$fieldKey}] must be a string.";
        }

        $limit = is_int($field['length'] ?? null) ? $field['length'] : 128;

        if (mb_strlen($value) > $limit) {
            return "Field [{$fieldKey}] must be at most {$limit} characters.";
        }

        return null;
    }

    private function validateInteger(string $fieldKey, mixed $value, bool $bigint): ?string
    {
        $number = null;

        if (is_int($value)) {
            $number = $value;
        } elseif (is_string($value) && preg_match('/^-?(0|[1-9][0-9]*)$/', $value) === 1) {
            $cast = (int) $value;

            if ((string) $cast === $value) {
                $number = $cast;
            }
        }

        if ($number === null) {
            return "Field [{$fieldKey}] must be an integer.";
        }

        if (! $bigint && ($number < -2147483648 || $number > 2147483647)) {
            return "Field [{$fieldKey}] is out of integer range.";
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function validateDecimal(string $fieldKey, array $field, mixed $value): ?string
    {
        $precision = is_int($field['precision'] ?? null) ? $field['precision'] : 38;
        $scale = is_int($field['scale'] ?? null) ? $field['scale'] : 6;

        if ($precision < 1 || $scale < 0 || $scale > $precision) {
            throw new FormException('FORM_INVALID', 422, "Field [{$fieldKey}] has an invalid numeric precision.");
        }

        if (is_int($value)) {
            $text = (string) $value;
        } elseif (is_float($value)) {
            if (! is_finite($value)) {
                return "Field [{$fieldKey}] must be a number.";
            }

            $decimals = min(20, max(0, $scale + 4));
            $text = rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');

            if ($text === '' || $text === '-0') {
                $text = '0';
            }
        } elseif (is_string($value) && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/', $value) === 1) {
            $text = $value;
        } else {
            return "Field [{$fieldKey}] must be a number.";
        }

        $negative = str_starts_with($text, '-');
        $unsigned = $negative ? substr($text, 1) : $text;
        $parts = explode('.', $unsigned);
        $integerDigits = ltrim($parts[0], '0');
        $fractionDigits = isset($parts[1]) ? rtrim($parts[1], '0') : '';

        if (strlen($integerDigits) > $precision - $scale || strlen($fractionDigits) > $scale) {
            return "Field [{$fieldKey}] exceeds numeric({$precision},{$scale}).";
        }

        return null;
    }

    private function validateBoolean(string $fieldKey, mixed $value): ?string
    {
        $accepted = is_bool($value)
            || $value === 0
            || $value === 1
            || $value === '0'
            || $value === '1'
            || (is_string($value) && in_array(strtolower($value), ['true', 'false'], true));

        return $accepted ? null : "Field [{$fieldKey}] must be a boolean.";
    }

    private function validateDate(string $fieldKey, mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) === 1) {
            if (checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
                return null;
            }
        }

        return "Field [{$fieldKey}] must be a valid date (Y-m-d).";
    }

    private function validateDateTime(string $fieldKey, mixed $value): ?string
    {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?(Z|[+-]\d{2}:?\d{2})?$/';

        if (is_string($value) && preg_match($pattern, $value, $match) === 1) {
            $validDate = checkdate((int) $match[2], (int) $match[3], (int) $match[1]);
            $hour = (int) $match[4];
            $minute = (int) $match[5];
            $second = isset($match[6]) ? (int) $match[6] : 0;
            $validTime = $hour <= 23 && $minute <= 59 && $second <= 59;
            $validOffset = true;

            if (isset($match[8]) && $match[8] !== 'Z') {
                $offset = ltrim(str_replace(':', '', $match[8]), '+-');
                $offsetHours = (int) substr($offset, 0, 2);
                $offsetMinutes = (int) substr($offset, 2, 2);
                $validOffset = $offsetHours <= 14 && $offsetMinutes <= 59
                    && ($offsetHours < 14 || $offsetMinutes === 0);
            }

            if ($validDate && $validTime && $validOffset) {
                return null;
            }
        }

        return "Field [{$fieldKey}] must be a valid datetime.";
    }

    private function validateAttachment(string $fieldKey, mixed $value): ?string
    {
        if ($this->isPositiveId($value)) {
            return null;
        }

        if (is_array($value) && array_is_list($value) && $value !== []) {
            foreach ($value as $id) {
                if (! $this->isPositiveId($id)) {
                    return "Field [{$fieldKey}] must be an attachment id or list of attachment ids.";
                }
            }

            return null;
        }

        return "Field [{$fieldKey}] must be an attachment id or list of attachment ids.";
    }

    private function isPositiveId(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        if (! is_string($value) || preg_match('/^[1-9][0-9]{0,18}$/', $value) !== 1) {
            return false;
        }

        return strlen($value) < 19 || strcmp($value, '9223372036854775807') <= 0;
    }
}
