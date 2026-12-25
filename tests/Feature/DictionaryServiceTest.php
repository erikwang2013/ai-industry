<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditContext;
use App\Domain\Config\DictionaryException;
use App\Domain\Config\DictionaryService;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DictionaryServiceTest extends TestCase
{
    use RefreshDatabase;

    private DictionaryService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->app->make(DictionaryService::class);
    }

    public function test_list_items_sorts_and_filters_disabled(): void
    {
        $this->service->upsertItem(1, 'MOLD.project_status', 'designing', '设计中', ['sort' => 10]);
        $this->service->upsertItem(1, 'MOLD.project_status', 'purchasing', '采购中', ['sort' => 20]);
        $briefing = $this->service->upsertItem(1, 'MOLD.project_status', 'briefing', '简报', ['sort' => 10]);
        $this->service->upsertItem(1, 'MOLD.other', 'x', 'X', ['sort' => 1]);

        $this->assertSame('tenant_override', $briefing->source);
        $this->assertSame('enabled', $briefing->status);
        $this->assertSame(0, $briefing->referenced_count);

        $this->service->disableItem(1, 'MOLD.project_status', 'briefing');

        $enabled = $this->service->listItems(1, 'MOLD.project_status');
        $this->assertSame(['designing', 'purchasing'], array_map(static fn (DictionaryItem $item): string => $item->item_code, $enabled));

        $all = $this->service->listItems(1, 'MOLD.project_status', true);
        $this->assertSame(['briefing', 'designing', 'purchasing'], array_map(static fn (DictionaryItem $item): string => $item->item_code, $all));

        $this->assertSame([], $this->service->listItems(2, 'MOLD.project_status', true));
    }

    public function test_upsert_creates_then_updates_item_keeping_code_and_writing_audit(): void
    {
        $this->app->make(AuditContext::class)->setTenantId(999);

        $created = $this->service->upsertItem(1, 'MOLD.project_status', 'designing', '设计中', [
            'sort' => 2,
            'source' => 'pack',
            'packId' => 'MOLD',
        ]);
        $created->refresh();

        $this->assertSame('designing', $created->item_code);
        $this->assertSame('设计中', $created->item_label);
        $this->assertSame(2, $created->sort);
        $this->assertSame('enabled', $created->status);
        $this->assertSame('pack', $created->source);
        $this->assertSame('MOLD', $created->pack_id);

        $firstLog = OperationLog::query()->firstOrFail();
        $this->assertSame(1, $firstLog->tenant_id);
        $this->assertSame('MOLD', $firstLog->pack_id);
        $this->assertSame('dictionary.upsert', $firstLog->action);
        $this->assertSame('dictionary_item', $firstLog->object_type);
        $this->assertSame((string) $created->id, $firstLog->object_id);
        $this->assertNull($firstLog->before_json);
        $this->assertSame('designing', $firstLog->after_json['item_code']);
        $this->assertSame('pack', $firstLog->after_json['source']);

        $updated = $this->service->upsertItem(1, 'MOLD.project_status', 'designing', '设计进行中', [
            'sort' => 5,
            'status' => 'disabled',
        ]);
        $updated->refresh();

        $this->assertSame($created->id, $updated->id);
        $this->assertSame('designing', $updated->item_code);
        $this->assertSame('设计进行中', $updated->item_label);
        $this->assertSame(5, $updated->sort);
        $this->assertSame('disabled', $updated->status);
        $this->assertSame('pack', $updated->source);
        $this->assertSame('MOLD', $updated->pack_id);
        $this->assertSame(1, DictionaryItem::count());

        $secondLog = OperationLog::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame((string) $updated->id, $secondLog->object_id);
        $this->assertSame('设计中', $secondLog->before_json['item_label']);
        $this->assertSame('enabled', $secondLog->before_json['status']);
        $this->assertSame('设计进行中', $secondLog->after_json['item_label']);
        $this->assertSame('disabled', $secondLog->after_json['status']);
        $this->assertSame(2, OperationLog::count());
    }

    public function test_upsert_rejects_invalid_codes_labels_options_and_pack_source(): void
    {
        $cases = [
            ['', 'x', 'Label', []],
            ['bad dict', 'x', 'Label', []],
            [str_repeat('a', 65), 'x', 'Label', []],
            ['MOLD.x', '', 'Label', []],
            ['MOLD.x', 'bad code', 'Label', []],
            ['MOLD.x', '../evil', 'Label', []],
            ['MOLD.x', str_repeat('a', 65), 'Label', []],
            ['MOLD.x', 'code', '', []],
            ['MOLD.x', 'code', '   ', []],
            ['MOLD.x', 'code', str_repeat('a', 129), []],
            ['MOLD.x', 'code', 'Label', ['sort' => '1']],
            ['MOLD.x', 'code', 'Label', ['status' => 'active']],
            ['MOLD.x', 'code', 'Label', ['source' => 'custom']],
            ['MOLD.x', 'code', 'Label', ['packId' => 'bad pack']],
            ['MOLD.x', 'code', 'Label', ['unknown' => 1]],
            ['MOLD.x', 'code', 'Label', ['source' => 'pack']],
        ];

        foreach ($cases as $index => [$dictCode, $itemCode, $label, $options]) {
            try {
                $this->service->upsertItem(1, $dictCode, $itemCode, $label, $options);
                $this->fail("Expected invalid upsert case {$index} to be rejected.");
            } catch (DictionaryException $exception) {
                $this->assertSame(DictionaryException::INVALID, $exception->errorCode);
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, DictionaryItem::count());
        $this->assertSame(0, OperationLog::count());
    }

    public function test_base_and_pack_items_cannot_be_deleted_but_can_be_disabled(): void
    {
        $base = $this->service->upsertItem(1, 'BASE.item', 'a', 'A', ['source' => 'base']);
        $pack = $this->service->upsertItem(1, 'MOLD.item', 'b', 'B', ['source' => 'pack', 'packId' => 'MOLD']);
        $override = $this->service->upsertItem(1, 'MOLD.item', 'c', 'C');

        $this->assertNull($base->pack_id);

        foreach ([$base, $pack] as $item) {
            try {
                $this->service->deleteItem(1, $item->dict_code, $item->item_code);
                $this->fail("Expected {$item->item_code} delete to be rejected.");
            } catch (DictionaryException $exception) {
                $this->assertSame(DictionaryException::ITEM_PROTECTED, $exception->errorCode);
            }

            $this->assertNotNull(DictionaryItem::query()->find($item->id));
        }

        $disabled = $this->service->disableItem(1, 'BASE.item', 'a');
        $this->assertSame('disabled', $disabled->status);
        $this->assertNotNull(DictionaryItem::query()->find($base->id));

        $disableLog = OperationLog::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('dictionary.disable', $disableLog->action);
        $this->assertSame('enabled', $disableLog->before_json['status']);
        $this->assertSame('disabled', $disableLog->after_json['status']);

        $this->service->deleteItem(1, 'MOLD.item', 'c');
        $this->assertNull(DictionaryItem::query()->find($override->id));

        $deleteLog = OperationLog::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('dictionary.delete', $deleteLog->action);
        $this->assertSame('c', $deleteLog->before_json['item_code']);
        $this->assertNull($deleteLog->after_json);

        try {
            $this->service->deleteItem(1, 'MOLD.item', 'missing');
            $this->fail('Expected missing item delete to be rejected.');
        } catch (DictionaryException $exception) {
            $this->assertSame(DictionaryException::ITEM_NOT_FOUND, $exception->errorCode);
        }
    }

    public function test_referenced_item_cannot_be_deleted_but_can_be_disabled(): void
    {
        $item = $this->service->upsertItem(1, 'MOLD.project_status', 'designing', '设计中');
        $item->referenced_count = 5;
        $item->save();

        try {
            $this->service->deleteItem(1, 'MOLD.project_status', 'designing');
            $this->fail('Expected referenced item delete to be rejected.');
        } catch (DictionaryException $exception) {
            $this->assertSame(DictionaryException::ITEM_REFERENCED, $exception->errorCode);
        }

        $this->assertNotNull(DictionaryItem::query()->find($item->id));
        $this->assertSame(1, OperationLog::count());

        $disabled = $this->service->disableItem(1, 'MOLD.project_status', 'designing');
        $this->assertSame('disabled', $disabled->status);
        $this->assertSame(2, OperationLog::count());
    }

    public function test_writes_roll_back_when_audit_write_fails(): void
    {
        $context = $this->app->make(AuditContext::class);
        $context->setTerminal('bogus');

        try {
            $this->service->upsertItem(1, 'MOLD.project_status', 'designing', '设计中');
            $this->fail('Expected audit failure to propagate.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }

        $this->assertSame(0, DictionaryItem::count());
        $this->assertSame(0, OperationLog::count());

        $context->setTerminal('service');
        $item = $this->service->upsertItem(1, 'MOLD.project_status', 'designing', '设计中');

        $context->setTerminal('bogus');

        try {
            $this->service->disableItem(1, 'MOLD.project_status', 'designing');
            $this->fail('Expected audit failure to propagate.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }

        $this->assertSame('enabled', $item->fresh()?->status);
        $this->assertSame(1, OperationLog::count());
    }
}
