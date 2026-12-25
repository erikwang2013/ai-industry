<?php

namespace Tests\Unit;

use App\Domain\Audit\Redactor;
use Tests\TestCase;

class RedactorTest extends TestCase
{
    public function test_redacts_sensitive_keys_and_preserves_other_values(): void
    {
        $redactor = new Redactor;

        $redacted = $redactor->redact([
            'name' => 'Bob',
            'password' => 'p@ss',
            'profile' => [
                'email' => 'bob@example.com',
                'phone' => '13800138000',
                'mobile' => '13800138000',
                'city' => 'Shanghai',
            ],
            'items' => [
                ['token' => 'tok-1', 'qty' => 2],
            ],
            'token' => ['nested' => 'whole value replaced'],
            'count' => 3,
            'active' => true,
            'note' => null,
        ]);

        $this->assertSame([
            'name' => 'Bob',
            'password' => '[REDACTED]',
            'profile' => [
                'email' => '[REDACTED]',
                'phone' => '[REDACTED]',
                'mobile' => '[REDACTED]',
                'city' => 'Shanghai',
            ],
            'items' => [
                ['token' => '[REDACTED]', 'qty' => 2],
            ],
            'token' => '[REDACTED]',
            'count' => 3,
            'active' => true,
            'note' => null,
        ], $redacted);
    }

    public function test_matches_variant_key_spellings(): void
    {
        $redactor = new Redactor;

        $redacted = $redactor->redact([
            'apiKey' => 'k1',
            'API_KEY' => 'k2',
            'secret-key' => 's1',
            'secretKey' => 's2',
            'accessKeyId' => 'a1',
            'private_key' => 'p1',
            'Authorization' => 'Bearer x',
            'cookie' => 'sid=1',
            'card_no' => '6222',
            'idCard' => '1101',
            'password_confirmation' => 'same',
            'token_count' => 5,
            'plain' => 'keep',
        ]);

        $this->assertSame([
            'apiKey' => '[REDACTED]',
            'API_KEY' => '[REDACTED]',
            'secret-key' => '[REDACTED]',
            'secretKey' => '[REDACTED]',
            'accessKeyId' => '[REDACTED]',
            'private_key' => '[REDACTED]',
            'Authorization' => '[REDACTED]',
            'cookie' => '[REDACTED]',
            'card_no' => '[REDACTED]',
            'idCard' => '[REDACTED]',
            'password_confirmation' => '[REDACTED]',
            // Substring matching is intentionally conservative: "token" matches here.
            'token_count' => '[REDACTED]',
            'plain' => 'keep',
        ], $redacted);
    }

    public function test_redaction_keys_and_replacement_are_configurable(): void
    {
        config([
            'audit.redact_keys' => ['customer_ref'],
            'audit.redacted_value' => '***',
        ]);

        $redactor = new Redactor;

        $this->assertSame([
            'customer_ref' => '***',
            'password' => 'not-redacted-when-removed-from-config',
            'nested' => ['customerRef' => '***', 'ok' => true],
        ], $redactor->redact([
            'customer_ref' => 'C-1',
            'password' => 'not-redacted-when-removed-from-config',
            'nested' => ['customerRef' => 'C-2', 'ok' => true],
        ]));
    }

    public function test_empty_array_stays_empty(): void
    {
        $this->assertSame([], (new Redactor)->redact([]));
    }
}
