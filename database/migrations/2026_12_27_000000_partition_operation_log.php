<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const COPY_COLUMNS = 'id, tenant_id, actor_type, actor_id, terminal, action, object_type, object_id, '
        .'before_json, after_json, request_id, pack_id, pack_version, related_approval_id, business_no, '
        .'result, reason, ip, created_at';

    public function up(): void
    {
        DB::transaction(function (): void {
            $table = $this->physical('operation_log');
            $newTable = $this->physical('operation_log_new');
            $oldQualified = $this->qualified($table);
            $newQualified = $this->qualified($newTable);
            $newPkey = $this->physical('operation_log_new_pkey');
            $finalPkey = $this->physical('operation_log_pkey');
            $actorCheck = $this->physical('operation_log_actor_type_check');
            $terminalCheck = $this->physical('operation_log_terminal_check');
            $resultCheck = $this->physical('operation_log_result_check');

            $relation = DB::selectOne(
                'select c.relkind from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace '
                .'where n.nspname = ? and c.relname = ?',
                ['core', $table]
            );

            if ($relation === null) {
                throw new RuntimeException("core.{$table} does not exist; run the base migrations first.");
            }

            if ($relation->relkind === 'p') {
                return;
            }

            if ($relation->relkind !== 'r') {
                throw new RuntimeException("core.{$table} has unsupported relkind [{$relation->relkind}].");
            }

            $bounds = DB::selectOne('select min(created_at) as min_at, max(created_at) as max_at from '.$oldQualified);
            [$firstMonth, $lastMonth] = $this->partitionMonths($bounds);

            DB::unprepared(sprintf(<<<'SQL'
                create table %s (
                    id bigint generated always as identity,
                    tenant_id bigint not null,
                    actor_type varchar(16) not null,
                    actor_id bigint,
                    terminal varchar(16) not null,
                    action varchar(64) not null,
                    object_type varchar(64) not null,
                    object_id varchar(64),
                    before_json jsonb,
                    after_json jsonb,
                    request_id varchar(64) not null,
                    pack_id varchar(32),
                    pack_version varchar(20),
                    related_approval_id bigint,
                    business_no varchar(64),
                    result varchar(16) not null,
                    reason varchar(255),
                    ip varchar(64),
                    created_at timestamptz not null default now(),
                    constraint %s primary key (id, created_at),
                    constraint %s check (actor_type in ('human', 'automation', 'ai_agent', 'system')),
                    constraint %s check (terminal in ('pc', 'h5', 'service', 'api')),
                    constraint %s check (result in ('success', 'denied', 'error'))
                ) partition by range (created_at)
            SQL, $newQualified, $this->q($newPkey), $this->q($actorCheck), $this->q($terminalCheck), $this->q($resultCheck)));

            for ($month = $firstMonth; $month->lessThanOrEqualTo($lastMonth); $month = $month->addMonthsNoOverflow(1)) {
                $name = $this->physical('operation_log_'.$month->format('Y_m'));
                DB::statement(sprintf(
                    'create table %s partition of %s for values from (%s) to (%s)',
                    $this->qualified($name),
                    $newQualified,
                    $this->boundLiteral($month),
                    $this->boundLiteral($month->addMonthsNoOverflow(1)),
                ));
            }

            DB::statement('create table '.$this->qualified($this->physical('operation_log_default')).' partition of '.$newQualified.' default');

            DB::statement(
                'insert into '.$newQualified.' ('.self::COPY_COLUMNS.') overriding system value '
                .'select '.self::COPY_COLUMNS.' from '.$oldQualified
            );

            DB::statement('drop table '.$oldQualified);
            DB::statement('alter table '.$newQualified.' rename to '.$this->q($table));
            DB::statement(
                'alter table '.$this->qualified($table).' rename constraint '.$this->q($newPkey).' to '.$this->q($finalPkey)
            );

            $this->renameIdentitySequence($table);
            DB::select(
                "select setval('core.".$table."_id_seq', coalesce((select max(id) from ".$this->qualified($table).'), 0) + 1, false)'
            );

            $this->createIndexesAndTriggers($table);
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $table = $this->physical('operation_log');
            $unpartitioned = $this->physical('operation_log_unpartitioned');
            $newQualified = $this->qualified($unpartitioned);
            $unpartitionedPkey = $this->physical('operation_log_unpartitioned_pkey');
            $finalPkey = $this->physical('operation_log_pkey');
            $actorCheck = $this->physical('operation_log_actor_type_check');
            $terminalCheck = $this->physical('operation_log_terminal_check');
            $resultCheck = $this->physical('operation_log_result_check');

            $relation = DB::selectOne(
                'select c.relkind from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace '
                .'where n.nspname = ? and c.relname = ?',
                ['core', $table]
            );

            if ($relation === null || $relation->relkind === 'r') {
                return;
            }

            if ($relation->relkind !== 'p') {
                throw new RuntimeException("core.{$table} has unsupported relkind [{$relation->relkind}].");
            }

            DB::unprepared(sprintf(<<<'SQL'
                create table %s (
                    id bigint generated always as identity,
                    tenant_id bigint not null,
                    actor_type varchar(16) not null,
                    actor_id bigint,
                    terminal varchar(16) not null,
                    action varchar(64) not null,
                    object_type varchar(64) not null,
                    object_id varchar(64),
                    before_json jsonb,
                    after_json jsonb,
                    request_id varchar(64) not null,
                    pack_id varchar(32),
                    pack_version varchar(20),
                    related_approval_id bigint,
                    business_no varchar(64),
                    result varchar(16) not null,
                    reason varchar(255),
                    ip varchar(64),
                    created_at timestamptz not null default now(),
                    constraint %s primary key (id),
                    constraint %s check (actor_type in ('human', 'automation', 'ai_agent', 'system')),
                    constraint %s check (terminal in ('pc', 'h5', 'service', 'api')),
                    constraint %s check (result in ('success', 'denied', 'error'))
                )
            SQL, $newQualified, $this->q($unpartitionedPkey), $this->q($actorCheck), $this->q($terminalCheck), $this->q($resultCheck)));

            DB::statement(
                'insert into '.$newQualified.' ('.self::COPY_COLUMNS.') overriding system value '
                .'select '.self::COPY_COLUMNS.' from '.$this->qualified($table)
            );

            DB::statement('drop table '.$this->qualified($table));
            DB::statement('alter table '.$newQualified.' rename to '.$this->q($table));
            DB::statement(
                'alter table '.$this->qualified($table).' rename constraint '.$this->q($unpartitionedPkey).' to '.$this->q($finalPkey)
            );

            $this->renameIdentitySequence($table);
            DB::select(
                "select setval('core.".$table."_id_seq', coalesce((select max(id) from ".$this->qualified($table).'), 0) + 1, false)'
            );

            $this->createIndexesAndTriggers($table);
        });
    }

    private function createIndexesAndTriggers(string $table): void
    {
        $qualified = $this->qualified($table);

        DB::unprepared(sprintf(<<<'SQL'
            create index idx_log_tenant_obj on %s (tenant_id, object_type, object_id, created_at);
            create index idx_log_req on %s (request_id);
            create index idx_log_tenant_time on %s (tenant_id, created_at);
            create trigger trg_operation_log_append_only
                before update or delete on %s
                for each row execute function core.operation_log_append_only();
            create trigger trg_operation_log_no_truncate
                before truncate on %s
                for each statement execute function core.operation_log_append_only();
        SQL, $qualified, $qualified, $qualified, $qualified, $qualified));
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function partitionMonths(?object $bounds): array
    {
        $currentMonth = CarbonImmutable::now('UTC')->startOfMonth();
        $firstMonth = $currentMonth;
        $lastMonth = $currentMonth->addMonthsNoOverflow(1);

        if ($bounds !== null && isset($bounds->min_at) && is_string($bounds->min_at)) {
            $minMonth = CarbonImmutable::parse($bounds->min_at, 'UTC')->startOfMonth();

            if ($minMonth->lessThan($firstMonth)) {
                $firstMonth = $minMonth;
            }
        }

        if ($bounds !== null && isset($bounds->max_at) && is_string($bounds->max_at)) {
            $maxMonth = CarbonImmutable::parse($bounds->max_at, 'UTC')->startOfMonth();

            if ($maxMonth->greaterThan($lastMonth)) {
                $lastMonth = $maxMonth;
            }
        }

        if ($firstMonth->diffInMonths($lastMonth) > 600) {
            throw new RuntimeException(
                'Existing operation_log rows span more than 600 months; refusing to create monthly partitions automatically.'
            );
        }

        return [$firstMonth, $lastMonth];
    }

    private function renameIdentitySequence(string $table): void
    {
        $qualified = $this->qualified($table);
        $row = DB::selectOne("select pg_get_serial_sequence(?, 'id') as seq", [$qualified]);
        $sequence = $row->seq ?? null;

        if (! is_string($sequence) || ! str_starts_with($sequence, 'core.')) {
            throw new RuntimeException("Unable to resolve the identity sequence for core.{$table}.");
        }

        $name = substr($sequence, strlen('core.'));
        $target = $table.'_id_seq';

        if (preg_match('/^[a-z][a-z0-9_]{1,62}$/', $name) !== 1) {
            throw new RuntimeException("Unexpected identity sequence name [{$sequence}] for core.{$table}.");
        }

        if ($name !== $target) {
            DB::statement('alter sequence core.'.$this->q($name).' rename to '.$this->q($target));
        }
    }

    private function physical(string $logical): string
    {
        return (string) DB::connection()->getTablePrefix().$logical;
    }

    private function qualified(string $physicalTable): string
    {
        return $this->q('core').'.'.$this->q($physicalTable);
    }

    private function boundLiteral(CarbonImmutable $month): string
    {
        return "'".$month->utc()->format('Y-m-d H:i:sP')."'";
    }

    private function q(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
};
