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
            $relation = DB::selectOne(<<<'SQL'
                select c.relkind
                from pg_class c
                join pg_namespace n on n.oid = c.relnamespace
                where n.nspname = 'core' and c.relname = 'operation_log'
            SQL);

            if ($relation === null) {
                throw new RuntimeException('core.operation_log does not exist; run the base migrations first.');
            }

            if ($relation->relkind === 'p') {
                return;
            }

            if ($relation->relkind !== 'r') {
                throw new RuntimeException("core.operation_log has unsupported relkind [{$relation->relkind}].");
            }

            $bounds = DB::selectOne('select min(created_at) as min_at, max(created_at) as max_at from core.operation_log');
            [$firstMonth, $lastMonth] = $this->partitionMonths($bounds);

            DB::unprepared(<<<'SQL'
                create table core.operation_log_new (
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
                    primary key (id, created_at),
                    constraint operation_log_actor_type_check check (actor_type in ('human', 'automation', 'ai_agent', 'system')),
                    constraint operation_log_terminal_check check (terminal in ('pc', 'h5', 'service', 'api')),
                    constraint operation_log_result_check check (result in ('success', 'denied', 'error'))
                ) partition by range (created_at);
            SQL);

            for ($month = $firstMonth; $month->lessThanOrEqualTo($lastMonth); $month = $month->addMonthsNoOverflow(1)) {
                $name = 'operation_log_'.$month->format('Y_m');
                DB::statement(sprintf(
                    'create table core.%s partition of core.operation_log_new for values from (%s) to (%s)',
                    $this->quoteIdent($name),
                    $this->boundLiteral($month),
                    $this->boundLiteral($month->addMonthsNoOverflow(1)),
                ));
            }

            DB::statement('create table core.operation_log_default partition of core.operation_log_new default');

            DB::statement(
                'insert into core.operation_log_new ('.self::COPY_COLUMNS.') overriding system value '
                .'select '.self::COPY_COLUMNS.' from core.operation_log'
            );

            DB::statement('drop table core.operation_log');
            DB::statement('alter table core.operation_log_new rename to operation_log');
            DB::statement('alter table core.operation_log rename constraint operation_log_new_pkey to operation_log_pkey');

            $this->renameIdentitySequence();
            DB::select("select setval('core.operation_log_id_seq', coalesce((select max(id) from core.operation_log), 0) + 1, false)");

            DB::unprepared(<<<'SQL'
                create index idx_log_tenant_obj on core.operation_log (tenant_id, object_type, object_id, created_at);
                create index idx_log_req on core.operation_log (request_id);
                create index idx_log_tenant_time on core.operation_log (tenant_id, created_at);
                create trigger trg_operation_log_append_only
                    before update or delete on core.operation_log
                    for each row execute function core.operation_log_append_only();
                create trigger trg_operation_log_no_truncate
                    before truncate on core.operation_log
                    for each statement execute function core.operation_log_append_only();
            SQL);
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $relation = DB::selectOne(<<<'SQL'
                select c.relkind
                from pg_class c
                join pg_namespace n on n.oid = c.relnamespace
                where n.nspname = 'core' and c.relname = 'operation_log'
            SQL);

            if ($relation === null || $relation->relkind === 'r') {
                return;
            }

            if ($relation->relkind !== 'p') {
                throw new RuntimeException("core.operation_log has unsupported relkind [{$relation->relkind}].");
            }

            DB::unprepared(<<<'SQL'
                create table core.operation_log_unpartitioned (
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
                    constraint operation_log_unpartitioned_pkey primary key (id),
                    constraint operation_log_actor_type_check check (actor_type in ('human', 'automation', 'ai_agent', 'system')),
                    constraint operation_log_terminal_check check (terminal in ('pc', 'h5', 'service', 'api')),
                    constraint operation_log_result_check check (result in ('success', 'denied', 'error'))
                );
            SQL);

            DB::statement(
                'insert into core.operation_log_unpartitioned ('.self::COPY_COLUMNS.') overriding system value '
                .'select '.self::COPY_COLUMNS.' from core.operation_log'
            );

            DB::statement('drop table core.operation_log');
            DB::statement('alter table core.operation_log_unpartitioned rename to operation_log');
            DB::statement(
                'alter table core.operation_log rename constraint operation_log_unpartitioned_pkey to operation_log_pkey'
            );

            $this->renameIdentitySequence();
            DB::select("select setval('core.operation_log_id_seq', coalesce((select max(id) from core.operation_log), 0) + 1, false)");

            DB::unprepared(<<<'SQL'
                create index idx_log_tenant_obj on core.operation_log (tenant_id, object_type, object_id, created_at);
                create index idx_log_req on core.operation_log (request_id);
                create index idx_log_tenant_time on core.operation_log (tenant_id, created_at);
                create trigger trg_operation_log_append_only
                    before update or delete on core.operation_log
                    for each row execute function core.operation_log_append_only();
                create trigger trg_operation_log_no_truncate
                    before truncate on core.operation_log
                    for each statement execute function core.operation_log_append_only();
            SQL);
        });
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
                'Existing core.operation_log rows span more than 600 months; refusing to create monthly partitions automatically.'
            );
        }

        return [$firstMonth, $lastMonth];
    }

    private function renameIdentitySequence(): void
    {
        $row = DB::selectOne("select pg_get_serial_sequence('core.operation_log', 'id') as seq");
        $sequence = $row->seq ?? null;

        if (! is_string($sequence) || ! str_starts_with($sequence, 'core.')) {
            throw new RuntimeException('Unable to resolve the identity sequence for core.operation_log.');
        }

        $name = substr($sequence, strlen('core.'));

        if (preg_match('/^[a-z][a-z0-9_]{1,62}$/', $name) !== 1) {
            throw new RuntimeException("Unexpected identity sequence name [{$sequence}] for core.operation_log.");
        }

        if ($name !== 'operation_log_id_seq') {
            DB::statement('alter sequence core.'.$this->quoteIdent($name).' rename to operation_log_id_seq');
        }
    }

    private function boundLiteral(CarbonImmutable $month): string
    {
        return "'".$month->utc()->format('Y-m-d H:i:sP')."'";
    }

    private function quoteIdent(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
};
