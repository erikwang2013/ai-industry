<?php

namespace Tests\Unit;

use App\Domain\Agent\JsonSchemaValidator;
use PHPUnit\Framework\TestCase;

class JsonSchemaValidatorTest extends TestCase
{
    public function test_validate_reports_paths_for_types_required_and_constraints(): void
    {
        $validator = new JsonSchemaValidator;
        $schema = [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'minLength' => 2],
                'score' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10],
                'risk' => ['type' => 'string', 'enum' => ['low', 'high']],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
                'date' => ['type' => 'string', 'format' => 'date'],
            ],
            'required' => ['summary', 'score'],
            'additionalProperties' => false,
        ];

        $errors = $validator->validate([
            'summary' => 'x',
            'score' => 11,
            'risk' => 'medium',
            'tags' => [1],
            'date' => '2026-02-30',
            'extra' => true,
        ], $schema);

        $byPath = [];
        foreach ($errors as $error) {
            $byPath[$error['path']] = $error['message'];
        }
        $this->assertSame('must be at least 2 characters', $byPath['$.summary'] ?? null);
        $this->assertSame('must be <= 10', $byPath['$.score'] ?? null);
        $this->assertSame('must be one of the allowed enum values', $byPath['$.risk'] ?? null);
        $this->assertSame('must be of type string', $byPath['$.tags[0]'] ?? null);
        $this->assertSame('must be a valid date', $byPath['$.date'] ?? null);
        $this->assertSame('is not allowed by the schema', $byPath['$.extra'] ?? null);

        $missing = $validator->validate([], $schema);
        $missingPaths = array_column($missing, 'path');
        $this->assertContains('$.summary', $missingPaths);
        $this->assertContains('$.score', $missingPaths);

        $emptyRequired = $validator->validate([], [
            'type' => 'object',
            'properties' => ['summary' => ['type' => 'string']],
            'required' => ['summary'],
        ]);
        $this->assertCount(1, $emptyRequired);
        $this->assertSame('$.summary', $emptyRequired[0]['path']);
        $this->assertSame('is required', $emptyRequired[0]['message']);
    }

    public function test_validate_schema_rejects_unknown_keywords_and_bad_types(): void
    {
        $validator = new JsonSchemaValidator;

        $this->assertSame([], $validator->validateSchema([
            'type' => 'object',
            'properties' => ['summary' => ['type' => 'string']],
            'required' => ['summary'],
        ]));

        $errors = $validator->validateSchema([
            'type' => ['object', 'bogus'],
            'properties' => ['summary' => ['type' => 'string', 'wat' => 1]],
            'required' => 'summary',
            'items' => ['type' => 'string'],
        ]);

        $joined = implode("\n", $errors);
        $this->assertStringContainsString('$.type: unsupported type', $joined);
        $this->assertStringContainsString('$.properties.summary: unsupported schema keyword [wat]', $joined);
        $this->assertStringContainsString('$.required: must be a list of property names', $joined);
    }
}
