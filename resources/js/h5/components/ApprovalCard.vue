<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed } from 'vue';
import type { ApprovalCardItem } from '../lib/business';
import { formatDateTime } from '../lib/util';

const props = defineProps<{
    item: ApprovalCardItem;
    timezone?: string | null;
}>();

defineEmits<{ open: [item: ApprovalCardItem] }>();

const cardClass = computed(() => {
    switch (props.item.cardType) {
        case 'task':
            return 'chip-warning';
        case 'confirmation':
            return 'chip-success';
        default:
            return 'chip-primary';
    }
});
</script>

<template>
    <button type="button" class="approval-card" @click="$emit('open', item)">
        <div class="row-between" style="margin-bottom: 6px; align-items: flex-start">
            <h3>{{ item.title }}</h3>
            <span class="chip" :class="`status-${item.status}`">{{ item.statusLabel }}</span>
        </div>
        <p v-if="item.summary" class="summary">{{ item.summary }}</p>
        <div class="meta-row">
            <span class="chip" :class="cardClass">{{ item.cardLabel }}</span>
            <span v-if="item.submitterName">{{ t('Applicant: ') }}{{ item.submitterName }}</span>
            <span v-if="item.nodeName">{{ t('Current step: ') }}{{ item.nodeName }}</span>
            <span v-if="item.submittedAt">{{ formatDateTime(item.submittedAt, timezone) }}</span>
            <span v-if="item.timeoutState && item.timeoutState !== 'ok'" class="chip chip-danger">{{ item.timeoutLabel }}</span>
        </div>
    </button>
</template>
