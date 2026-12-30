<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import StatTile from '@/Components/ui/StatTile.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { ArrowLeft, Boxes, ArrowUp, ArrowDown, Clock, CheckCircle2 } from '@lucide/vue';
import { displayDate, displayTime } from '@/lib/dates';

const { t } = useI18n();

const props = defineProps({
    adjustment: Object,
    // { id, number, url }: the record behind the adjustment, by number; url
    // only when the viewer may open it.
    reference: { type: Object, default: null },
});

const typeVariant = (type) =>
    ({
        manual: 'info',
        recount: 'brand',
        damage: 'danger',
        loss: 'warning',
        return: 'success',
        correction: 'warning',
        order: 'neutral',
    }[type] || 'info');

const typeLabels = computed(() => ({
    'manual': t('stockAdjustments.types.manual'),
    'recount': t('stockAdjustments.types.recount'),
    'damage': t('stockAdjustments.types.damage'),
    'loss': t('stockAdjustments.types.loss'),
    'return': t('stockAdjustments.types.return'),
    'correction': t('stockAdjustments.types.correction'),
    'order': t('stockAdjustments.types.order'),
    'opening_stock': t('stockAdjustments.types.opening_stock'),
}));

const isIncrease = computed(() => props.adjustment.adjustment_quantity > 0);
const isDecrease = computed(() => props.adjustment.adjustment_quantity < 0);

const formatDate = (date) => displayDate(date);

const formatTime = displayTime;
const changeTextClass = computed(() => isIncrease.value ? 'text-status-success' : isDecrease.value ? 'text-status-danger' : 'text-text-secondary');
</script>

<template>
    <Head :title="t('stockAdjustments.show.title')" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <Link data-crumb-root :href="route('stock-adjustments.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.sections.workspace') }}</Link>
                <span class="text-text-tertiary">/</span>
                <Link :href="route('stock-adjustments.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.stockAdjustments') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">#{{ adjustment.id }}</span>
            </div>
        </template>

        <PageHeader
            :title="t('stockAdjustments.show.title')"
            :description="t('stockAdjustments.show.adjustmentNumber', { id: adjustment.id })"
        >
            <template #actions>
                <Badge :variant="typeVariant(adjustment.type)" size="sm">{{ typeLabels[adjustment.type] || adjustment.type }}</Badge>
                <Button variant="secondary" size="sm" as="Link" :href="route('stock-adjustments.index')">
                    <ArrowLeft :size="14" />
                    {{ t('stockAdjustments.show.backToList') }}
                </Button>
            </template>
        </PageHeader>

        <!-- Summary Tiles -->
        <section class="mt-6 grid grid-cols-1 gap-3 md:grid-cols-3">
            <StatTile
                :label="t('stockAdjustments.show.stockBefore')"
                :value="adjustment.quantity_before"
                :hint="t('stockAdjustments.show.units')"
                icon-tone="info"
            >
                <template #icon><Boxes :size="18" /></template>
            </StatTile>
            <StatTile
                :label="t('stockAdjustments.create.adjustment')"
                :value="`${adjustment.adjustment_quantity > 0 ? '+' : ''}${adjustment.adjustment_quantity}`"
                :hint="t('stockAdjustments.show.units')"
                :icon-tone="isIncrease ? 'success' : isDecrease ? 'warning' : 'brand'"
            >
                <template #icon>
                    <ArrowUp v-if="isIncrease" :size="18" />
                    <ArrowDown v-else-if="isDecrease" :size="18" />
                    <Boxes v-else :size="18" />
                </template>
            </StatTile>
            <StatTile
                :label="t('stockAdjustments.show.stockAfter')"
                :value="adjustment.quantity_after"
                :hint="t('stockAdjustments.show.units')"
                icon-tone="brand"
            >
                <template #icon><Boxes :size="18" /></template>
            </StatTile>
        </section>

        <!-- Adjustment Details -->
        <Card :padded="false" class="mt-4">
            <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('stockAdjustments.show.adjustmentInfo') }}</h3></div>
            <div class="p-5">
                <dl class="grid grid-cols-1 gap-6 md:grid-cols-2">
                    <div>
                        <dt class="mb-1 text-xs text-text-tertiary">{{ t('common.product') }}</dt>
                        <dd>
                            <Link
                                :href="route('products.show', adjustment.product.id)"
                                class="text-sm font-medium text-brand hover:underline"
                            >
                                {{ adjustment.product.name }}
                            </Link>
                            <p class="mt-1 text-xs text-text-tertiary">SKU: {{ adjustment.product.sku }}</p>
                        </dd>
                    </div>

                    <div>
                        <dt class="mb-1 text-xs text-text-tertiary">{{ t('common.type') }}</dt>
                        <dd>
                            <Badge :variant="typeVariant(adjustment.type)" size="sm">
                                {{ typeLabels[adjustment.type] || adjustment.type }}
                            </Badge>
                        </dd>
                    </div>

                    <div>
                        <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockAdjustments.show.adjustedBy') }}</dt>
                        <dd class="text-sm text-text-primary">{{ adjustment.user?.name || t('common.system') }}
                        <p v-if="adjustment.user?.email" class="truncate-fluid mt-1 text-xs text-text-tertiary" :title="adjustment.user.email">
                            {{ adjustment.user.email }}
                        </p></dd>
                    </div>

                    <div>
                        <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockAdjustments.show.dateTime') }}</dt>
                        <dd class="text-sm text-text-primary">{{ formatDate(adjustment.created_at) }}
                        <p class="mt-1 text-xs text-text-tertiary">{{ formatTime(adjustment.created_at) }}</p></dd>
                    </div>

                    <div class="md:col-span-2">
                        <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockAdjustments.create.reason') }}</dt>
                        <dd class="text-sm text-text-primary">{{ adjustment.reason }}</dd>
                    </div>

                    <div v-if="adjustment.notes" class="md:col-span-2">
                        <dt class="mb-1 text-xs text-text-tertiary">{{ t('common.notes') }}</dt>
                        <dd class="whitespace-pre-line text-sm text-text-primary">{{ adjustment.notes }}</dd>
                    </div>

                    <div v-if="adjustment.reference_type" class="md:col-span-2">
                        <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockAdjustments.show.reference') }}</dt>
                        <dd class="rounded-lg border border-border-subtle bg-surface-canvas p-3">
                            <p class="text-sm text-text-primary">
                                <Link v-if="reference?.url" :href="reference.url" class="text-brand hover:underline">{{ reference.number }}</Link>
                                <template v-else-if="reference?.number">{{ reference.number }}</template>
                                <template v-else>{{ adjustment.reference_type }} #{{ adjustment.reference_id }}</template>
                            </p>
                        </dd>
                    </div>
                </dl>
            </div>
        </Card>

        <!-- Visual Timeline -->
        <Card :padded="false" class="mt-4">
            <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('stockAdjustments.show.stockChangeTimeline') }}</h3></div>
            <div class="p-5">
                <div class="relative">
                    <!-- Timeline line -->
                    <div class="absolute start-8 top-8 bottom-8 w-px bg-border-subtle"></div>

                    <!-- Before -->
                    <div class="relative mb-8 flex items-start gap-4">
                        <div class="relative z-10 flex h-16 w-16 shrink-0 items-center justify-center rounded-full bg-status-info-soft">
                            <Clock :size="28" class="text-status-info" />
                        </div>
                        <div class="flex-1 rounded-lg border border-border-subtle bg-surface-canvas p-4">
                            <p class="text-sm font-medium text-text-secondary">{{ t('stockAdjustments.show.startingStock') }}</p>
                            <p class="mt-1 text-2xl font-bold tabular-nums text-text-primary">{{ t('stockAdjustments.show.unitsCount', { count: adjustment.quantity_before }, adjustment.quantity_before) }}</p>
                        </div>
                    </div>

                    <!-- Adjustment -->
                    <div class="relative mb-8 flex items-start gap-4">
                        <div
                            class="relative z-10 flex h-16 w-16 shrink-0 items-center justify-center rounded-full"
                            :class="isIncrease ? 'bg-status-success-soft' : isDecrease ? 'bg-status-danger-soft' : 'bg-surface-inset'"
                        >
                            <ArrowUp v-if="isIncrease" :size="28" class="text-status-success" />
                            <ArrowDown v-else-if="isDecrease" :size="28" class="text-status-danger" />
                            <Boxes v-else :size="28" class="text-text-secondary" />
                        </div>
                        <div
                            class="flex-1 rounded-lg border p-4"
                            :class="isIncrease ? 'border-status-success/20 bg-status-success-soft' : isDecrease ? 'border-status-danger/20 bg-status-danger-soft' : 'border-border-subtle bg-surface-inset'"
                        >
                            <p class="text-sm font-medium" :class="changeTextClass">
                                {{ isIncrease ? t('stockAdjustments.show.stockIncreased') : isDecrease ? t('stockAdjustments.show.stockDecreased') : t('stockAdjustments.create.adjustment') }}
                            </p>
                            <p class="mt-1 text-2xl font-bold tabular-nums" :class="changeTextClass">
                                {{ adjustment.adjustment_quantity > 0 ? '+' : '' }}{{ t('stockAdjustments.show.unitsCount', { count: adjustment.adjustment_quantity }, Math.abs(adjustment.adjustment_quantity)) }}
                            </p>
                            <p class="mt-2 text-xs" :class="changeTextClass">
                                {{ adjustment.reason }}
                            </p>
                        </div>
                    </div>

                    <!-- After -->
                    <div class="relative flex items-start gap-4">
                        <div class="relative z-10 flex h-16 w-16 shrink-0 items-center justify-center rounded-full bg-brand-soft">
                            <CheckCircle2 :size="28" class="text-brand" />
                        </div>
                        <div class="flex-1 rounded-lg border border-brand/20 bg-brand-soft p-4">
                            <p class="text-sm font-medium text-brand">{{ t('stockAdjustments.show.finalStock') }}</p>
                            <p class="mt-1 text-2xl font-bold tabular-nums text-text-primary">{{ t('stockAdjustments.show.unitsCount', { count: adjustment.quantity_after }, adjustment.quantity_after) }}</p>
                        </div>
                    </div>
                </div>
            </div>
        </Card>
    </AppLayout>
</template>
