import { t } from './i18n';
/**
 * Dynamic form logic mirroring the backend FormSchema/FormValidator contract:
 * rule parsing, visible_when evaluation, client-side validation (hints only —
 * the server remains authoritative) and submit payload building.
 */

export interface FieldOption {
    code: string;
    label: string;
    disabled?: boolean;
}

export interface FormField {
    key: string;
    label: string;
    type: string;
    component: string;
    required: boolean;
    readonly: boolean;
    system: boolean;
    computed: boolean;
    rules: unknown;
    options: FieldOption[];
    dictionary: string | null;
    values: string[] | null;
    visible_when: unknown;
    help: string;
    placeholder: string;
    ref: string | null;
    scope: string | null;
    length: number | null;
    precision: number | null;
    scale: number | null;
    unit: string;
    min: number | null;
    max: number | null;
    default: unknown;
    multiple: boolean;
    max_count: number | null;
    accept: string[] | null;
}

export interface FormAction {
    code: string;
    label: string;
    type: string;
}

export interface FormSection {
    key: string;
    title: string;
    fields: string[];
    description: string;
}

export interface FormSchema {
    code: string;
    name: string;
    entity: string;
    title_field: string | null;
    mode: string;
    sections: FormSection[];
    fields: Record<string, FormField>;
    fieldOrder: string[];
    actions: FormAction[];
    values: Record<string, unknown>;
    recordId: number | null;
    version: number | null;
    layout: { columns?: number; type?: string } | null;
    submit_api: string | null;
}

export interface ParsedRule {
    name: string;
    params: string[];
    raw: string;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function asString(value: unknown, fallback = ''): string {
    return typeof value === 'string' && value !== '' ? value : fallback;
}

function asNumber(value: unknown): number | null {
    if (typeof value === 'number' && Number.isFinite(value)) return value;
    if (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value))) return Number(value);
    return null;
}

export function isBlank(value: unknown): boolean {
    if (value === null || value === undefined) return true;
    if (typeof value === 'string') return value.trim() === '';
    if (Array.isArray(value)) return value.length === 0;
    return false;
}

/* ------------------------------- visible_when ------------------------------ */

const CONDITION_OPS = ['eq', '=', 'ne', '!=', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'contains', 'is_null', 'null', 'is_not_null', 'not_null'];

function isConditionObject(value: unknown): value is Record<string, unknown> {
    if (!isRecord(value)) return false;
    if ('all' in value || 'and' in value || 'any' in value || 'or' in value || 'not' in value) return true;
    return typeof value.field === 'string' || typeof value.field === 'string' && typeof value.op === 'string';
}

function resolvePath(path: string, context: Record<string, unknown>): unknown {
    let key = path;
    if (key.startsWith('$')) key = key.slice(1).replace(/^\./, '');
    let current: unknown = context;
    for (const segment of key.split('.')) {
        if (isRecord(current) && segment in current) {
            current = current[segment];
        } else if (Array.isArray(current) && /^\d+$/.test(segment)) {
            current = current[Number(segment)];
        } else {
            return null;
        }
    }
    return current;
}

function conditionEquals(left: unknown, right: unknown): boolean {
    const nullish = (v: unknown) => v === null || v === undefined || v === '';
    if (nullish(left) || nullish(right)) return nullish(left) && nullish(right);
    if (typeof left === 'boolean' || typeof right === 'boolean') return Boolean(left) === Boolean(right);
    if (isRecord(left) || Array.isArray(left) || isRecord(right) || Array.isArray(right)) {
        return JSON.stringify(left) === JSON.stringify(right);
    }
    if (left !== '' && right !== '' && !Number.isNaN(Number(left)) && !Number.isNaN(Number(right))) {
        return Number(left) === Number(right);
    }
    return String(left) === String(right);
}

function compare(left: unknown, right: unknown): number | null {
    const l = Number(left);
    const r = Number(right);
    if (!Number.isNaN(l) && !Number.isNaN(r) && left !== null && right !== null && left !== '' && right !== '') {
        return l === r ? 0 : l < r ? -1 : 1;
    }
    if (typeof left === 'string' && typeof right === 'string') {
        return left === right ? 0 : left < right ? -1 : 1;
    }
    return null;
}

export function evaluateCondition(condition: unknown, context: Record<string, unknown>): boolean {
    if (condition === null || condition === undefined || condition === '') return true;
    if (!isRecord(condition) && !Array.isArray(condition)) return true;

    if (Array.isArray(condition)) {
        return condition.every((item) => evaluateCondition(item, context));
    }

    const obj = condition as Record<string, unknown>;
    if ('all' in obj || 'and' in obj) {
        const items = (obj.all ?? obj.and) as unknown[];
        return Array.isArray(items) && items.every((item) => evaluateCondition(item, context));
    }
    if ('any' in obj || 'or' in obj) {
        const items = (obj.any ?? obj.or) as unknown[];
        return Array.isArray(items) && items.some((item) => evaluateCondition(item, context));
    }
    if ('not' in obj) {
        return !evaluateCondition(obj.not, context);
    }

    const field = obj.field;
    if (typeof field !== 'string' || field === '') return true;
    const rawOp = obj.op ?? obj.operator ?? 'eq';
    const op = typeof rawOp === 'string' ? rawOp.toLowerCase() : 'eq';
    if (!CONDITION_OPS.includes(op)) return true;
    const expected = obj.value;
    const actual = resolvePath(field, context);

    switch (op) {
        case 'eq':
        case '=':
            return conditionEquals(actual, expected);
        case 'ne':
        case '!=':
            return !conditionEquals(actual, expected);
        case 'in':
            return Array.isArray(expected) && expected.some((item) => conditionEquals(actual, item));
        case 'not_in':
            return !(Array.isArray(expected) && expected.some((item) => conditionEquals(actual, item)));
        case 'gt': {
            const cmp = compare(actual, expected);
            return cmp !== null && cmp > 0;
        }
        case 'gte': {
            const cmp = compare(actual, expected);
            return cmp !== null && cmp >= 0;
        }
        case 'lt': {
            const cmp = compare(actual, expected);
            return cmp !== null && cmp < 0;
        }
        case 'lte': {
            const cmp = compare(actual, expected);
            return cmp !== null && cmp <= 0;
        }
        case 'contains':
            if (Array.isArray(actual)) return actual.some((item) => conditionEquals(item, expected));
            return typeof actual === 'string' && typeof expected === 'string' && actual.includes(expected);
        case 'is_null':
        case 'null':
            return typeof expected === 'boolean'
                ? (actual === null || actual === undefined || actual === '') === expected
                : actual === null || actual === undefined || actual === '';
        case 'is_not_null':
        case 'not_null':
            return !(actual === null || actual === undefined || actual === '');
        default:
            return true;
    }
}

export function isFieldVisible(field: Pick<FormField, 'visible_when'>, context: Record<string, unknown>): boolean {
    return evaluateCondition(field.visible_when, context);
}

/* ---------------------------------- rules ---------------------------------- */

export function splitRuleString(input: string): string[] {
    const tokens: string[] = [];
    const length = input.length;
    let start = 0;
    let inRegex = false;
    let inClass = false;
    let inFlags = false;
    let delimiter = '';

    for (let i = 0; i < length; i += 1) {
        const char = input[i];
        if (inRegex) {
            if (char === '\\') {
                i += 1;
                continue;
            }
            if (char === '[') {
                inClass = true;
                continue;
            }
            if (char === ']') {
                inClass = false;
                continue;
            }
            if (!inClass && char === delimiter) {
                inRegex = false;
                inFlags = true;
            }
            continue;
        }
        if (inFlags) {
            if (/[a-z]/i.test(char)) continue;
            inFlags = false;
            if (char === '|') {
                const token = input.slice(start, i).trim();
                if (token) tokens.push(token);
                start = i + 1;
                continue;
            }
        }
        if (char === '|') {
            const token = input.slice(start, i).trim();
            if (token) tokens.push(token);
            start = i + 1;
            continue;
        }
        if (char === ':' && i + 1 < length) {
            const prefix = input.slice(start, i).trim().toLowerCase();
            if (prefix === 'regex') {
                delimiter = input[i + 1];
                inRegex = true;
                inClass = false;
                i += 1;
            }
        }
    }
    const last = input.slice(start).trim();
    if (last) tokens.push(last);
    return tokens;
}

export function normalizeRuleList(rules: unknown): string[] {
    if (rules === null || rules === undefined) return [];
    if (typeof rules === 'string') return splitRuleString(rules);
    if (Array.isArray(rules)) {
        return rules.flatMap((item) => normalizeRuleList(item));
    }
    if (isRecord(rules)) {
        const tokens: string[] = [];
        for (const [name, value] of Object.entries(rules)) {
            const key = name.trim();
            if (key === '' || value === false || value === null || value === undefined) continue;
            if (value === true) {
                tokens.push(key);
            } else if (Array.isArray(value)) {
                tokens.push(`${key}:${value.filter((v) => typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean').join(',')}`);
            } else if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
                tokens.push(`${key}:${value}`);
            }
        }
        return tokens;
    }
    return [];
}

export function parseRuleToken(token: string): ParsedRule {
    const trimmed = token.trim();
    const position = trimmed.indexOf(':');
    if (position === -1) {
        return { name: trimmed.toLowerCase(), params: [], raw: trimmed };
    }
    const name = trimmed.slice(0, position).trim().toLowerCase();
    const parameter = trimmed.slice(position + 1);
    if (name === 'regex') {
        return { name, params: [parameter], raw: trimmed };
    }
    return { name, params: parameter.split(',').map((part) => part.trim()), raw: trimmed };
}

export function parseRules(rules: unknown): ParsedRule[] {
    return normalizeRuleList(rules).map(parseRuleToken).filter((rule) => rule.name !== '');
}

/** Convert a PHP-style regex token (/.../flags) to a JS RegExp; null when unsupported. */
export function phpRegexToJs(pattern: string): RegExp | null {
    let body = pattern;
    let flags = '';
    const match = /^([/#~%])([\s\S]*)\1([a-z]*)$/.exec(pattern);
    if (match) {
        body = match[2];
        flags = match[3].replace(/[gy]/g, '').replace(/[^imsu]/g, '');
    }
    try {
        return new RegExp(body, flags);
    } catch {
        return null;
    }
}

/* -------------------------------- validation ------------------------------- */

function isValidDate(value: string): boolean {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
    if (!match) return false;
    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    if (month < 1 || month > 12 || day < 1 || day > 31) return false;
    const date = new Date(Date.UTC(year, month - 1, day));
    return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
}

function isValidDateTime(value: string): boolean {
    const regex = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?(Z|[+-]\d{2}:?\d{2})?$/;
    const match = regex.exec(value);
    if (!match) return false;
    if (!isValidDate(`${match[1]}-${match[2]}-${match[3]}`)) return false;
    const hour = Number(match[4]);
    const minute = Number(match[5]);
    const second = match[6] ? Number(match[6]) : 0;
    return hour <= 23 && minute <= 59 && second <= 59;
}

function positiveId(value: unknown): boolean {
    if (typeof value === 'number') return Number.isInteger(value) && value > 0;
    if (typeof value === 'string') return /^[1-9][0-9]{0,18}$/.test(value);
    return false;
}

function fieldLabel(field: FormField): string {
    return field.label || field.key;
}

function checkBound(field: FormField, value: unknown, rule: ParsedRule): string | null {
    const limitRaw = rule.params[0];
    if (limitRaw === undefined || limitRaw === '' || !Number.isFinite(Number(limitRaw))) return null;
    const limit = Number(limitRaw);
    let size: number;
    let unit = '';
    if (['integer', 'bigint', 'decimal'].includes(field.type)) {
        size = Number(value);
        if (!Number.isFinite(size)) return null;
    } else if (Array.isArray(value)) {
        size = value.length;
        unit = t(' items');
    } else {
        size = [...String(value ?? '')].length;
        unit = t(' characters');
    }
    if (rule.name === 'max' && size > limit) return t('{0} must be at most {1}{2}', [fieldLabel(field), limit, unit]);
    if (rule.name === 'min' && size < limit) return t('{0} must be at least {1}{2}', [fieldLabel(field), limit, unit]);
    return null;
}

function validateField(field: FormField, value: unknown, context: Record<string, unknown>, errors: Record<string, string[]>): void {
    const push = (fieldKey: string, message: string) => {
        (errors[fieldKey] ??= []).push(message);
    };
    const parsed = parseRules(field.rules);
    const label = fieldLabel(field);

    const required = field.required
        || parsed.some((rule) => rule.name === 'required')
        || parsed.some((rule) => ['attachment_required', 'has_attachment'].includes(rule.name));

    if (required && isBlank(value)) {
        push(field.key, field.type === 'attachment' ? t('Please upload {0}', [label]) : t('Please fill in {0}', [label]));
        return;
    }
    if (isBlank(value)) return;

    // Type checks
    switch (field.type) {
        case 'string': {
            if (typeof value !== 'string') {
                push(field.key, t('{0} format is invalid', [label]));
                return;
            }
            const max = field.length ?? 128;
            if ([...value].length > max) push(field.key, t('{0} cannot exceed {1} characters', [label, max]));
            break;
        }
        case 'text':
            if (typeof value !== 'string') push(field.key, t('{0} format is invalid', [label]));
            break;
        case 'integer':
        case 'bigint': {
            const text = String(value).trim();
            if (!/^-?(0|[1-9][0-9]*)$/.test(text) || !Number.isInteger(Number(text))) {
                push(field.key, t('{0} must be an integer', [label]));
                return;
            }
            if (field.type === 'integer') {
                const num = Number(text);
                if (num < -2147483648 || num > 2147483647) push(field.key, t('{0} is out of integer range', [label]));
            }
            break;
        }
        case 'decimal': {
            const text = String(value).trim();
            if (!/^-?[0-9]+(?:\.[0-9]+)?$/.test(text)) {
                push(field.key, t('{0} must be a number', [label]));
                return;
            }
            const scale = field.scale ?? 6;
            const precision = field.precision ?? 38;
            const fraction = text.split('.')[1]?.replace(/0+$/, '') ?? '';
            const integerPart = text.replace(/^-/, '').split('.')[0].replace(/^0+/, '');
            if (fraction.length > scale || integerPart.length > precision - scale) {
                push(field.key, t('{0} allows at most {1} integer digits and {2} decimal places', [label, precision - scale, scale]));
            }
            break;
        }
        case 'boolean':
            if (![true, false, 0, 1, '0', '1', 'true', 'false'].includes(value as string | number | boolean)) {
                push(field.key, t('{0} must be yes/no', [label]));
            }
            break;
        case 'date':
            if (typeof value !== 'string' || !isValidDate(value)) push(field.key, t('{0} date format must be YYYY-MM-DD', [label]));
            break;
        case 'datetime':
            if (typeof value !== 'string' || !isValidDateTime(value)) push(field.key, t('{0} time format is invalid', [label]));
            break;
        case 'enum': {
            if (typeof value !== 'string') {
                push(field.key, t('{0} format is invalid', [label]));
                break;
            }
            const allowed = field.values && field.values.length > 0
                ? field.values
                : (!field.dictionary && field.options.length > 0 ? field.options.map((option) => option.code) : null);
            if (allowed && !allowed.includes(value)) push(field.key, t('{0} value is not in the allowed range', [label]));
            break;
        }
        case 'reference':
            if (!positiveId(value)) push(field.key, t('Please select a valid {0}', [label]));
            break;
        case 'attachment': {
            const list = Array.isArray(value) ? value : [value];
            if (list.length === 0 || !list.every(positiveId)) push(field.key, t('Please upload {0}', [label]));
            if (field.max_count && list.length > field.max_count) push(field.key, t('{0} allows at most {1} files', [label, field.max_count]));
            break;
        }
        case 'json':
            if (typeof value !== 'object') push(field.key, t('{0} format is invalid', [label]));
            break;
        default:
            break;
    }

    // Manifest rules
    for (const rule of parsed) {
        switch (rule.name) {
            case 'max':
            case 'min': {
                const message = checkBound(field, value, rule);
                if (message) push(field.key, message);
                break;
            }
            case 'length': {
                const limit = Number(rule.params[0]);
                if (!Number.isFinite(limit)) break;
                if (Array.isArray(value)) {
                    if (value.length > limit) push(field.key, t('{0} allows at most {1} items', [label, limit]));
                } else if ([...String(value)].length > limit) {
                    push(field.key, t('{0} cannot exceed {1} characters', [label, limit]));
                }
                break;
            }
            case 'regex': {
                const regex = phpRegexToJs(rule.params[0] ?? '');
                if (regex && !regex.test(String(value))) push(field.key, t('{0} format is invalid', [label]));
                break;
            }
            case 'in': {
                const allowed = rule.params.length > 0
                    ? rule.params
                    : (field.values ?? []);
                if (allowed.length > 0 && !allowed.includes(String(value))) {
                    push(field.key, t('{0} must be one of: {1}', [label, allowed.join(t(', '))]));
                }
                break;
            }
            case 'required_fields': {
                for (const requiredField of rule.params) {
                    if (isBlank(context[requiredField])) {
                        push(requiredField, t('Please fill in {0}', [requiredField]));
                    }
                }
                break;
            }
            case 'date_order': {
                const earlier = rule.params.length >= 2 ? rule.params[0] : rule.params[0] ?? '';
                const later = rule.params.length >= 2 ? rule.params[1] : field.key;
                if (!earlier || !later) break;
                const left = earlier === field.key ? value : context[earlier];
                const right = later === field.key ? value : context[later];
                if (!isBlank(left) && !isBlank(right) && String(right) < String(left)) {
                    push(field.key, t('{0} cannot be earlier than {1}', [label, earlier === field.key ? later : earlier]));
                }
                break;
            }
            case 'plan_finish_gte_plan_start': {
                const start = context.plan_start;
                const finish = context.plan_finish;
                if (!isBlank(start) && !isBlank(finish) && String(finish) < String(start)) {
                    push('plan_finish', t('Plan finish time cannot be earlier than plan start time'));
                }
                break;
            }
            default:
                break;
        }
    }
}

export function validateForm(schema: FormSchema, values: Record<string, unknown>): Record<string, string[]> {
    const errors: Record<string, string[]> = {};
    const seen = new Set<string>();

    for (const key of schema.fieldOrder) {
        const field = schema.fields[key];
        if (!field || seen.has(key)) continue;
        seen.add(key);
        if (field.readonly || field.system || field.computed) continue;
        if (!isFieldVisible(field, values)) continue;
        validateField(field, values[key], values, errors);
    }

    return errors;
}

/* --------------------------- payload construction -------------------------- */

export function normalizeAttachmentValue(value: unknown): number[] {
    const list = Array.isArray(value) ? value : [value];
    return list
        .map((item) => (typeof item === 'number' ? item : typeof item === 'string' && /^\d+$/.test(item) ? Number(item) : 0))
        .filter((id) => Number.isInteger(id) && id > 0);
}

function coerceValue(field: FormField, value: unknown): unknown {
    if (field.type === 'attachment') {
        const ids = normalizeAttachmentValue(value);
        return ids.length === 1 ? ids[0] : ids;
    }
    if (field.type === 'reference') {
        if (isBlank(value)) return null;
        return /^\d+$/.test(String(value)) ? Number(value) : value;
    }
    if (field.type === 'integer') {
        if (isBlank(value)) return null;
        const num = Number(value);
        return Number.isFinite(num) ? num : value;
    }
    if (field.type === 'bigint' || field.type === 'decimal') {
        if (isBlank(value)) return null;
        // Keep precision: the backend accepts numeric strings for bigint/decimal.
        return typeof value === 'string' ? value.trim() : String(value);
    }
    if (field.type === 'boolean') {
        return value === true || value === 1 || value === '1' || value === 'true';
    }
    if (value === undefined) return null;
    return value;
}

/** Build the field payload: visible, editable fields only (readonly/system/computed excluded). */
export function buildSubmitValues(schema: FormSchema, values: Record<string, unknown>): Record<string, unknown> {
    const payload: Record<string, unknown> = {};
    for (const key of Object.keys(schema.fields)) {
        const field = schema.fields[key];
        if (!field || field.readonly || field.system || field.computed) continue;
        if (!isFieldVisible(field, values)) continue;
        payload[key] = coerceValue(field, values[key]);
    }
    return payload;
}

/* ------------------------------ schema normalize --------------------------- */

function componentFor(type: string, dictionary: string | null, explicit: unknown): string {
    if (typeof explicit === 'string' && explicit.trim() !== '') return explicit;
    switch (type) {
        case 'string':
            return dictionary ? 'dictionary_select' : 'text';
        case 'text':
            return 'textarea';
        case 'integer':
        case 'bigint':
        case 'decimal':
            return 'number';
        case 'boolean':
            return 'switch';
        case 'date':
            return 'date_picker';
        case 'datetime':
            return 'datetime_picker';
        case 'enum':
            return dictionary ? 'dictionary_select' : 'select';
        case 'reference':
            return 'remote_select';
        case 'attachment':
            return 'upload';
        case 'json':
            return 'json_editor';
        case 'computed':
            return 'computed';
        default:
            return 'text';
    }
}

function normalizeOptions(raw: unknown): FieldOption[] {
    if (!Array.isArray(raw)) return [];
    const options: FieldOption[] = [];
    for (const item of raw) {
        if (typeof item === 'string' || typeof item === 'number') {
            options.push({ code: String(item), label: String(item) });
        } else if (isRecord(item)) {
            const code = String(item.code ?? item.value ?? item.key ?? item.id ?? '');
            if (code === '') continue;
            const label = String(item.label ?? item.name ?? item.text ?? code);
            const disabled = Boolean(item.disabled ?? item.is_disabled ?? false);
            options.push({ code, label, disabled });
        }
    }
    return options;
}

function normalizeField(key: string, raw: Record<string, unknown>): FormField {
    const rawType = asString(raw.type, 'string');
    const type = rawType === 'int' ? 'integer' : rawType === 'float' || rawType === 'double' || rawType === 'number' ? 'decimal' : rawType;
    const dictionary = asString(raw.dictionary ?? raw.dict ?? '', '') || null;
    const valuesRaw = raw.values;
    const values = Array.isArray(valuesRaw)
        ? valuesRaw.filter((item): item is string | number => typeof item === 'string' || typeof item === 'number').map(String)
        : null;
    const acceptRaw = raw.accept;
    const accept = Array.isArray(acceptRaw)
        ? acceptRaw.filter((item): item is string => typeof item === 'string')
        : typeof acceptRaw === 'string' && acceptRaw.trim() !== ''
            ? acceptRaw.split(',').map((part) => part.trim()).filter(Boolean)
            : null;

    return {
        key,
        label: asString(raw.label ?? raw.title, key),
        type,
        component: componentFor(type, dictionary, raw.component),
        required: Boolean(raw.required ?? false),
        readonly: Boolean(raw.readonly ?? false),
        system: Boolean(raw.system ?? false),
        computed: type === 'computed',
        rules: raw.rules ?? null,
        options: normalizeOptions(raw.options),
        dictionary,
        values,
        visible_when: raw.visible_when ?? raw.visibleWhen ?? null,
        help: asString(raw.help ?? raw.help_text ?? raw.description, ''),
        placeholder: asString(raw.placeholder, ''),
        ref: asString(raw.ref ?? raw.reference ?? raw.lookup_entity ?? '', '') || null,
        scope: asString(raw.scope, '') || null,
        length: asNumber(raw.length),
        precision: asNumber(raw.precision),
        scale: asNumber(raw.scale),
        unit: asString(raw.unit, ''),
        min: asNumber(raw.min),
        max: asNumber(raw.max),
        default: raw.default ?? raw.default_value ?? raw.initial ?? null,
        multiple: Boolean(raw.multiple ?? false),
        max_count: asNumber(raw.max_count ?? raw.maxCount),
        accept,
    };
}

function normalizeSections(raw: unknown, fields: Record<string, FormField>, order: string[]): FormSection[] {
    const sections: FormSection[] = [];
    if (Array.isArray(raw)) {
        for (const item of raw) {
            if (!isRecord(item)) continue;
            const rawFields = Array.isArray(item.fields) ? item.fields : [];
            const keys = rawFields
                .map((entry) => {
                    if (typeof entry === 'string') return entry;
                    if (isRecord(entry)) return asString(entry.key ?? entry.field ?? entry.code, '');
                    return '';
                })
                .filter((key) => key !== '' && key in fields);
            sections.push({
                key: asString(item.key, `section-${sections.length + 1}`),
                title: asString(item.title ?? item.label ?? item.key, t('Basic Information')),
                fields: keys,
                description: asString(item.description, ''),
            });
        }
    }

    const sectioned = new Set(sections.flatMap((section) => section.fields));
    const leftovers = order.filter((key) => key in fields && !sectioned.has(key));

    if (sections.length === 0) {
        return [{
            key: 'basic',
            title: t('Basic Information'),
            fields: order.filter((key) => key in fields),
            description: '',
        }];
    }
    if (leftovers.length > 0) {
        sections.push({ key: 'other', title: t('Other'), fields: leftovers, description: '' });
    }
    return sections;
}

export function normalizeFormSchema(raw: unknown, codeFallback = ''): FormSchema {
    const data = isRecord(raw) ? raw : {};
    const fieldsRaw = data.fields;
    const fields: Record<string, FormField> = {};

    if (Array.isArray(fieldsRaw)) {
        for (const item of fieldsRaw) {
            if (!isRecord(item)) continue;
            const key = asString(item.key ?? item.name ?? item.field, '');
            if (key === '') continue;
            fields[key] = normalizeField(key, item);
        }
    } else if (isRecord(fieldsRaw)) {
        for (const [key, item] of Object.entries(fieldsRaw)) {
            if (isRecord(item)) fields[key] = normalizeField(key, item);
        }
    }

    const fieldOrder = Object.keys(fields);
    const rawActions = Array.isArray(data.actions) ? data.actions : [];
    const actions: FormAction[] = rawActions
        .filter(isRecord)
        .map((action) => ({
            code: asString(action.code, 'submit'),
            label: asString(action.label, asString(action.code, t('Submit'))),
            type: asString(action.type, 'submit'),
        }));
    if (actions.length === 0) {
        actions.push({ code: 'submit', label: t('Submit'), type: 'submit' });
    }

    const record = isRecord(data.record) ? data.record : null;
    const valuesSource = isRecord(data.values)
        ? data.values
        : record
            ? record
            : isRecord(data.initial_values)
                ? data.initial_values
                : isRecord(data.initialValues)
                    ? data.initialValues
                    : {};
    const values: Record<string, unknown> = { ...valuesSource };

    // Apply defaults for fields without an initial value.
    for (const field of Object.values(fields)) {
        if (!(field.key in values) && field.default !== null && field.default !== undefined) {
            values[field.key] = field.default;
        }
    }

    const recordIdRaw = data.record_id ?? data.recordId ?? (record ? record.id : null);
    const versionRaw = data.version ?? (record ? record.version : null);

    return {
        code: asString(data.code, codeFallback),
        name: asString(data.name ?? data.title, asString(data.code, codeFallback)),
        entity: asString(data.entity ?? data.entity_key, ''),
        title_field: asString(data.title_field ?? data.titleField, '') || null,
        mode: asString(data.mode, 'create'),
        sections: normalizeSections(data.sections, fields, fieldOrder),
        fields,
        fieldOrder,
        actions,
        values,
        recordId: asNumber(recordIdRaw) && Number(recordIdRaw) > 0 ? Number(recordIdRaw) : null,
        version: asNumber(versionRaw),
        layout: isRecord(data.layout) ? { columns: asNumber(data.layout.columns) ?? undefined, type: asString(data.layout.type, '') || undefined } : null,
        submit_api: asString(data.submit_api ?? data.on_submit, '') || null,
    };
}
