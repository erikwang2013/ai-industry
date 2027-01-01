<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, onMounted, ref } from 'vue';
import StateBlock from '../components/StateBlock.vue';
import {
    NOTIFICATION_CHANNELS,
    getNotificationPreferences,
    updateNotificationPreferences,
    validateQuietHours,
    type NotificationPreference,
} from '../lib/business';
import { ApiError } from '../lib/http';
import { networkState } from '../lib/offline';
import { toast } from '../lib/toast';
import { channelLabel, errorMessage } from '../lib/util';

interface PrefRow {
    rule_node: string;
    label: string;
    mandatory: boolean;
    locked: boolean;
    mandatory_note: string;
    subscribed: boolean;
    quietEnabled: boolean;
    quietStart: string;
    quietEnd: string;
    preferred_channel: string;
    fallback_channel: string;
}

const rows = ref<PrefRow[]>([]);
const loading = ref(true);
const error = ref('');
const generalError = ref('');
const rowErrors = ref<Record<string, string>>({});
const saving = ref(false);
const savedAt = ref<number | null>(null);

const savedText = computed(() => {
    if (!savedAt.value) return '';
    const d = new Date(savedAt.value);
    return t('Saved at {0}:{1}:{2}', [String(d.getHours()).padStart(2, '0'), String(d.getMinutes()).padStart(2, '0'), String(d.getSeconds()).padStart(2, '0')]);
});

function applyPrefs(prefs: NotificationPreference[]): void {
    rows.value = prefs.map((pref) => {
        const locked = pref.mandatory || pref.locked;
        return {
            rule_node: pref.rule_node,
            label: pref.label || pref.rule_node,
            mandatory: pref.mandatory,
            locked: pref.locked,
            mandatory_note: pref.mandatory_note,
            subscribed: locked ? true : pref.subscribed,
            quietEnabled: pref.quiet_hours !== null,
            quietStart: pref.quiet_hours?.start ?? '22:00',
            quietEnd: pref.quiet_hours?.end ?? '08:00',
            preferred_channel: pref.preferred_channel,
            fallback_channel: pref.fallback_channel,
        };
    });
    rowErrors.value = {};
}

async function load(): Promise<void> {
    loading.value = true;
    error.value = '';
    generalError.value = '';
    try {
        const prefs = await getNotificationPreferences();
        applyPrefs(prefs);
        savedAt.value = null;
    } catch (err) {
        error.value = !networkState.online
            ? t('Offline; notification preferences require a network connection. Reconnect and retry.')
            : errorMessage(err);
    } finally {
        loading.value = false;
    }
}

function mapServerErrors(errors: Record<string, string[]>): { rows: Record<string, string>; general: string } {
    const rowErr: Record<string, string> = {};
    const generalParts: string[] = [];
    for (const [key, list] of Object.entries(errors)) {
        const message = list[0] ?? '';
        if (message === '') continue;
        const match = /^(?:preferences\.)?(\d+)(?:\.(.+))?$/.exec(key);
        if (match) {
            const index = Number(match[1]);
            const row = rows.value[index];
            if (row) {
                if (match[2] === 'quiet_hours') rowErr[row.rule_node] = t('Invalid Do Not Disturb time: use HH:MM and start/end must differ');
                else if (match[2] === 'subscribed') rowErr[row.rule_node] = t('Invalid subscription state: {0}', [message]);
                else rowErr[row.rule_node] = message;
                continue;
            }
        }
        generalParts.push(message);
    }
    return { rows: rowErr, general: generalParts.join('; ') };
}

async function save(): Promise<void> {
    if (saving.value || rows.value.length === 0) return;
    generalError.value = '';
    const clientErrors: Record<string, string> = {};
    for (const row of rows.value) {
        if (row.quietEnabled) {
            const quietError = validateQuietHours(row.quietStart, row.quietEnd, true);
            if (quietError) clientErrors[row.rule_node] = quietError;
        }
    }
    rowErrors.value = clientErrors;
    if (Object.keys(clientErrors).length > 0) {
        toast.error(t('Check the Do Not Disturb settings'));
        return;
    }

    const payload = rows.value.map((row) => ({
        rule_node: row.rule_node,
        subscribed: row.mandatory || row.locked ? true : row.subscribed,
        quiet_hours: row.quietEnabled ? { start: row.quietStart, end: row.quietEnd } : null,
        preferred_channel: row.preferred_channel,
        fallback_channel: row.fallback_channel,
    }));

    saving.value = true;
    try {
        const updated = await updateNotificationPreferences(payload);
        if (updated && updated.length > 0) applyPrefs(updated);
        savedAt.value = Date.now();
        toast.success(t('Notification preferences saved'));
    } catch (err) {
        if (err instanceof ApiError) {
            const mapped = mapServerErrors(err.errors ?? {});
            if (Object.keys(mapped.rows).length > 0) rowErrors.value = mapped.rows;
            if (err.code === 'PREFERENCE_LOCKED') {
                generalError.value = t('Required notifications cannot be disabled; enable again before saving');
            } else if (mapped.general) {
                generalError.value = mapped.general;
            } else if (Object.keys(mapped.rows).length === 0) {
                generalError.value = errorMessage(err);
            } else {
                toast.error(t('Some notification preferences failed validation; check the highlighted items'));
            }
        } else {
            generalError.value = errorMessage(err);
        }
    } finally {
        saving.value = false;
    }
}

onMounted(() => {
    void load();
});
</script>

<template>
    <div>
        <div class="row-between" style="margin: 2px 2px 10px">
            <div>
                <h2 class="page-title" style="margin: 0">{{ t('Notification Preferences') }}</h2>
                <p class="muted small">{{ t('Configure subscriptions, Do Not Disturb hours and channels by rule node') }}</p>
            </div>
            <button type="button" class="btn btn-secondary btn-sm" :disabled="loading || saving" @click="load">{{ t('Refresh') }}</button>
        </div>

        <p class="banner banner-info">
            {{ t('Required notifications (such as approvals and security alerts) are locked by enterprise policy and cannot be disabled; Do Not Disturb times use HH:MM with different start and end.') }}
        </p>
        <p v-if="generalError" class="banner banner-danger" role="alert">{{ generalError }}</p>
        <p v-if="savedText" class="muted small" role="status" style="margin: 0 2px 8px">{{ savedText }}</p>

        <StateBlock
            :loading="loading"
            :error="error"
            :empty="!loading && !error && rows.length === 0"
            :empty-text="t('No notification rules available to configure')"
            :loading-text="t('Loading notification preferences…')"
            @retry="load"
        >
            <div v-for="(row, index) in rows" :key="row.rule_node" class="pref-card">
                <div class="pref-title">
                    <span>{{ row.label }}</span>
                    <span v-if="row.mandatory || row.locked" class="chip chip-primary">{{ t('Required · Locked') }}</span>
                    <span class="muted small">{{ row.rule_node }}</span>
                </div>
                <p v-if="row.mandatory_note" class="field-help">{{ row.mandatory_note }}</p>
                <p v-if="rowErrors[row.rule_node]" class="field-error" role="alert">{{ rowErrors[row.rule_node] }}</p>

                <div class="pref-row">
                    <label :for="`pref-sub-${index}`">{{ t('Receive this notification') }}</label>
                    <label class="switch" style="min-height: 36px">
                        <input
                            :id="`pref-sub-${index}`"
                            type="checkbox"
                            role="switch"
                            :checked="row.subscribed"
                            :disabled="row.mandatory || row.locked || saving"
                            @change="row.subscribed = ($event.target as HTMLInputElement).checked"
                        />
                        <span class="switch-track" aria-hidden="true"></span>
                        <span class="small">{{ row.mandatory || row.locked ? t('Required (locked)') : row.subscribed ? t('Enabled') : t('Disabled') }}</span>
                    </label>
                </div>

                <div class="pref-row">
                    <label :for="`pref-quiet-${index}`">{{ t('Do Not Disturb Hours') }}</label>
                    <div class="quiet-hours">
                        <label class="switch" style="min-height: 36px">
                            <input
                                :id="`pref-quiet-${index}`"
                                type="checkbox"
                                role="switch"
                                :checked="row.quietEnabled"
                                :disabled="saving"
                                @change="row.quietEnabled = ($event.target as HTMLInputElement).checked"
                            />
                            <span class="switch-track" aria-hidden="true"></span>
                            <span class="small">{{ row.quietEnabled ? t('Enable') : t('Close') }}</span>
                        </label>
                        <template v-if="row.quietEnabled">
                            <input v-model="row.quietStart" type="time" :disabled="saving" :aria-label="t('Do Not Disturb Start')" />
                            <span>{{ t('to') }}</span>
                            <input v-model="row.quietEnd" type="time" :disabled="saving" :aria-label="t('Do Not Disturb End')" />
                        </template>
                    </div>
                </div>

                <div class="pref-row">
                    <label :for="`pref-primary-${index}`">{{ t('Preferred Channel') }}</label>
                    <select :id="`pref-primary-${index}`" v-model="row.preferred_channel" class="select" :disabled="saving || !row.subscribed">
                        <option v-for="channel in NOTIFICATION_CHANNELS" :key="channel" :value="channel">{{ channelLabel(channel) }}</option>
                    </select>
                </div>

                <div class="pref-row">
                    <label :for="`pref-fallback-${index}`">{{ t('Fallback Channel') }}</label>
                    <select :id="`pref-fallback-${index}`" v-model="row.fallback_channel" class="select" :disabled="saving || !row.subscribed">
                        <option v-for="channel in NOTIFICATION_CHANNELS" :key="channel" :value="channel">{{ channelLabel(channel) }}</option>
                    </select>
                </div>
            </div>

            <div class="sticky-actions">
                <button type="button" class="btn btn-primary" :disabled="saving || rows.length === 0" @click="save">
                    <span v-if="saving" class="spinner spinner-sm" aria-hidden="true"></span>
                    {{ saving ? t('Saving…') : t('Save Notification Preferences') }}
                </button>
            </div>
        </StateBlock>
    </div>
</template>
