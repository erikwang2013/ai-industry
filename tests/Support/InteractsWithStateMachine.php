<?php

namespace Tests\Support;

use App\Domain\Flow\StateMachine;
use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\EntityDefinition;
use App\Domain\Tenancy\EntityRegistry;
use App\Domain\Tenancy\SchemaManager;
use App\Models\ApprovalRecord;
use App\Models\PackInstalledDefinition;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

trait InteractsWithStateMachine
{
    use RefreshDatabase;

    private const TENANT_ID = 9711;

    private const OTHER_TENANT_ID = 9712;

    private StateMachine $machine;

    private SchemaManager $manager;

    private EntityRegistry $registry;

    private string $schema;

    private SysUser $user;

    private PackInstalledDefinition $definition;

    /**
     * @var list<string>
     */
    private array $schemas = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = $this->app->make(SchemaManager::class);
        $this->registry = $this->app->make(EntityRegistry::class);
        $this->machine = $this->app->make(StateMachine::class);

        $this->schema = $this->manager->createTenantSchema(self::TENANT_ID);
        $this->schemas[] = $this->schema;
        $this->createProjectTable();

        $this->registry->register(new EntityDefinition(
            'mold_project',
            'mold_project',
            ['mold_no', 'name', 'status', 'amount', 'production_mode', 'due_date', 'plan_start', 'plan_finish', 'assembly_confirmed_at', 'is_frozen', 'unfreeze_record'],
            'id',
            ['mold_no'],
        ));

        $this->user = SysUser::create([
            'tenant_id' => self::TENANT_ID,
            'username' => 'state_'.Str::lower(Str::random(8)),
            'name' => 'State Tester',
            'password_hash' => 'x',
            'must_change_password' => false,
            'status' => 'active',
        ]);

        $this->definition = $this->installStateDefinition('mold_project', $this->stateBody());
    }

    protected function tearDown(): void
    {
        foreach ($this->schemas as $schema) {
            try {
                DB::statement('drop schema if exists '.SqlNaming::quote($schema).' cascade');
            } catch (Throwable) {
                // The test transaction rollback may already have removed it.
            }
        }

        $this->schemas = [];

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function stateBody(): array
    {
        return [
            'main_entity' => 'mold_project',
            'status_field' => 'status',
            'states' => [
                ['code' => 'designing', 'allows_edit' => true],
                ['code' => 'in_progress', 'allows_edit' => true],
                ['code' => 'pending_approval', 'sensitive' => true],
                ['code' => 'paused', 'is_exception' => true],
                ['code' => 'completed', 'is_terminal' => true],
                ['code' => 'cancelled', 'is_terminal' => true, 'is_exception' => true, 'sensitive' => true],
            ],
            'transitions' => [
                ['code' => 'start_progress', 'from' => ['designing'], 'to' => 'in_progress', 'guard' => 'not_frozen'],
                ['code' => 'submit_approval', 'from' => ['in_progress'], 'to' => 'pending_approval', 'requires_approval' => true],
                ['code' => 'approve', 'from' => ['pending_approval'], 'to' => 'in_progress', 'requires_approval' => true],
                ['code' => 'complete', 'from' => ['in_progress'], 'to' => 'completed', 'guard' => 'all_children_completed'],
                [
                    'code' => 'pause',
                    'from' => ['in_progress'],
                    'to' => 'paused',
                    'guard' => "amount >= 100 and (production_mode in ('internal', 'outsourced') or current_user.roles contains 'R8')",
                ],
                ['code' => 'resume', 'from' => ['paused'], 'to' => 'in_progress'],
                ['code' => 'cancel', 'from' => ['*'], 'to' => 'cancelled', 'requires_approval' => true],
                ['code' => 'reopen', 'from' => ['completed'], 'to' => 'designing', 'guard' => 'is_frozen == true'],
                ['code' => 'sneaky_cancel', 'from' => ['*'], 'to' => 'cancelled'],
                ['code' => 'race', 'from' => ['designing'], 'to' => 'in_progress', 'guard' => 'race_guard'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function installStateDefinition(
        string $code,
        array $body,
        string $packId = 'MOLD',
        string $version = '1.0.0',
    ): PackInstalledDefinition {
        return PackInstalledDefinition::create([
            'tenant_id' => self::TENANT_ID,
            'pack_id' => $packId,
            'pack_version' => $version,
            'def_type' => 'state',
            'code' => $code,
            'body_json' => $body,
            'checksum' => hash('sha256', (string) json_encode($body)),
        ]);
    }

    private function createProjectTable(): void
    {
        $table = SqlNaming::quote($this->schema).'.'.SqlNaming::quote(SqlNaming::physicalTable('mold_project'));

        DB::statement(
            'create table '.$table.' (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                mold_no varchar(32) not null,
                name varchar(64) not null,
                status varchar(32) not null default \'designing\',
                amount numeric(12,2),
                production_mode varchar(32),
                due_date date,
                plan_start date,
                plan_finish date,
                assembly_confirmed_at timestamptz,
                is_frozen boolean not null default false,
                unfreeze_record text,
                record_status varchar(16) not null default \'active\',
                version integer not null default 1,
                created_at timestamptz not null default now(),
                created_by bigint,
                updated_at timestamptz,
                updated_by bigint
            )'
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function seedProject(array $overrides = []): int
    {
        return DB::table($this->table())->insertGetId(array_merge([
            'tenant_id' => self::TENANT_ID,
            'mold_no' => 'M-'.Str::lower(Str::random(8)),
            'name' => 'Original',
            'status' => 'designing',
            'amount' => 200,
            'production_mode' => 'internal',
            'due_date' => '2026-12-31',
            'plan_start' => '2026-12-01',
            'plan_finish' => '2026-12-20',
            'is_frozen' => false,
        ], $overrides));
    }

    private function createApprovalRecord(int $businessId, ?int $storedBusinessId = null): ApprovalRecord
    {
        return ApprovalRecord::create([
            'tenant_id' => self::TENANT_ID,
            'business_type' => 'mold_project',
            'business_id' => $storedBusinessId ?? $businessId,
            'step_no' => 1,
            'approver_id' => (int) $this->user->id,
            'action' => 'approve',
            'request_id' => Str::uuid()->toString(),
            'acted_at' => now(),
        ]);
    }

    private function table(): string
    {
        return $this->schema.'.mold_project';
    }
}
