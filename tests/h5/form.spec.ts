import { describe, expect, it } from 'vitest';
import {
    buildSubmitValues,
    evaluateCondition,
    isFieldVisible,
    normalizeAttachmentValue,
    normalizeFormSchema,
    parseRules,
    phpRegexToJs,
    splitRuleString,
    validateForm,
    type FormField,
    type FormSchema,
} from '@h5/lib/form';

function field(key: string, patch: Partial<FormField> = {}): FormField {
    return {
        key,
        label: key,
        type: 'string',
        component: 'text',
        required: false,
        readonly: false,
        system: false,
        computed: false,
        rules: null,
        options: [],
        dictionary: null,
        values: null,
        visible_when: null,
        help: '',
        placeholder: '',
        ref: null,
        scope: null,
        length: null,
        precision: null,
        scale: null,
        unit: '',
        min: null,
        max: null,
        default: null,
        multiple: false,
        max_count: null,
        accept: null,
        ...patch,
    };
}

function schema(fields: FormField[], overrides: Partial<FormSchema> = {}): FormSchema {
    const map: Record<string, FormField> = {};
    for (const item of fields) map[item.key] = item;
    return {
        code: 'test_form',
        name: '测试表单',
        entity: 'test',
        title_field: null,
        mode: 'create',
        sections: [{ key: 'basic', title: '基本信息', fields: fields.map((f) => f.key), description: '' }],
        fields: map,
        fieldOrder: fields.map((f) => f.key),
        actions: [{ code: 'submit', label: '提交', type: 'submit' }],
        values: {},
        recordId: null,
        version: null,
        layout: null,
        submit_api: null,
        ...overrides,
    };
}

describe('normalizeFormSchema', () => {
    it('normalizes map fields, types, components, defaults and sections', () => {
        const result = normalizeFormSchema({
            code: 'leave',
            name: '请假申请',
            entity: 'leave_request',
            record_id: 12,
            version: 3,
            fields: {
                reason: { type: 'text', label: '请假事由', required: true, length: 500, rules: 'required|max:500' },
                days: { type: 'float', label: '天数', default: 1.5 },
                kind: { type: 'enum', values: ['annual', 'sick'], dictionary: 'leave_type' },
                ref_user: { type: 'reference', ref: 'user' },
                files: { type: 'attachment', max_count: 3 },
                status: { type: 'string', readonly: true },
                total: { type: 'computed' },
                note: { type: 'string', visible_when: { field: 'days', op: 'gt', value: 3 }, rules: [{ required: true }] },
            },
            sections: [{ key: 'main', title: '申请信息', fields: ['reason', { key: 'days' }] }],
            values: { reason: '年假' },
            actions: [{ code: 'save_draft', label: '暂存' }, { code: 'submit', label: '提交审批', type: 'submit' }],
        }, 'fallback');

        expect(result.code).toBe('leave');
        expect(result.name).toBe('请假申请');
        expect(result.entity).toBe('leave_request');
        expect(result.recordId).toBe(12);
        expect(result.version).toBe(3);
        expect(result.fields.days.type).toBe('decimal');
        expect(result.fields.days.component).toBe('number');
        expect(result.fields.kind.component).toBe('dictionary_select');
        expect(result.fields.reason.component).toBe('textarea');
        expect(result.fields.ref_user.component).toBe('remote_select');
        expect(result.fields.files.component).toBe('upload');
        expect(result.fields.total.component).toBe('computed');
        expect(result.fields.total.computed).toBe(true);
        expect(result.values.reason).toBe('年假');
        expect(result.values.days).toBe(1.5);
        expect(result.actions.map((a) => a.code)).toEqual(['save_draft', 'submit']);
        expect(result.sections[0].fields).toEqual(['reason', 'days']);
        expect(result.sections[1].title).toBe('其他');
        expect(result.sections[1].fields).toEqual(['kind', 'ref_user', 'files', 'status', 'total', 'note']);
        // Fields not in any section are appended by normalizeSections.
        expect(result.sections[0].title).toBe('申请信息');
    });

    it('prefers edit record values over form initial values', () => {
        const result = normalizeFormSchema({
            code: 'leave',
            fields: { title: { type: 'string' }, status: { type: 'string' } },
            initial_values: { title: '默认标题', status: 'draft' },
            record: { id: 8, version: 4, title: '已保存标题', status: 'approved' },
        });
        expect(result.recordId).toBe(8);
        expect(result.version).toBe(4);
        expect(result.values.title).toBe('已保存标题');
        expect(result.values.status).toBe('approved');
    });

    it('accepts array fields and defaults actions', () => {
        const result = normalizeFormSchema({
            fields: [
                { key: 'a', type: 'int', rules: 'required' },
                { name: 'b', type: 'date' },
            ],
        }, 'fallback_code');
        expect(result.code).toBe('fallback_code');
        expect(result.fieldOrder).toEqual(['a', 'b']);
        expect(result.fields.a.type).toBe('integer');
        expect(result.fields.b.component).toBe('date_picker');
        expect(result.actions).toEqual([{ code: 'submit', label: '提交', type: 'submit' }]);
        expect(result.sections).toHaveLength(1);
        expect(result.sections[0].fields).toEqual(['a', 'b']);
    });
});

describe('evaluateCondition', () => {
    const ctx = { amount: 5000, kind: 'annual', tags: ['a', 'b'], nested: { level: 2 } };

    it('supports scalar operators and numeric comparison', () => {
        expect(evaluateCondition(null, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'kind', op: 'eq', value: 'annual' }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'kind', op: 'ne', value: 'sick' }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'kind', op: 'in', value: ['annual', 'other'] }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'kind', op: 'not_in', value: ['sick'] }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'amount', op: 'gt', value: 1000 }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'amount', op: 'gte', value: 5000 }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'amount', op: 'lt', value: 5000 }, ctx)).toBe(false);
        expect(evaluateCondition({ field: 'amount', op: 'lte', value: '5000' }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'tags', op: 'contains', value: 'b' }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'kind', op: 'contains', value: 'nn' }, ctx)).toBe(true);
        expect(evaluateCondition({ field: '$nested.level', op: 'eq', value: 2 }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'missing', op: 'is_null' }, ctx)).toBe(true);
        expect(evaluateCondition({ field: 'kind', op: 'is_not_null' }, ctx)).toBe(true);
    });

    it('evaluates boolean composition', () => {
        expect(evaluateCondition({ all: [{ field: 'amount', op: 'gt', value: 100 }, { field: 'kind', op: 'eq', value: 'annual' }] }, ctx)).toBe(true);
        expect(evaluateCondition({ any: [{ field: 'amount', op: 'gt', value: 9000 }, { field: 'kind', op: 'eq', value: 'annual' }] }, ctx)).toBe(true);
        expect(evaluateCondition({ not: { field: 'kind', op: 'eq', value: 'sick' } }, ctx)).toBe(true);
        expect(evaluateCondition([{ field: 'amount', op: 'gt', value: 100 }, { field: 'kind', op: 'eq', value: 'sick' }], ctx)).toBe(false);
    });

    it('treats empty values as equal for eq', () => {
        expect(evaluateCondition({ field: 'x', op: 'eq', value: '' }, {})).toBe(true);
        expect(evaluateCondition({ field: 'x', op: 'eq', value: null }, { x: '' })).toBe(true);
        expect(evaluateCondition({ field: 'x', op: 'eq', value: 0 }, { x: '' })).toBe(false);
        expect(isFieldVisible({ visible_when: { field: 'kind', op: 'eq', value: 'sick' } }, ctx)).toBe(false);
    });
});

describe('rules parsing', () => {
    it('splits rule strings while keeping regex pipes intact', () => {
        expect(splitRuleString('required|max:100|regex:/^[A-Z]{2}\\|\\d+$/i|in:a,b')).toEqual([
            'required',
            'max:100',
            'regex:/^[A-Z]{2}\\|\\d+$/i',
            'in:a,b',
        ]);
    });

    it('normalizes array/object rule declarations', () => {
        expect(parseRules({ required: true, max: 50, min: [1, 2] })).toEqual([
            { name: 'required', params: [], raw: 'required' },
            { name: 'max', params: ['50'], raw: 'max:50' },
            { name: 'min', params: ['1', '2'], raw: 'min:1,2' },
        ]);
        expect(parseRules(['required', 'regex:/^a:b$/'])[1].params).toEqual(['/^a:b$/']);
        expect(parseRules(null)).toEqual([]);
    });

    it('converts PHP style regexes to JS RegExp and drops unsupported flags', () => {
        const regex = phpRegexToJs('/^abc$/i');
        expect(regex?.test('ABC')).toBe(true);
        expect(phpRegexToJs('#^x#u')?.test('x')).toBe(true);
        expect(phpRegexToJs('/[/')).toBeNull();
    });
});

describe('validateForm', () => {
    it('validates required, type formats and bounds', () => {
        const form = schema([
            field('name', { required: true, type: 'string', length: 5 }),
            field('age', { type: 'integer', rules: 'min:18|max:60' }),
            field('price', { type: 'decimal', precision: 6, scale: 2 }),
            field('agree', { type: 'boolean' }),
            field('day', { type: 'date' }),
            field('at', { type: 'datetime' }),
            field('user', { type: 'reference' }),
            field('files', { type: 'attachment', max_count: 2, required: true }),
            field('kind', { type: 'enum', values: ['a', 'b'] }),
            field('code', { rules: 'regex:/^[A-Z]{2}-\\d+$/' }),
        ]);

        const errors = validateForm(form, {
            name: '   ',
            age: '17',
            price: '12345.678',
            agree: 'maybe',
            day: '2026-02-30',
            at: '2026-01-01 25:00',
            user: 'abc',
            files: [],
            kind: 'c',
            code: 'x1',
        });

        expect(errors.name).toEqual(['请填写name']);
        expect(errors.age?.[0]).toContain('最少为 18');
        expect(errors.price?.[0]).toContain('4 位整数、2 位小数');
        expect(errors.agree?.[0]).toContain('必须为是/否');
        expect(errors.day?.[0]).toContain('YYYY-MM-DD');
        expect(errors.at?.[0]).toContain('时间格式不正确');
        expect(errors.user?.[0]).toContain('请选择有效的user');
        expect(errors.files?.[0]).toContain('请上传files');
        expect(errors.kind?.[0]).toContain('不在可选范围内');
        expect(errors.code?.[0]).toContain('格式不正确');

        const valid = validateForm(form, {
            name: '张三',
            age: 30,
            price: '1234.56',
            agree: true,
            day: '2026-02-28',
            at: '2026-02-28T09:30:00+08:00',
            user: 12,
            files: [5, 6],
            kind: 'a',
            code: 'AB-12',
        });
        expect(valid).toEqual({});
    });

    it('skips invisible, readonly, system and computed fields', () => {
        const form = schema([
            field('kind', { type: 'enum', values: ['personal', 'company'] }),
            field('tax_no', { required: true, visible_when: { field: 'kind', op: 'eq', value: 'company' } }),
            field('system_note', { required: true, system: true }),
            field('ro', { required: true, readonly: true }),
            field('calc', { required: true, computed: true }),
        ]);

        expect(validateForm(form, { kind: 'personal' })).toEqual({});
        const companyErrors = validateForm(form, { kind: 'company' });
        expect(companyErrors.tax_no).toEqual(['请填写tax_no']);
    });

    it('enforces cross-field rules', () => {
        const form = schema([
            field('start', { type: 'date', rules: 'required|date_order:start,end' }),
            field('end', { type: 'date' }),
            field('plan_start', { type: 'date' }),
            field('plan_finish', { type: 'date', rules: { plan_finish_gte_plan_start: true } }),
            field('a', { rules: 'required_fields:b' }),
            field('b', { required: true }),
            field('check', { rules: 'required|has_attachment' }),
        ]);

        const errors = validateForm(form, {
            start: '2026-05-10',
            end: '2026-05-01',
            plan_start: '2026-06-01',
            plan_finish: '2026-05-20',
            b: '',
        });

        expect(errors.start?.[0]).toContain('不能早于');
        expect(errors.plan_finish?.[0]).toContain('计划完成时间不能早于计划开始时间');
        expect(errors.b).toEqual(['请填写b']);
        expect(errors.check?.[0]).toContain('请填写check');
    });

    it('validates attachment arrays and string length in characters', () => {
        const form = schema([
            field('files', { type: 'attachment', max_count: 2 }),
            field('nick', { type: 'string', length: 3 }),
            field('big', { type: 'integer', rules: 'max:10' }),
            field('choices', { rules: 'in:x,y' }),
        ]);
        const errors = validateForm(form, { files: [1, 2, 3], nick: '一二三四', big: '11', choices: 'z' });
        expect(errors.files?.[0]).toContain('最多上传 2 个文件');
        expect(errors.nick?.[0]).toContain('不能超过 3 个字符');
        expect(errors.big?.[0]).toContain('最多为 10');
        expect(errors.choices?.[0]).toContain('必须为：x、y');
    });
});

describe('buildSubmitValues / normalizeAttachmentValue', () => {
    it('normalizes attachment values to positive integer ids', () => {
        expect(normalizeAttachmentValue('5')).toEqual([5]);
        expect(normalizeAttachmentValue(['5', 0, 'x', -1, 7])).toEqual([5, 7]);
        expect(normalizeAttachmentValue(null)).toEqual([]);
    });

    it('coerces values and drops hidden/readonly/system/computed fields', () => {
        const form = schema([
            field('qty', { type: 'integer' }),
            field('amount', { type: 'decimal' }),
            field('big_no', { type: 'bigint' }),
            field('ref_id', { type: 'reference' }),
            field('flag', { type: 'boolean' }),
            field('files', { type: 'attachment' }),
            field('ro', { readonly: true }),
            field('hidden', { visible_when: { field: 'flag', op: 'eq', value: false } }),
            field('skipped_num', { type: 'integer' }),
        ]);

        const payload = buildSubmitValues(form, {
            qty: '3',
            amount: '12.50',
            big_no: '123456789012345678',
            ref_id: '42',
            flag: 'true',
            files: ['9'],
            ro: 'x',
            hidden: 'secret',
            skipped_num: '',
        });

        expect(payload).toEqual({
            qty: 3,
            // decimal/bigint stay strings so precision is preserved past 2^53.
            amount: '12.50',
            big_no: '123456789012345678',
            ref_id: 42,
            flag: true,
            files: 9,
            skipped_num: null,
        });
    });
});
