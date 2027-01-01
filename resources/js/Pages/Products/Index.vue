<script setup>
import { useId as useFieldId } from 'vue';
import { IconInventory } from '@/icons';
const fieldIdPrefix = useFieldId();
import DialogSurface from '@/Components/DialogSurface.vue';
import ProductThumb from '@/Components/ui/ProductThumb.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import TableFilters from '@/Components/ui/TableFilters.vue';
import TableViewport from '@/Components/ui/TableViewport.vue';
import PluginSlot from '@/Components/PluginSlot.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Button from '@/Components/ui/Button.vue';
import EmptyState from '@/Components/ui/EmptyState.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { defineAsyncComponent, ref, onMounted, onUnmounted, watch, computed } from 'vue';
import { Plus, Search, Eye, Pencil, Trash2, Copy, Barcode, ScanLine, AlertTriangle, X, QrCode } from '@lucide/vue';

// Defer the modal (which transitively imports html5-qrcode, ~200 KB)
// until the user actually opens the scanner.
const BarcodeScannerModal = defineAsyncComponent(() => import('@/Components/BarcodeScannerModal.vue'));
import { useI18n } from 'vue-i18n';
import { formatMoney } from '@/lib/money';
import { isAtOrBelowMinimum } from '@/lib/productStock';
import { runExclusive } from '@/lib/exclusive';
import { fieldErrors } from '@/lib/fieldErrors';
import { usePermissions } from '@/composables/usePermissions';

const { hasPermission, canVisit } = usePermissions();

const { t } = useI18n();

const kitLimitedByLabel = (id) => {
    const limit = props.kitLimitedBy?.[id];
    if (!limit) return '';
    return limit.others > 0
        ? t('products.kit.limitedByMany', { name: limit.name, count: limit.others })
        : t('products.kit.limitedBy', { name: limit.name });
};

const props = defineProps({
    products: Object,
    // Kit id => how many can be made from its components (kits on this page).
    kitAvailable: { type: Object, default: () => ({}) },
    // Kit id => { name, others }: the component that runs out first.
    kitLimitedBy: { type: Object, default: () => ({}) },
    canResetStock: { type: Boolean, default: false },
    filters: Object,
    categories: Array,
    locations: Array,
    pluginComponents: Object,
});

const search = ref(props.filters?.search || '');
const category = ref(props.filters?.category || '');
const location = ref(props.filters?.location || '');
const perPage = ref(Number(props.filters?.per_page) || 15);

// Bulk selection
const selectedProducts = ref([]);
const selectAll = computed(() => props.products.data.length > 0 && props.products.data.every(p => selectedProducts.value.includes(p.id)));
watch(() => props.filters, (value, old) => {
    if (JSON.stringify(value) !== JSON.stringify(old)) selectedProducts.value = [];
});

// Bulk operations state
const showBulkCategoryModal = ref(false);
const showBulkPriceModal = ref(false);
const bulkCategoryId = ref('');
const bulkPriceType = ref('percentage');
const bulkPriceValue = ref(0);
const bulkProcessing = ref(false);

// Barcode scanner state
const showScannerModal = ref(false);

const openScanner = () => {
    showScannerModal.value = true;
};

const closeScanner = () => {
    showScannerModal.value = false;
};

const handleProductFound = (product) => {
    router.visit(route('products.show', product.id));
};

// Keyboard shortcut: Ctrl+B to open scanner
const handleKeydown = (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 'b') {
        e.preventDefault();
        if (showScannerModal.value) {
            closeScanner();
        } else {
            openScanner();
        }
    }
};

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
});

const toggleSelectAll = () => {
    const pageIds = props.products.data.map(p => p.id);
    selectedProducts.value = selectAll.value
        ? selectedProducts.value.filter(id => !pageIds.includes(id))
        : [...new Set([...selectedProducts.value, ...pageIds])];
};

const isSelected = (productId) => selectedProducts.value.includes(productId);

const toggleSelect = (productId) => {
    const idx = selectedProducts.value.indexOf(productId);
    if (idx > -1) {
        selectedProducts.value.splice(idx, 1);
    } else {
        selectedProducts.value.push(productId);
    }
};

const printSelectedBarcodes = () => {
    if (selectedProducts.value.length === 0) return;
    const ids = selectedProducts.value.join(',');
    window.open(route('products.barcode.bulk-print', { ids }), '_blank');
};

const printSelectedQrLabels = () => {
    if (selectedProducts.value.length === 0) return;
    const ids = selectedProducts.value.join(',');
    window.open(route('products.qr.bulk-print', { ids }), '_blank');
};

const handleLocationFound = (location) => {
    router.visit(location.products_url);
};

const printBarcode = (productId) => {
    window.open(route('products.barcode.print', productId), '_blank');
};

const formatCurrency = (value, currency) =>
    formatMoney(value, currency);

const searchProducts = () => {
    router.get(route('products.index'), {
        search: search.value,
        category: category.value,
        location: location.value,
        per_page: perPage.value,
        low_stock: props.filters?.low_stock,
    }, { preserveState: true, preserveScroll: true });
};

const clearFilters = () => {
    search.value = '';
    category.value = '';
    location.value = '';
    router.get(route('products.index'), { per_page: perPage.value }, { preserveState: true, preserveScroll: true });
};

const deleteProduct = (product) => {
    if (confirm(t('products.confirmDelete', { name: product.name }))) {
        router.delete(route('products.destroy', product.id));
    }
};

// A product sold by variant shows the sum of its active variants' stock.
const onHand = (product) => product.effective_stock ?? product.stock;
const isLowStock = (product) => isAtOrBelowMinimum(onHand(product), product.min_stock);

const bulkDelete = () => {
    if (!confirm(t('products.index.confirmBulkDelete', { count: selectedProducts.value.length }, selectedProducts.value.length))) return;
    runExclusive(bulkProcessing, (done) => router.post(route('products.bulk.delete'), { ids: selectedProducts.value }, {
        onSuccess: () => { selectedProducts.value = []; },
        onFinish: done,
    }));
};

const bulkUpdateCategory = () => {
    if (!bulkCategoryId.value) return;
    runExclusive(bulkProcessing, (done) => router.post(route('products.bulk.update-category'), { ids: selectedProducts.value, category_id: bulkCategoryId.value }, {
        onSuccess: () => { selectedProducts.value = []; showBulkCategoryModal.value = false; bulkCategoryId.value = ''; },
        onFinish: done,
    }));
};

// What the server said when it refused the last price change.
const bulkPriceErrors = ref({});

const openBulkPriceModal = () => {
    bulkPriceErrors.value = {};
    showBulkPriceModal.value = true;
};

const bulkUpdatePrice = () => {
    if (!bulkPriceValue.value) return;
    runExclusive(bulkProcessing, (done) => router.post(route('products.bulk.update-price'), { ids: selectedProducts.value, type: bulkPriceType.value, value: parseFloat(bulkPriceValue.value) }, {
        onSuccess: () => { selectedProducts.value = []; showBulkPriceModal.value = false; bulkPriceValue.value = 0; bulkPriceErrors.value = {}; },
        onError: (errors) => { bulkPriceErrors.value = errors; },
        onFinish: done,
    }));
};

const bulkExport = () => {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = route('products.bulk.export');
    form.style.display = 'none';
    const csrfInput = document.createElement('input');
    csrfInput.type = 'hidden';
    csrfInput.name = '_token';
    csrfInput.value = document.querySelector('meta[name="csrf-token"]')?.content;
    form.appendChild(csrfInput);
    selectedProducts.value.forEach(id => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'ids[]';
        input.value = id;
        form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
};

const duplicating = ref(false);
const duplicateProduct = (product) => runExclusive(duplicating, (done) => router.post(route('products.duplicate', product.id), {}, { onFinish: done }));

const selectClass =
    'h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary ds-focus-ring';
const thClass =
    'px-4 py-2.5 text-start text-xs font-medium tracking-tight text-text-secondary';
</script>

<template>
    <Head :title="t('products.title')" />

    <AppLayout table-page>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <span data-crumb-root class="text-text-tertiary">{{ t('nav.sections.workspace') }}</span>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ t('products.title') }}</span>
            </div>
        </template>

        <PluginSlot slot="header" :components="pluginComponents?.header" />

        <PageHeader :title="t('products.title')" :description="t('products.subtitle')" :icon="IconInventory" :count="products.total">
            <template #actions>
                <Button v-if="canVisit('variant-replenishment.index')" variant="secondary" size="sm" as="Link" :href="route('variant-replenishment.index')">{{ t('variantReplenishment.title') }}</Button>
                <Button v-if="canResetStock" variant="secondary" size="sm" as="Link" :href="route('products.stock-reset.preview')">{{ t('stockReset.title') }}</Button>
                <Button v-if="hasPermission('view_products')" type="button" variant="secondary" size="sm" :title="t('products.scanBarcode')" data-testid="products-scan-button" @click="openScanner">
                    <ScanLine :size="14" />
                    {{ t('components.barcodeScanner.title') }}
                </Button>
                <Button v-if="canVisit('products.create')" variant="default" size="sm" as="Link" :href="route('products.create')">
                    <Plus :size="14" />
                    {{ t('products.addProduct') }}
                </Button>
            </template>
        </PageHeader>

        <!-- Filters -->
        <TableFilters class="mt-6">
            <template #quick>
                <form class="table-quick-search" @submit.prevent="searchProducts">
                    <label for="search" class="sr-only">{{ t('products.searchProducts') }}</label>
                    <Search :size="15" aria-hidden="true" />
                    <input id="search" v-model="search" type="search" :placeholder="t('products.searchPlaceholder')" />
                    <button type="submit" class="ds-focus-ring" :aria-label="t('common.search')"><Search :size="15" aria-hidden="true" /></button>
                </form>
            </template>
            <form @submit.prevent="searchProducts" class="space-y-4">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <label for="category" class="mb-1 block text-xs font-medium text-text-secondary">{{ t('products.category') }}</label>
                        <select id="category" v-model="category" :class="selectClass">
                            <option value="">{{ t('products.allCategories') }}</option>
                            <option v-for="cat in categories" :key="cat.id" :value="cat.id">{{ cat.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="location" class="mb-1 block text-xs font-medium text-text-secondary">{{ t('products.location') }}</label>
                        <select id="location" v-model="location" :class="selectClass">
                            <option value="">{{ t('products.allLocations') }}</option>
                            <option v-for="loc in locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                        </select>
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <Button type="submit" variant="default" size="sm"><Search :size="14" />{{ t('common.search') }}</Button>
                    <Button type="button" variant="secondary" size="sm" @click="clearFilters">{{ t('common.clearFilters') }}</Button>
                </div>
            </form>
        </TableFilters>

        <PluginSlot slot="before-table" :components="pluginComponents?.beforeTable" />

        <!-- Bulk actions bar -->
        <div v-if="selectedProducts.length > 0" class="sticky top-12 z-30 mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-brand/20 bg-brand-soft p-3">
            <div class="flex items-center gap-3">
                <span class="text-sm font-medium text-text-primary">{{ t('products.index.selectedCount', { count: selectedProducts.length }, selectedProducts.length) }}</span>
                <button @click="selectedProducts = []" class="text-xs text-text-tertiary hover:text-text-primary">{{ t('common.clearSelection') }}</button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <Button variant="default" size="sm" @click="printSelectedBarcodes"><Barcode :size="14" />{{ t('products.printBarcodes') }}</Button>
                <Button variant="secondary" size="sm" @click="printSelectedQrLabels"><QrCode :size="14" />{{ t('products.printQrLabels') }}</Button>
                <Button variant="secondary" size="sm" :disabled="bulkProcessing" @click="showBulkCategoryModal = true">{{ t('products.bulk.changeCategory') }}</Button>
                <Button variant="secondary" size="sm" :disabled="bulkProcessing" @click="openBulkPriceModal">{{ t('products.bulk.adjustPrice') }}</Button>
                <Button variant="secondary" size="sm" :disabled="bulkProcessing" @click="bulkExport">{{ t('common.export') }}</Button>
                <Button variant="danger" size="sm" :disabled="bulkProcessing" @click="bulkDelete"><Trash2 :size="14" />{{ t('common.delete') }}</Button>
            </div>
        </div>

        <!-- Products table -->
        <TableViewport :empty="!products.data?.length" class="mt-4 w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-raised">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-border-subtle">
                        <th class="w-10 px-4 py-2.5">
                            <input :aria-label="t('common.selectAll')" type="checkbox" :checked="selectAll" @change="toggleSelectAll" class="rounded border-border-strong bg-surface-canvas text-brand focus:ring-brand" />
                        </th>
                        <th :class="thClass">{{ t('products.productCol') }}</th>
                        <th :class="thClass">{{ t('products.skuBarcode') }}</th>
                        <th :class="thClass">{{ t('products.category') }}</th>
                        <th :class="thClass">{{ t('products.location') }}</th>
                        <th :class="[thClass, 'text-end']">{{ t('products.stock') }}</th>
                        <th :class="[thClass, 'text-end']">{{ t('common.price') }}</th>
                        <th :class="[thClass, 'text-end']">{{ t('common.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="product in products.data" :key="product.id" class="border-b border-border-subtle transition-colors last:border-b-0 hover:bg-surface-overlay">
                        <td class="px-4 py-3">
                            <input type="checkbox" :aria-label="product.display_name ?? product.name" :checked="isSelected(product.id)" @change="toggleSelect(product.id)" class="rounded border-border-strong bg-surface-canvas text-brand focus:ring-brand" />
                        </td>
                        <td class="cell-wrap px-4 py-3">
                            <div class="flex items-center gap-3">
                                <ProductThumb :product="product" :size="36" />
                                <div class="min-w-0 flex-1">
                                    <Link :href="route('products.show', product.id)" class="font-medium text-text-primary hover:text-brand"><bdi>{{ product.display_name ?? product.name }}</bdi></Link>
                                    <p v-if="product.description" class="record-secondary truncate-fluid text-xs text-text-tertiary" :title="product.description">{{ product.description }}</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-mono text-xs text-text-secondary">{{ product.sku }}</p>
                            <p v-if="product.barcode" class="font-mono text-xs text-text-tertiary">{{ product.barcode }}</p>
                        </td>
                        <td class="px-4 py-3"><span class="record-relation">{{ product.category?.name || t('common.na') }}</span></td>
                        <td class="px-4 py-3"><span class="record-relation">{{ product.location?.name || t('common.na') }}</span></td>
                        <td class="px-4 py-3 text-end">
                            <template v-if="product.type === 'kit'">
                            <p class="whitespace-nowrap text-xs font-medium tabular-nums text-text-primary">{{ t('products.kit.canMake', { count: kitAvailable?.[product.id] ?? 0 }) }}</p>
                            <p v-if="kitLimitedBy?.[product.id]" class="ms-auto max-w-40 truncate text-[11px] text-text-tertiary" :title="kitLimitedByLabel(product.id)" data-testid="kit-limited-by">{{ kitLimitedByLabel(product.id) }}</p>
                            </template>
                            <template v-else>
                            <div class="flex items-center justify-end gap-1">
                                <span :class="['font-medium tabular-nums', isLowStock(product) ? 'text-status-danger' : 'text-text-primary']">{{ onHand(product) }}</span>
                                <AlertTriangle v-if="isLowStock(product)" :size="14" class="text-status-danger" />
                            </div>
                            <p class="whitespace-nowrap text-[11px] text-text-tertiary">{{ t('products.min', { count: product.min_stock }) }}</p>
                            </template>
                        </td>
                        <td class="px-4 py-3 text-end font-medium tabular-nums text-text-primary">{{ formatCurrency(product.display_price ?? product.price, product.currency) }}</td>
                        <td class="px-4 py-3">
                            <div class="record-row-actions flex items-center justify-end gap-1">
                                <Link :href="route('products.show', product.id)" class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-sunken hover:text-brand" :title="t('common.view')"><Eye :size="16" /></Link>
                                <button v-if="product.barcode || product.sku" @click="printBarcode(product.id)" class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-sunken hover:text-text-primary" :title="t('products.printBarcode')"><Barcode :size="16" /></button>
                                <button v-if="hasPermission('create_products')" @click="duplicateProduct(product)" :disabled="duplicating" class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-sunken hover:text-status-warning" :title="t('products.duplicate')"><Copy :size="16" /></button>
                                <Link v-if="canVisit('products.edit')" :href="route('products.edit', product.id)" class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-sunken hover:text-status-success" :title="t('common.edit')"><Pencil :size="16" /></Link>
                                <button v-if="hasPermission('delete_products')" @click="deleteProduct(product)" class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-sunken hover:text-status-danger" :title="t('common.delete')"><Trash2 :size="16" /></button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>

            <template #footer>
                <div v-if="products.data.length > 0" class="mt-4 flex flex-col items-center justify-between gap-3 sm:flex-row table-pagination">
                    <div class="flex items-center gap-2 text-xs text-text-secondary">
                        <label for="products_per_page" class="sr-only sm:not-sr-only">{{ t('inventoryCleanup.perPage') }}</label>
                        <select id="products_per_page" v-model="perPage" class="h-7 rounded border border-border-subtle bg-surface-canvas py-0 ps-2 pe-7 text-xs ds-focus-ring" :title="t('inventoryCleanup.selectionHint')" @change="searchProducts">
                            <option v-for="size in [15, 25, 50, 100]" :key="size" :value="size">{{ size }}</option>
                        </select>
                    </div>
                    <p class="hidden text-xs text-text-tertiary sm:block">
                        {{ t('common.showing') }} <span class="font-medium text-text-secondary">{{ products.from }}</span>
                        {{ t('common.to') }} <span class="font-medium text-text-secondary">{{ products.to }}</span>
                        {{ t('common.of') }} <span class="font-medium text-text-secondary">{{ products.total }}</span> {{ t('common.results') }}
                    </p>
                    <span class="text-xs text-text-tertiary sm:hidden">{{ products.total }} {{ t('common.results') }}</span>
                    <nav class="inline-flex items-center gap-1">
                        <template v-for="link in products.links" :key="link.label">
                            <Link v-if="link.url" preserve-state preserve-scroll :href="link.url"
                                :class="[
                                    'inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-2.5 text-xs font-medium transition-colors',
                                    link.active ? 'border-brand bg-brand-solid text-brand-solid-foreground' : 'border-border-subtle bg-surface-canvas text-text-secondary hover:bg-surface-overlay',
                                ]"
                                v-html="link.label" />
                            <span role="link" aria-disabled="true" v-else class="inline-flex h-8 min-w-8 cursor-not-allowed items-center justify-center rounded-md border border-border-subtle px-2.5 text-xs text-text-tertiary" v-html="link.label" />
                        </template>
                    </nav>
                </div>
            </template>
            <template #empty>
                <EmptyState
                    :icon="IconInventory"
                    :title="t('products.noProductsFound')"
                    :filtered="Boolean(filters?.search || filters?.category || filters?.location || [true, 1, '1', 'true'].includes(filters?.low_stock))"
                    @clear="clearFilters"
                >
                    <template #actions>
                        <Button v-if="canVisit('products.create')" variant="default" size="md" as="Link" :href="route('products.create')">
                            <Plus :size="14" />
                            {{ t('products.addFirstProduct') }}
                        </Button>
                    </template>
                </EmptyState>
            </template>
        </TableViewport>

        <!-- Pagination -->

        <PluginSlot slot="footer" :components="pluginComponents?.footer" />

        <!-- Bulk Category Modal -->
        <DialogSurface :show="!!(showBulkCategoryModal)" @close="showBulkCategoryModal = false">
            <div v-if="showBulkCategoryModal" class="fixed inset-0 z-50 flex items-center justify-center">
                <div class="fixed inset-0 bg-black/50" @click="showBulkCategoryModal = false"></div>
                <div class="relative mx-4 w-full max-w-md rounded-xl border border-border-subtle bg-surface-raised p-6 shadow-lg">
                    <h3 class="mb-1 text-base font-semibold text-text-primary">{{ t('products.bulk.changeCategory') }}</h3>
                    <p class="mb-4 text-sm text-text-secondary">{{ t('products.bulk.updateCategoryFor', { count: selectedProducts.length }, selectedProducts.length) }}</p>
                    <select :aria-label="t('products.category')" v-model="bulkCategoryId" :class="[selectClass, 'mb-4']">
                        <option value="">{{ t('products.bulk.selectCategory') }}</option>
                        <option v-for="cat in categories" :key="cat.id" :value="cat.id">{{ cat.name }}</option>
                    </select>
                    <div class="flex justify-end gap-2">
                        <Button variant="secondary" size="sm" @click="showBulkCategoryModal = false">{{ t('common.cancel') }}</Button>
                        <Button variant="default" size="sm" :disabled="!bulkCategoryId || bulkProcessing" @click="bulkUpdateCategory">{{ t('products.bulk.updateCategory') }}</Button>
                    </div>
                </div>
            </div>
        </DialogSurface>

        <!-- Bulk Price Modal -->
        <DialogSurface :show="!!(showBulkPriceModal)" @close="showBulkPriceModal = false">
            <div v-if="showBulkPriceModal" class="fixed inset-0 z-50 flex items-center justify-center">
                <div class="fixed inset-0 bg-black/50" @click="showBulkPriceModal = false"></div>
                <div class="relative mx-4 w-full max-w-md rounded-xl border border-border-subtle bg-surface-raised p-6 shadow-lg">
                    <h3 class="mb-1 text-base font-semibold text-text-primary">{{ t('products.bulk.adjustPrice') }}</h3>
                    <p class="mb-4 text-sm text-text-secondary">{{ t('products.bulk.adjustPriceFor', { count: selectedProducts.length }, selectedProducts.length) }}</p>
                    <div class="space-y-4">
                        <div>
                            <label :for="fieldIdPrefix + '-1'" class="mb-1 block text-xs font-medium text-text-secondary">{{ t('products.bulk.adjustmentType') }}</label>
                            <select :id="fieldIdPrefix + '-1'" v-model="bulkPriceType" :class="selectClass">
                                <option value="percentage">{{ t('products.bulk.percentage') }}</option>
                                <option value="fixed">{{ t('products.bulk.fixedAmount') }}</option>
                            </select>
                        </div>
                        <div>
                            <label :for="fieldIdPrefix + '-2'" class="mb-1 block text-xs font-medium text-text-secondary">{{ t('products.bulk.value') }} <span class="text-text-tertiary">{{ t('products.bulk.useNegative') }}</span></label>
                            <input :id="fieldIdPrefix + '-2'" v-model.number="bulkPriceValue" type="number" step="0.01"
                                class="h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary placeholder:text-text-tertiary ds-focus-ring"
                                :placeholder="bulkPriceType === 'percentage' ? t('products.bulk.percentagePlaceholder') : t('products.bulk.fixedPlaceholder')" />
                        </div>
                        <div v-if="Object.keys(bulkPriceErrors).length" role="alert" class="space-y-1 text-xs text-status-danger">
                            <p v-for="message in [...fieldErrors(bulkPriceErrors, 'value'), ...fieldErrors(bulkPriceErrors, 'type'), ...fieldErrors(bulkPriceErrors, 'ids')]" :key="message">{{ message }}</p>
                        </div>
                    </div>
                    <div class="mt-6 flex justify-end gap-2">
                        <Button variant="secondary" size="sm" @click="showBulkPriceModal = false">{{ t('common.cancel') }}</Button>
                        <Button variant="default" size="sm" :disabled="!bulkPriceValue || bulkProcessing" @click="bulkUpdatePrice">{{ t('products.bulk.applyPriceChange') }}</Button>
                    </div>
                </div>
            </div>
        </DialogSurface>

        <!-- Barcode Scanner Modal -->
        <BarcodeScannerModal :show="showScannerModal" @close="closeScanner" @product-found="handleProductFound" @location-found="handleLocationFound" />
    </AppLayout>
</template>
