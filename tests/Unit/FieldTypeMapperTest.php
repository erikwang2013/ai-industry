<?php

namespace Tests\Unit;

use App\Domain\Meta\FieldTypeMapper;
use InvalidArgumentException;
use Tests\Support\AssertThrows;
use Tests\TestCase;

require_once __DIR__.'/../Support/AppAutoload.php';

class FieldTypeMapperTest extends TestCase
{
    use AssertThrows;

    private FieldTypeMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mapper = new FieldTypeMapper;
    }

    public function test_maps_every_whitelisted_type_to_postgresql(): void
    {
        $cases = [
            [['type' => 'string'], 'varchar(128)'],
            [['type' => 'string', 'length' => 32], 'varchar(32)'],
            [['type' => 'string', 'length' => 4000], 'varchar(4000)'],
            [['type' => 'text'], 'text'],
            [['type' => 'integer'], 'integer'],
            [['type' => 'bigint'], 'bigint'],
            [['type' => 'decimal', 'precision' => 12, 'scale' => 2], 'numeric(12,2)'],
            [['type' => 'decimal', 'precision' => 38, 'scale' => 0], 'numeric(38,0)'],
            [['type' => 'boolean'], 'boolean'],
            [['type' => 'date'], 'date'],
            [['type' => 'datetime'], 'timestamptz'],
            [['type' => 'enum', 'dictionary' => 'MOLD.status'], 'varchar(32)'],
            [['type' => 'enum', 'values' => ['a', 'b']], 'varchar(32)'],
            [['type' => 'reference', 'ref' => 'sys_user'], 'bigint'],
            [['type' => 'attachment'], 'bigint'],
            [['type' => 'json'], 'jsonb'],
        ];

        foreach ($cases as [$field, $expected]) {
            $this->assertSame($expected, $this->mapper->sqlType($field), json_encode($field));
        }

        $this->assertSame('varchar(128)', $this->mapper->sqlType(['type' => 'string', 'length' => 128]));
    }

    public function test_computed_is_not_persisted_and_has_no_sql_type(): void
    {
        $field = ['type' => 'computed'];

        $this->assertFalse($this->mapper->isPersisted($field));
        $this->assertTrue($this->mapper->isPersisted(['type' => 'string']));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->mapper->sqlType($field));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->mapper->columnDefinition('total', $field));
    }

    public function test_column_definition_handles_defaults_nullability_and_enum_checks(): void
    {
        $this->assertSame(
            '"is_archived" boolean default false',
            $this->mapper->columnDefinition('is_archived', ['type' => 'boolean']),
        );
        $this->assertSame(
            '"is_active" boolean not null default false',
            $this->mapper->columnDefinition('is_active', ['type' => 'boolean', 'required' => true]),
        );
        $this->assertSame(
            '"name" varchar(64) not null',
            $this->mapper->columnDefinition('name', ['type' => 'string', 'length' => 64, 'required' => true]),
        );
        $this->assertSame(
            '"note" text',
            $this->mapper->columnDefinition('note', ['type' => 'text']),
        );
        $this->assertSame(
            '"status" varchar(32) not null',
            $this->mapper->columnDefinition('status', ['type' => 'enum', 'dictionary' => 'MOLD.status', 'required' => true]),
        );
        $this->assertSame(
            '"priority" varchar(32) check ("priority" in (\'low\', \'o\'\'neil\'))',
            $this->mapper->columnDefinition('priority', ['type' => 'enum', 'values' => ['low', "o'neil"]]),
        );
    }

    public function test_nullable_and_default_helpers(): void
    {
        $this->assertTrue($this->mapper->isNullable(['type' => 'string']));
        $this->assertTrue($this->mapper->isNullable(['type' => 'string', 'required' => false]));
        $this->assertFalse($this->mapper->isNullable(['type' => 'string', 'required' => true]));
        $this->assertSame('false', $this->mapper->defaultValue(['type' => 'boolean']));
        $this->assertNull($this->mapper->defaultValue(['type' => 'string']));
        $this->assertNull($this->mapper->defaultValue(['type' => 'integer']));
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->mapper->isNullable(['type' => 'string', 'required' => 'yes']),
        );
    }

    public function test_rejects_illegal_types_and_parameters(): void
    {
        $invalid = [
            [],
            ['type' => 'uuid'],
            ['type' => 123],
            ['type' => 'string', 'length' => 0],
            ['type' => 'string', 'length' => 4001],
            ['type' => 'string', 'length' => '32'],
            ['type' => 'decimal'],
            ['type' => 'decimal', 'precision' => 12],
            ['type' => 'decimal', 'scale' => 2],
            ['type' => 'decimal', 'precision' => 0, 'scale' => 0],
            ['type' => 'decimal', 'precision' => 39, 'scale' => 2],
            ['type' => 'decimal', 'precision' => 12, 'scale' => 13],
            ['type' => 'decimal', 'precision' => 12, 'scale' => -1],
            ['type' => 'decimal', 'precision' => 12.5, 'scale' => 2],
            ['type' => 'enum'],
            ['type' => 'enum', 'values' => []],
            ['type' => 'enum', 'values' => ['a', 'a']],
            ['type' => 'enum', 'values' => ['']],
            ['type' => 'enum', 'values' => ['a' => 'b']],
            ['type' => 'enum', 'values' => [str_repeat('a', 33)]],
            ['type' => 'enum', 'values' => ["bad\0value"]],
            ['type' => 'enum', 'values' => [123]],
            ['type' => 'enum', 'dictionary' => ''],
            ['type' => 'enum', 'dictionary' => 42],
        ];

        foreach ($invalid as $field) {
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => $this->mapper->columnDefinition('probe', $field),
            );
        }
    }
}
