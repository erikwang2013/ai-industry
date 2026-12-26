<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use App\Models\OperationLog;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class OperationLogAppendOnlyTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_rejects_update_delete_and_truncate(): void
    {
        $log = OperationLog::create([
            'tenant_id' => 1,
            'actor_type' => 'human',
            'actor_id' => 7,
            'terminal' => 'pc',
            'action' => 'create',
            'object_type' => 'mold_project',
            'object_id' => '42',
            'after_json' => ['status' => 'draft'],
            'request_id' => 'req-1',
            'result' => 'success',
        ]);

        $this->assertSqlState('42501', fn () => DB::table('core.operation_log')
            ->where('id', $log->id)
            ->update(['action' => 'tampered']));

        $this->assertSqlState('42501', fn () => DB::table('core.operation_log')
            ->where('id', $log->id)
            ->delete());

        $this->assertSqlState('42501', fn () => DB::statement('truncate table core.'.SqlNaming::physicalTable('operation_log')));

        $row = DB::table('core.operation_log')->where('id', $log->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('create', $row->action);
    }

    public function test_model_refuses_update_and_delete(): void
    {
        $log = OperationLog::create([
            'tenant_id' => 1,
            'actor_type' => 'ai_agent',
            'terminal' => 'service',
            'action' => 'update',
            'object_type' => 'mold_project',
            'request_id' => 'req-2',
            'result' => 'success',
        ]);

        $log->action = 'tampered';

        try {
            $log->save();
            $this->fail('Expected append-only model save to throw.');
        } catch (LogicException $exception) {
            $this->assertSame('core.operation_log is append-only.', $exception->getMessage());
        }

        try {
            $log->delete();
            $this->fail('Expected append-only model delete to throw.');
        } catch (LogicException $exception) {
            $this->assertSame('core.operation_log is append-only.', $exception->getMessage());
        }

        $this->assertSame('update', DB::table('core.operation_log')->where('id', $log->id)->value('action'));
    }

    /**
     * Run a write inside a savepoint and assert its PostgreSQL SQLSTATE, keeping the test transaction usable.
     */
    private function assertSqlState(string $expected, Closure $write): void
    {
        try {
            DB::transaction(static function () use ($write): void {
                $write();
            });
        } catch (QueryException $exception) {
            $this->assertSame($expected, $exception->getCode(), $exception->getMessage());

            return;
        }

        $this->fail("Expected SQLSTATE {$expected}, but the statement succeeded.");
    }
}
