<script setup>
import { ref, computed, watch, nextTick } from 'vue';
import Modal from '@/Components/Modal.vue';
import CurrencyDisplay from '@/Components/CurrencyDisplay.vue';
import {
    AlertCircle,
    Barcode,
    CheckCircle2,
    Layers,
    Package,
    RefreshCw,
    Search,
    Warehouse,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    open: {
        type: Boolean,
        default: false,
    },
    products: {
        type: Array,
        default: () => [],
    },
    categories: {
        type: Array,
        default: () => [],
    },
    brands: {
        type: Array,
        default: () => [],
    },
    initialQuery: {
        type: String,
        default: '',
    },
    activeWarehouseName: {
        type: String,
        default: 'Default Warehouse',
    },
    isLoading: {
        type: Boolean,
        default: false,
    },
    errorMessage: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['update:open', 'select-product', 'refresh-catalog']);

const modalSearchQuery = ref('');
const modalCategory = ref('all');
const modalBrand = ref('all');
const focusedIndex = ref(0);
const failedImages = ref(new Set());
const searchInputRef = ref(null);
const rowRefs = ref([]);

function closeModal() {
    emit('update:open', false);
}

function onImageError(id) {
    failedImages.value.add(id);
}

function hasValidImage(p) {
    return Boolean(p.image_url) && !failedImages.value.has(p.id);
}

const filteredItems = computed(() => {
    let list = props.products || [];

    if (modalCategory.value !== 'all') {
        const catId = parseInt(modalCategory.value, 10);
        list = list.filter((p) => Number(p.category_id) === catId);
    }

    if (modalBrand.value !== 'all') {
        list = list.filter((p) => p.brand_name === modalBrand.value);
    }

    const q = modalSearchQuery.value.trim().toLowerCase();
    if (q) {
        list = list.filter((p) => {
            if (p.name && p.name.toLowerCase().includes(q)) return true;
            if (p.sku && p.sku.toLowerCase().includes(q)) return true;
            if (p.barcode && p.barcode.toLowerCase().includes(q)) return true;
            if (p.category_name && p.category_name.toLowerCase().includes(q)) return true;
            if (p.brand_name && p.brand_name.toLowerCase().includes(q)) return true;
            if (Array.isArray(p.variants)) {
                return p.variants.some(
                    (v) =>
                        (v.sku && v.sku.toLowerCase().includes(q)) ||
                        (v.barcode && v.barcode.toLowerCase().includes(q)) ||
                        (v.name && v.name.toLowerCase().includes(q))
                );
            }
            return false;
        });
    }

    return list;
});

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            modalSearchQuery.value = props.initialQuery || '';
            modalCategory.value = 'all';
            modalBrand.value = 'all';
            focusedIndex.value = 0;
            nextTick(() => {
                searchInputRef.value?.focus();
                searchInputRef.value?.select?.();
            });
        }
    }
);

watch(filteredItems, (list) => {
    if (list.length === 0) {
        focusedIndex.value = -1;
    } else if (focusedIndex.value < 0 || focusedIndex.value >= list.length) {
        focusedIndex.value = 0;
    }
});

function scrollFocusedIntoView() {
    nextTick(() => {
        const el = rowRefs.value[focusedIndex.value];
        if (el && typeof el.scrollIntoView === 'function') {
            el.scrollIntoView({ block: 'nearest' });
        }
    });
}

function handleCatalogKeydown(e) {
    if (!props.open) return;

    if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (filteredItems.value.length === 0) return;
        focusedIndex.value = (focusedIndex.value + 1) % filteredItems.value.length;
        scrollFocusedIntoView();
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (filteredItems.value.length === 0) return;
        focusedIndex.value =
            (focusedIndex.value - 1 + filteredItems.value.length) % filteredItems.value.length;
        scrollFocusedIntoView();
    } else if (e.key === 'Enter') {
        const tag = e.target?.tagName?.toLowerCase() || '';
        if (tag === 'select') return;
        if (focusedIndex.value >= 0 && focusedIndex.value < filteredItems.value.length) {
            e.preventDefault();
            e.stopPropagation();
            selectItem(filteredItems.value[focusedIndex.value]);
        }
    }
}

function selectItem(product) {
    emit('select-product', product);
    closeModal();
}

function resetFilters() {
    modalSearchQuery.value = '';
    modalCategory.value = 'all';
    modalBrand.value = 'all';
    nextTick(() => searchInputRef.value?.focus());
}
</script>

<template>
    <Modal :show="open" @close="closeModal" max-width="4xl">
        <div
            class="bg-white text-slate-900 rounded-2xl overflow-hidden flex flex-col max-h-[85vh]"
            @keydown="handleCatalogKeydown"
        >
            <!-- DARK NAVY HEADER -->
            <div class="bg-slate-900 text-white px-4 sm:px-5 py-3.5 border-b border-slate-800 flex items-center justify-between gap-3 shrink-0">
                <div class="flex items-center gap-2.5 min-w-0">
                    <div class="w-8 h-8 rounded-lg bg-gradient-to-br from-blue-500 to-teal-500 flex items-center justify-center shrink-0">
                        <Search class="w-4 h-4 text-white" />
                    </div>
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <h3 class="text-sm sm:text-base font-extrabold tracking-tight truncate">
                                Product Catalog Search
                            </h3>
                            <kbd class="px-1.5 py-0.5 rounded bg-slate-800 border border-slate-700 text-blue-400 font-mono text-[10px] font-bold">
                                F3
                            </kbd>
                        </div>
                        <p class="text-[11px] text-slate-400 flex items-center gap-2 mt-0.5 truncate">
                            <span>Use <strong class="text-slate-200">&uarr; / &darr;</strong> to navigate, <strong class="text-teal-300">Enter</strong> to select, <strong class="text-slate-200">Esc</strong> to close</span>
                        </p>
                    </div>
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    <button
                        type="button"
                        @click="emit('refresh-catalog')"
                        :disabled="isLoading"
                        class="px-2.5 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-200 border border-slate-700 text-[11px] font-semibold flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50"
                        title="Reload catalog from server"
                    >
                        <RefreshCw class="w-3.5 h-3.5 text-teal-400" :class="{ 'animate-spin': isLoading }" />
                        <span class="hidden sm:inline">Refresh</span>
                    </button>
                    <button
                        type="button"
                        @click="closeModal"
                        class="p-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white transition cursor-pointer"
                        title="Close [Esc]"
                    >
                        <X class="w-4 h-4" />
                    </button>
                </div>
            </div>

            <!-- SEARCH & FILTER TOOLBAR -->
            <div class="p-3 sm:p-4 bg-slate-50 border-b border-slate-200 space-y-2.5 shrink-0">
                <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                    <div class="relative flex-1 min-w-0">
                        <Search class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            ref="searchInputRef"
                            v-model="modalSearchQuery"
                            type="text"
                            placeholder="Search by Product Name, SKU, Barcode, Category, or Brand..."
                            class="w-full bg-white border border-slate-300 focus:border-blue-500 focus:ring-1 focus:ring-blue-500 rounded-xl pl-9 pr-8 py-2 text-xs sm:text-sm text-slate-900 placeholder:text-slate-400 font-medium"
                        />
                        <button
                            v-if="modalSearchQuery"
                            type="button"
                            @click="modalSearchQuery = ''; searchInputRef?.focus()"
                            class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                        >
                            <X class="w-4 h-4" />
                        </button>
                    </div>

                    <select
                        v-if="brands.length > 0"
                        v-model="modalBrand"
                        class="bg-white border border-slate-300 focus:border-blue-500 focus:ring-1 focus:ring-blue-500 rounded-xl px-3 py-2 text-xs font-semibold text-slate-700 sm:w-44"
                    >
                        <option value="all">All Brands ({{ brands.length }})</option>
                        <option v-for="b in brands" :key="b.id" :value="b.name">{{ b.name }}</option>
                    </select>
                </div>

                <!-- Category Pills + Warehouse Context Banner -->
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-1.5 overflow-x-auto pb-0.5 text-xs flex-1 min-w-0">
                        <button
                            type="button"
                            @click="modalCategory = 'all'"
                            class="px-2.5 py-1 rounded-lg font-bold whitespace-nowrap transition cursor-pointer"
                            :class="modalCategory === 'all' ? 'bg-blue-600 text-white shadow-xs' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-100'"
                        >
                            All ({{ products.length }})
                        </button>
                        <button
                            v-for="cat in categories"
                            :key="cat.id"
                            type="button"
                            @click="modalCategory = cat.id"
                            class="px-2.5 py-1 rounded-lg font-semibold whitespace-nowrap transition cursor-pointer"
                            :class="modalCategory === cat.id ? 'bg-blue-600 text-white shadow-xs' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-100'"
                        >
                            {{ cat.name }}
                        </button>
                    </div>

                    <div
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-teal-50 border border-teal-200 text-teal-800 text-[11px] font-semibold shrink-0"
                        title="Tenant-wide catalog available qty is shown below; exact selected warehouse stock is validated server-side at checkout."
                    >
                        <Warehouse class="w-3.5 h-3.5 text-teal-600" />
                        <span>{{ activeWarehouseName }}</span>
                    </div>
                </div>

                <!-- Error Banner -->
                <div
                    v-if="errorMessage"
                    class="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-xs font-semibold flex items-center gap-2"
                >
                    <AlertCircle class="w-4 h-4 shrink-0" />
                    <span>{{ errorMessage }}</span>
                </div>
            </div>

            <!-- LOADING / TABLE RESULTS / EMPTY STATE -->
            <div class="flex-1 overflow-y-auto bg-white">
                <div v-if="isLoading" class="py-16 flex flex-col items-center justify-center text-slate-500 text-xs gap-2">
                    <RefreshCw class="w-7 h-7 text-blue-600 animate-spin" />
                    <span class="font-semibold">Refreshing product catalog...</span>
                </div>

                <table v-else-if="filteredItems.length > 0" class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50 sticky top-0 z-10 text-[10px] uppercase tracking-wider text-slate-500 font-bold border-b border-slate-200">
                        <tr>
                            <th class="px-4 py-2.5 text-left">Product</th>
                            <th class="px-3 py-2.5 text-left">SKU / Barcode</th>
                            <th class="px-3 py-2.5 text-left hidden md:table-cell">Category / Brand</th>
                            <th class="px-3 py-2.5 text-right">Catalog Avail.</th>
                            <th class="px-3 py-2.5 text-right">Price</th>
                            <th class="px-4 py-2.5 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr
                            v-for="(p, idx) in filteredItems"
                            :key="p.id"
                            :ref="(el) => { if (el) rowRefs[idx] = el; }"
                            @click="selectItem(p)"
                            @mouseenter="focusedIndex = idx"
                            class="transition cursor-pointer"
                            :class="focusedIndex === idx ? 'bg-blue-50/90 ring-1 ring-inset ring-blue-400' : 'hover:bg-slate-50'"
                        >
                            <td class="px-4 py-2.5">
                                <div class="flex items-center gap-2.5">
                                    <div class="w-10 h-10 rounded-lg bg-slate-100 border border-slate-200 flex items-center justify-center overflow-hidden shrink-0">
                                        <img
                                            v-if="hasValidImage(p)"
                                            :src="p.image_url"
                                            :alt="p.name"
                                            @error="onImageError(p.id)"
                                            class="w-full h-full object-contain p-0.5"
                                        />
                                        <Package v-else class="w-4 h-4 text-slate-400" />
                                    </div>
                                    <div class="min-w-0">
                                        <div class="font-bold text-slate-900 truncate max-w-[200px] sm:max-w-[260px]">
                                            {{ p.name }}
                                        </div>
                                        <div class="flex items-center gap-1.5 mt-0.5 text-[10px]">
                                            <span
                                                v-if="p.has_variants && p.variants?.length"
                                                class="px-1.5 py-0.2 rounded bg-blue-50 text-blue-700 border border-blue-200 font-bold inline-flex items-center gap-1"
                                            >
                                                <Layers class="w-2.5 h-2.5" />
                                                {{ p.variants.length }} Variants
                                            </span>
                                            <span v-if="p.warranty_days > 0" class="text-teal-700 font-semibold">
                                                {{ p.warranty_days }}d Warranty
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </td>

                            <td class="px-3 py-2.5 font-mono text-[11px] text-slate-600">
                                <div class="font-bold text-slate-800">{{ p.sku }}</div>
                                <div v-if="p.barcode" class="text-[10px] text-slate-400 flex items-center gap-1">
                                    <Barcode class="w-3 h-3" />
                                    {{ p.barcode }}
                                </div>
                            </td>

                            <td class="px-3 py-2.5 hidden md:table-cell text-slate-600">
                                <div class="font-semibold">{{ p.category_name }}</div>
                                <div v-if="p.brand_name" class="text-[10px] text-blue-600 font-semibold">{{ p.brand_name }}</div>
                            </td>

                            <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                <span
                                    class="px-2 py-0.5 rounded-full font-mono font-bold text-[10px]"
                                    :class="p.stock > 0 ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200'"
                                    title="Aggregated catalog availability across active tenant warehouses; exact warehouse stock verified server-side on checkout"
                                >
                                    {{ p.stock > 0 ? `${p.stock} ${p.unit || 'pcs'}` : 'Out of Stock' }}
                                </span>
                            </td>

                            <td class="px-3 py-2.5 text-right font-mono font-extrabold text-slate-900 whitespace-nowrap">
                                <CurrencyDisplay :amount="p.unit_price" />
                            </td>

                            <td class="px-4 py-2.5 text-right whitespace-nowrap">
                                <button
                                    type="button"
                                    @click.stop="selectItem(p)"
                                    class="px-2.5 py-1 rounded-lg font-bold text-[11px] inline-flex items-center gap-1 transition cursor-pointer"
                                    :class="p.stock > 0 ? 'bg-teal-600 hover:bg-teal-500 text-white shadow-2xs' : 'bg-slate-200 text-slate-600 hover:bg-slate-300'"
                                >
                                    <CheckCircle2 v-if="focusedIndex === idx" class="w-3 h-3" />
                                    <span>{{ p.has_variants ? 'Variants' : 'Select' }}</span>
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <!-- Empty State -->
                <div v-else class="py-14 px-6 flex flex-col items-center justify-center text-center text-slate-400">
                    <div class="w-12 h-12 rounded-2xl bg-slate-100 border border-slate-200 flex items-center justify-center mb-3 text-slate-400">
                        <Package class="w-6 h-6" />
                    </div>
                    <p class="text-sm font-bold text-slate-700">
                        {{ products.length === 0 ? 'No active products in catalog' : 'No matching products found' }}
                    </p>
                    <p class="text-xs text-slate-500 mt-1">
                        {{ products.length === 0 ? 'Add active products in Inventory first.' : 'Try another name, SKU, barcode, category, or brand.' }}
                    </p>
                    <button
                        v-if="modalSearchQuery || modalCategory !== 'all' || modalBrand !== 'all'"
                        type="button"
                        @click="resetFilters"
                        class="mt-3 px-3 py-1.5 rounded-lg bg-blue-600 hover:bg-blue-500 text-white text-xs font-bold transition cursor-pointer"
                    >
                        Reset Search &amp; Filters
                    </button>
                </div>
            </div>

            <!-- FOOTER NOTE -->
            <div class="px-4 py-2.5 bg-slate-50 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500 shrink-0">
                <span>Showing <strong class="text-slate-800">{{ filteredItems.length }}</strong> of {{ products.length }} products</span>
                <span class="text-[10px] text-slate-400">
                    Stock counts reflect tenant catalog totals; {{ activeWarehouseName }} stock is enforced server-side on checkout.
                </span>
            </div>
        </div>
    </Modal>
</template>
