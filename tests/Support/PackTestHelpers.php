<?php

namespace Tests\Support;

trait PackTestHelpers
{
    /**
     * @return list<string>
     */
    protected function codeRange(string $prefix, int $from, int $to): array
    {
        $codes = [];
        for ($i = $from; $i <= $to; $i++) {
            $codes[] = $prefix.$i;
        }

        return $codes;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<string>  $refs
     */
    protected function collectRefs(array $node, array &$refs): void
    {
        if (isset($node['$ref'])) {
            $ref = $node['$ref'];
            $this->assertIsString($ref, '$ref must be a string.');
            $refs[] = $ref;
        }

        foreach ($node as $value) {
            if (is_array($value)) {
                $this->collectRefs($value, $refs);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function map(mixed $value, string $label): array
    {
        $this->assertIsArray($value, $label);

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function listOfMaps(mixed $value, string $label): array
    {
        $this->assertIsArray($value, $label);
        $this->assertTrue(array_is_list($value), $label);
        $out = [];

        foreach ($value as $index => $item) {
            $this->assertIsArray($item, "{$label}[{$index}]");
            /** @var array<string, mixed> $item */
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    protected function stringList(mixed $value, string $label): array
    {
        $this->assertIsArray($value, $label);
        $this->assertTrue(array_is_list($value), $label);
        $out = [];

        foreach ($value as $index => $item) {
            $this->assertIsString($item, "{$label}[{$index}]");
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, array<string, mixed>>
     */
    protected function byCode(array $items, string $label): array
    {
        $out = [];

        foreach ($items as $index => $item) {
            $code = $item['code'] ?? null;
            $this->assertIsString($code, "{$label}[{$index}].code");
            $this->assertArrayNotHasKey($code, $out, "Duplicate {$label} [{$code}].");
            $out[$code] = $item;
        }

        return $out;
    }
}
