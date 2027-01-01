<?php

namespace Tests\Unit;

use App\Domain\Flow\GuardEvaluator;
use App\Domain\Flow\GuardResult;
use Tests\TestCase;

class GuardEvaluatorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return [
            'record' => [
                'status' => 'in_progress',
                'amount' => 150,
                'plan_start' => '2026-01-01',
                'plan_finish' => '2026-02-01',
                'due_date' => '2026-03-01',
                'closed_at' => null,
                'note' => 'hello world',
                'production_mode' => 'internal',
                'version' => '2',
            ],
            'current_user' => ['id' => 7, 'roles' => ['R8', 'R9']],
            'guards' => [
                'all_children_completed' => true,
                'kit_complete' => false,
            ],
        ];
    }

    public function test_comparisons_logic_parens_in_and_null_forms(): void
    {
        $evaluator = new GuardEvaluator;
        $ctx = $this->context();

        $this->assertTrue($evaluator->evaluate("status == 'in_progress' and amount >= 150", $ctx));
        $this->assertFalse($evaluator->evaluate('amount != 150 or due_date is null', $ctx));
        $this->assertTrue($evaluator->evaluate('closed_at is null and due_date is not null', $ctx));
        $this->assertTrue($evaluator->evaluate("status in ('designing', 'in_progress')", $ctx));
        $this->assertTrue($evaluator->evaluate("status in ['designing', 'in_progress']", $ctx));
        $this->assertTrue($evaluator->evaluate("status not in ('cancelled', 'paused')", $ctx));
        $this->assertFalse($evaluator->evaluate("status in ('cancelled')", $ctx));
        $this->assertTrue($evaluator->evaluate('plan_finish >= plan_start and plan_start <= plan_finish', $ctx));
        $this->assertTrue($evaluator->evaluate('plan_finish > plan_start', $ctx));
        $this->assertFalse($evaluator->evaluate('amount < 100 or (status == \'paused\' and amount > 999)', $ctx));
        $this->assertTrue($evaluator->evaluate('not (amount < 100)', $ctx));
        $this->assertTrue($evaluator->evaluate('version >= 2 and version == 2', $ctx));
        $this->assertTrue($evaluator->evaluate("record.status == 'in_progress'", $ctx));
        $this->assertFalse($evaluator->evaluate('closed_at != null', $ctx));
        $this->assertTrue($evaluator->evaluate("note contains 'world'", $ctx));
        $this->assertFalse($evaluator->evaluate("note contains 'mars'", $ctx));
    }

    public function test_user_context_and_named_guards(): void
    {
        $evaluator = new GuardEvaluator;
        $ctx = $this->context();

        $this->assertTrue($evaluator->evaluate("current_user.roles contains 'R8'", $ctx));
        $this->assertFalse($evaluator->evaluate("current_user.roles contains 'R1'", $ctx));
        $this->assertTrue($evaluator->evaluate('all_children_completed and not kit_complete', $ctx));
        $this->assertFalse($evaluator->evaluate('kit_complete', $ctx));
        $this->assertTrue($evaluator->evaluate('not_frozen', ['record' => ['is_frozen' => false]]));
        $this->assertFalse($evaluator->evaluate('not_frozen', ['record' => ['is_frozen' => true]]));

        $withCallback = $ctx;
        $withCallback['guards']['kit_complete'] = fn (array $c): bool => true;
        $this->assertTrue($evaluator->evaluate('kit_complete', $withCallback));

        $withResolver = $ctx;
        $withResolver['guard_resolver'] = fn (string $name): ?bool => $name === 'approval_approved' ? true : null;
        $this->assertTrue($evaluator->evaluate('approval_approved', $withResolver));

        $injected = new GuardEvaluator(fn (string $name): ?GuardResult => $name === 'kit_complete'
            ? GuardResult::allow()
            : null);
        $this->assertTrue($injected->evaluate('kit_complete', ['record' => []]));
    }

    public function test_unevaluable_guards_and_malformed_or_unsafe_expressions_fail_closed(): void
    {
        $evaluator = new GuardEvaluator;
        $ctx = $this->context();

        $unknown = $evaluator->check('ghost_guard', $ctx);
        $this->assertFalse($unknown->allowed);
        $this->assertNotNull($unknown->reason);
        $this->assertStringContainsString('ghost_guard', $unknown->reason);

        $unevaluable = $evaluator->check('kit_complete', ['record' => []]);
        $this->assertFalse($unevaluable->allowed);
        $this->assertStringContainsString('kit_complete', (string) $unevaluable->reason);

        $denied = $evaluator->check('all_children_completed and missing_field == 1', $ctx);
        $this->assertFalse($denied->allowed);
        $this->assertStringContainsString('missing_field', (string) $denied->reason);

        foreach ([
            '1; DROP TABLE x',
            'sleep(1)',
            'amount > 0 OR 1=1 --',
            "status == 'x' /* comment */",
            'unknown_field == 1',
            "status == 'in_progress",
            'status in ()',
            '!(amount > 0)',
            'amount',
            '',
        ] as $expression) {
            $result = $evaluator->check($expression, $ctx);
            $this->assertFalse($result->allowed, "Expression should be denied: {$expression}");
            $this->assertNotNull($result->reason);
        }
    }

    public function test_not_in_handles_null_like_inequality_and_parser_limits_nesting_depth(): void
    {
        $evaluator = new GuardEvaluator;
        $ctx = $this->context();

        // closed_at is null: `!=` and `not in` agree for null values.
        $this->assertTrue($evaluator->evaluate("closed_at != 'x'", $ctx));
        $this->assertTrue($evaluator->evaluate("closed_at not in ('a', 'b')", $ctx));
        $this->assertFalse($evaluator->evaluate("closed_at in ('a', 'b')", $ctx));

        $deep = str_repeat('(', 80).'amount > 0'.str_repeat(')', 80);
        $result = $evaluator->check($deep, $ctx);
        $this->assertFalse($result->allowed);
        $this->assertStringContainsString('depth', (string) $result->reason);

        $shallow = str_repeat('(', 10).'amount > 0'.str_repeat(')', 10);
        $this->assertTrue($evaluator->evaluate($shallow, $ctx));
    }
}
