<script setup>
import { ref, nextTick } from 'vue';
import CurrencyDisplay from '@/Components/CurrencyDisplay.vue';
import {
    Barcode as BarcodeIcon,
    PauseCircle as PauseIcon,
    Percent as PercentIcon,
    Search as SearchIcon,
    ShoppingBag as ShoppingBagIcon,
    Trash2 as TrashIcon,
    UserCheck as UserCheckIcon,
    UserPlus as UserPlusIcon,
} from 'lucide-vue-next';

const props = defineProps({
    cart: {
        type: Array,
        default: () => [],
    },
    totalQuantity: {
        type: Number,
        default: 0,
    },
    parkedCount: {
        type: Number,
        default: 0,
    },
    selectedCustomer: {
        type: Object,
        default: null,
    },
    activeCustomerId: {
        type: [Number, String],
        default: null,
    },
    filteredCustomers: {
        type: Array,
        default: () => [],
    },
    customerSearch: {
        type: String,
        default: '',
    },
    isCustomerDropdownOpen: {
        type: Boolean,
        default: false,
    },
    isAddingCustomer: {
        type: Boolean,
        default: false,
    },
    customerPhoneInput: {
        type: String,
        default: '',
    },
    isSavingCustomer: {
        type: Boolean,
        default: false,
    },
    discountType: {
        type: String,
        default: 'fixed',
    },
    discountValue: {
        type: Number,
        default: 0,
    },
    taxPercent: {
        type: Number,
        default: 0,
    },
    subtotal: {
        type: Number,
        default: 0,
    },
    discountAmount: {
        type: Number,
        default: 0,
    },
    taxAmount: {
        type: Number,
        default: 0,
    },
    roundingDiff: {
        type: Number,
        default: 0,
    },
    calculatedTotal: {
        type: Number,
        default: 0,
    },
    activeWarehouseName: {
        type: String,
        default: 'Default Warehouse',
    },
    applyVat: {
        type: Boolean,
        default: true,
    },
    showSummary: {
        type: Boolean,
        default: true,
    },
});

const emit = defineEmits([
    'update:customerSearch',
    'update:isCustomerDropdownOpen',
    'update:customerPhoneInput',
    'update:discountType',
    'update:discountValue',
    'update:taxPercent',
    'select-customer',
    'enable-add-customer',
    'cancel-add-customer',
    'save-quick-customer',
    'update-qty',
    'set-qty',
    'remove-item',
    'clear-cart',
    'park-cart',
    'open-parked',
    'focus-scan',
    'open-catalog',
]);

const customerSearchInput = ref(null);
const customerPhoneInputRef = ref(null);
const discountInput = ref(null);
const brokenThumbnails = ref(new Set());

function markImageBroken(key) {
    brokenThumbnails.value.add(key);
}

function focusCustomerSearch() {
    nextTick(() => {
        customerSearchInput.value?.focus();
    });
}

function focusCustomerPhone() {
    nextTick(() => {
        customerPhoneInputRef.value?.focus();
    });
}

function focusDiscountInput() {
    nextTick(() => {
        discountInput.value?.focus();
        discountInput.value?.select?.();
    });
}

function handleQuantityInput(item, event) {
    const raw = event?.target?.value;
    emit('set-qty', item, raw);
}

function formatAttributes(attributes) {
    if (!attributes || typeof attributes !== 'object') {
        return '';
    }
    return Object.entries(attributes)
        .filter(([, v]) => v !== null && v !== undefined && String(v).trim() !== '')
        .map(([k, v]) => `${k}: ${v}`)
        .join(' • ');
}

defineExpose({
    focusCustomerSearch,
    focusCustomerPhone,
    focusDiscountInput,
});
</script>

<template>
    <div class="flex-1 flex flex-col min-h-0 bg-white">
        <!-- Customer Association Header (F5 / F8 Directory, F7 Quick Mobile) -->
        <div class="p-2.5 sm:p-3 bg-white border-b border-slate-200 relative z-20 shrink-0">
            <div class="flex items-center justify-between gap-2">
                <!-- Customer Selector -->
                <div v-if="!isAddingCustomer" class="relative flex-1 min-w-0">
                    <button
                        type="button"
                        @click="emit('update:isCustomerDropdownOpen', !isCustomerDropdownOpen)"
                        class="w-full flex items-center justify-between px-3 py-2 bg-slate-50 hover:bg-blue-50/50 border border-slate-200 hover:border-blue-300 rounded-xl text-xs text-left transition shadow-2xs cursor-pointer"
                    >
                        <div class="flex items-center gap-2.5 min-w-0">
                            <div class="w-7 h-7 rounded-lg bg-slate-900 text-teal-400 flex items-center justify-center font-bold text-xs shrink-0">
                                <UserCheckIcon v-if="selectedCustomer" class="w-3.5 h-3.5" />
                                <span v-else>W</span>
                            </div>
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5">
                                    <span class="font-bold text-slate-900 truncate">
                                        {{ selectedCustomer?.name || 'Walk-in Customer' }}
                                    </span>
                                    <kbd class="hidden sm:inline-flex px-1 py-0.2 rounded bg-slate-200/80 text-[9px] font-bold text-slate-600">
                                        F5
                                    </kbd>
                                </div>
                                <div class="text-[10px] text-slate-500 font-mono truncate">
                                    {{ selectedCustomer?.phone || 'Cash Counter Ticket' }}
                                </div>
                            </div>
                        </div>
                        <span class="text-slate-400 text-xs ml-1 shrink-0">&dtrif;</span>
                    </button>

                    <!-- Searchable Customer Dropdown Popover -->
                    <div
                        v-if="isCustomerDropdownOpen"
                        class="absolute top-full left-0 right-0 mt-1.5 bg-white border border-slate-200 rounded-xl shadow-xl p-2 z-50 text-xs"
                    >
                        <div class="relative mb-2">
                            <SearchIcon class="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                ref="customerSearchInput"
                                :value="customerSearch"
                                @input="emit('update:customerSearch', $event.target.value)"
                                type="text"
                                placeholder="Search customer name or phone..."
                                class="w-full bg-slate-50 border border-slate-200 rounded-lg pl-8 pr-2.5 py-1.5 text-xs text-slate-900 focus:border-blue-500 focus:ring-1 focus:ring-blue-500"
                            />
                        </div>
                        <div class="max-h-48 overflow-y-auto space-y-1 custom-scrollbar">
                            <button
                                v-for="c in filteredCustomers"
                                :key="c.id"
                                type="button"
                                @click="emit('select-customer', c)"
                                class="w-full text-left px-2.5 py-1.5 rounded-lg hover:bg-blue-50/60 transition flex items-center justify-between cursor-pointer"
                                :class="c.id === activeCustomerId ? 'bg-blue-50 text-blue-700 font-bold border border-blue-200/60' : 'text-slate-700'"
                            >
                                <span class="truncate">{{ c.name }}</span>
                                <span class="text-[10px] text-slate-400 font-mono ml-2 shrink-0">{{ c.phone }}</span>
                            </button>
                            <div
                                v-if="filteredCustomers.length === 0"
                                class="py-3 text-center text-[11px] text-slate-400"
                            >
                                No matching customer found. Press <kbd class="px-1 rounded bg-slate-100 font-mono">F7</kbd> to quick-add.
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Quick Mobile Number Field (F7) -->
                <div v-else class="flex-1 relative flex items-center gap-1.5">
                    <div class="relative flex-1">
                        <div class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-blue-600">
                            <UserPlusIcon class="w-4 h-4" />
                        </div>
                        <input
                            ref="customerPhoneInputRef"
                            :value="customerPhoneInput"
                            @input="emit('update:customerPhoneInput', $event.target.value)"
                            type="tel"
                            placeholder="Enter customer mobile..."
                            @keydown.enter.prevent="emit('save-quick-customer')"
                            @keydown.esc.prevent="emit('cancel-add-customer')"
                            class="w-full pl-8 pr-2 py-2 rounded-xl border-2 border-blue-500 bg-white text-xs font-mono font-bold text-slate-900 focus:outline-none focus:ring-2 focus:ring-blue-200 transition"
                        />
                    </div>
                    <button
                        @click="emit('save-quick-customer')"
                        type="button"
                        :disabled="!customerPhoneInput.trim() || isSavingCustomer"
                        class="px-2.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold transition disabled:opacity-40 flex items-center justify-center shrink-0 shadow-xs cursor-pointer"
                        title="Save Customer Mobile [Enter]"
                    >
                        <svg v-if="!isSavingCustomer" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                        </svg>
                        <span v-else class="text-[10px]">...</span>
                    </button>
                </div>

                <!-- Quick Mobile Toggle -->
                <button
                    v-if="!isAddingCustomer"
                    @click="emit('enable-add-customer')"
                    type="button"
                    class="px-2.5 py-2 rounded-xl bg-slate-50 hover:bg-teal-50 text-teal-700 hover:text-teal-800 border border-slate-200 hover:border-teal-300 text-xs font-bold transition shrink-0 flex items-center gap-1 shadow-2xs cursor-pointer"
                    title="Add Customer by Mobile [F7]"
                >
                    <UserPlusIcon class="w-3.5 h-3.5" />
                    <span>+ Mobile</span>
                </button>
                <button
                    v-else
                    @click="emit('cancel-add-customer')"
                    type="button"
                    class="px-2.5 py-2 rounded-xl bg-slate-100 hover:bg-rose-50 hover:text-rose-600 text-slate-600 border border-slate-200 text-xs font-bold transition shrink-0 flex items-center justify-center cursor-pointer"
                    title="Cancel [Esc]"
                >
                    <span class="text-sm leading-none">&times;</span>
                </button>
            </div>
        </div>

        <!-- Dark Navy Cart Workspace Sub-Header -->
        <div class="px-3 py-2 bg-slate-900 text-white border-b border-slate-800 flex items-center justify-between gap-2 shrink-0">
            <div class="flex items-center gap-2 min-w-0">
                <ShoppingBagIcon class="w-4 h-4 text-teal-400 shrink-0" />
                <span class="text-xs font-extrabold tracking-wide uppercase text-slate-100 truncate">
                    Active Cart
                </span>
                <span class="px-2 py-0.5 rounded-full bg-blue-600/30 border border-blue-400/40 text-[10px] font-bold font-mono tabular-nums text-blue-200">
                    {{ cart.length }} {{ cart.length === 1 ? 'item' : 'items' }}
                </span>
                <span class="px-2 py-0.5 rounded-full bg-teal-600/30 border border-teal-400/40 text-[10px] font-bold font-mono tabular-nums text-teal-200">
                    {{ totalQuantity }} qty
                </span>
            </div>

            <div class="flex items-center gap-1.5 shrink-0">
                <button
                    type="button"
                    @click="emit('open-parked')"
                    class="px-2 py-1 rounded-lg bg-slate-800 hover:bg-slate-700 border border-slate-700 text-[10px] font-bold text-amber-300 flex items-center gap-1 transition cursor-pointer"
                    title="View Held / Parked Carts [F6]"
                >
                    <PauseIcon class="w-3 h-3" />
                    <span>Held ({{ parkedCount }})</span>
                </button>

                <button
                    type="button"
                    @click="emit('park-cart')"
                    :disabled="cart.length === 0"
                    class="px-2 py-1 rounded-lg bg-amber-500/20 hover:bg-amber-500/30 border border-amber-400/30 text-[10px] font-bold text-amber-200 disabled:opacity-35 transition cursor-pointer"
                    title="Hold Current Cart [F6]"
                >
                    Hold
                </button>

                <button
                    type="button"
                    @click="emit('clear-cart')"
                    :disabled="cart.length === 0"
                    class="px-2 py-1 rounded-lg bg-rose-500/20 hover:bg-rose-500/30 border border-rose-400/30 text-[10px] font-bold text-rose-200 disabled:opacity-35 transition cursor-pointer"
                    title="Clear Cart [Alt+N]"
                >
                    Clear
                </button>
            </div>
        </div>

        <!-- Column Header Strip (Visible when cart has items) -->
        <div
            v-if="cart.length > 0"
            class="px-3 py-1.5 bg-slate-100/90 border-b border-slate-200 grid grid-cols-12 gap-2 text-[10px] font-bold uppercase tracking-wider text-slate-500 shrink-0"
        >
            <div class="col-span-6">Item / SKU / Unit Price</div>
            <div class="col-span-3 text-center">Qty</div>
            <div class="col-span-3 text-right">Subtotal</div>
        </div>

        <!-- Cart Line Items Scrollable Workspace -->
        <div class="flex-1 overflow-y-auto p-2.5 space-y-2 custom-scrollbar bg-slate-50/60 min-h-[140px]">
            <div
                v-for="(item, idx) in cart"
                :key="item.key"
                class="bg-white border rounded-xl p-2.5 shadow-2xs transition"
                :class="[
                    item.stock !== undefined && item.quantity > item.stock
                        ? 'border-rose-400 bg-rose-50/30 ring-1 ring-rose-400'
                        : (item.stock !== undefined && item.quantity >= item.stock ? 'border-amber-300 bg-amber-50/15' : 'border-slate-200/90 hover:border-blue-300')
                ]"
            >
                <div class="grid grid-cols-12 items-start gap-2">
                    <!-- Line Identity (#, Name, Variant, SKU, Unit Price, Avail) -->
                    <div class="col-span-12 sm:col-span-6 flex items-start gap-2 min-w-0">
                        <div class="w-8 h-8 rounded-lg bg-slate-100 border border-slate-200 flex items-center justify-center shrink-0 overflow-hidden text-[10px] font-mono font-bold text-slate-500">
                            <img
                                v-if="item.image_url && !brokenThumbnails.has(item.key)"
                                :src="item.image_url"
                                :alt="item.name"
                                @error="markImageBroken(item.key)"
                                class="w-full h-full object-contain p-0.5"
                            />
                            <span v-else>#{{ idx + 1 }}</span>
                        </div>

                        <div class="min-w-0 flex-1">
                            <div class="font-bold text-xs text-slate-900 leading-snug truncate" :title="item.name">
                                {{ item.name }}
                            </div>

                            <div v-if="item.variant_name" class="mt-0.5 flex items-center gap-1 flex-wrap">
                                <span class="inline-flex items-center px-1.5 py-0.2 rounded bg-blue-50 text-blue-700 border border-blue-200 text-[10px] font-bold truncate max-w-full">
                                    {{ item.variant_name }}
                                </span>
                                <span
                                    v-if="formatAttributes(item.attributes)"
                                    class="text-[10px] text-slate-500 truncate"
                                >
                                    {{ formatAttributes(item.attributes) }}
                                </span>
                            </div>

                            <div class="flex items-center flex-wrap gap-x-2 gap-y-0.5 text-[10px] text-slate-500 font-mono mt-0.5">
                                <span class="text-slate-600">{{ item.sku || 'NO-SKU' }}</span>
                                <span>&bull;</span>
                                <span class="text-emerald-700 font-bold">
                                    <CurrencyDisplay :amount="item.unit_price" />/{{ item.unit || 'pcs' }}
                                </span>
                                <span
                                    v-if="item.stock !== undefined"
                                    class="font-sans px-1 rounded text-[9px] font-bold"
                                    :class="item.quantity >= item.stock ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600'"
                                    title="Aggregated catalog availability; warehouse stock checked at sale completion"
                                >
                                    Avail: {{ item.stock }}
                                </span>
                            </div>

                            <div v-if="item.warranty_days > 0" class="text-[10px] text-teal-700 font-semibold mt-0.5">
                                Warranty: {{ item.warranty_days }}d
                            </div>
                        </div>
                    </div>

                    <!-- Quantity Stepper -->
                    <div class="col-span-6 sm:col-span-3 flex items-center justify-start sm:justify-center">
                        <div class="flex items-center gap-0.5 bg-slate-50 border border-slate-200 rounded-lg p-0.5">
                            <button
                                @click="emit('update-qty', item, -1)"
                                type="button"
                                class="w-6 h-6 rounded flex items-center justify-center text-slate-700 hover:bg-slate-200 font-bold text-xs transition cursor-pointer"
                                title="Decrease quantity"
                            >
                                -
                            </button>
                            <input
                                :value="item.quantity"
                                @change="handleQuantityInput(item, $event)"
                                @blur="handleQuantityInput(item, $event)"
                                type="number"
                                step="1"
                                min="1"
                                :max="item.stock"
                                class="w-10 text-center bg-transparent border-0 p-0 text-xs font-bold font-mono tabular-nums text-slate-900 focus:ring-0"
                            />
                            <button
                                @click="emit('update-qty', item, 1)"
                                :disabled="item.stock !== undefined && item.quantity >= item.stock"
                                type="button"
                                class="w-6 h-6 rounded flex items-center justify-center text-slate-700 hover:bg-slate-200 disabled:opacity-30 disabled:cursor-not-allowed font-bold text-xs transition cursor-pointer"
                                :title="item.stock !== undefined && item.quantity >= item.stock ? `Limit of ${item.stock} reached` : 'Increase quantity'"
                            >
                                +
                            </button>
                        </div>
                    </div>

                    <!-- Line Subtotal & Remove -->
                    <div class="col-span-6 sm:col-span-3 text-right flex flex-col items-end justify-between">
                        <div class="font-extrabold text-xs text-slate-900 font-mono tabular-nums">
                            <CurrencyDisplay :amount="item.quantity * item.unit_price" />
                        </div>
                        <button
                            @click="emit('remove-item', idx)"
                            type="button"
                            class="mt-1 inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-semibold text-rose-600 hover:bg-rose-50 hover:text-rose-700 transition cursor-pointer"
                            title="Remove item from cart"
                        >
                            <TrashIcon class="w-3 h-3" />
                            <span>Remove</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Empty Cart State -->
            <div
                v-if="cart.length === 0"
                class="h-full flex flex-col items-center justify-center text-center p-5 text-slate-500"
            >
                <div class="w-12 h-12 rounded-2xl bg-slate-900 text-teal-400 flex items-center justify-center mb-2.5 shadow-sm">
                    <ShoppingBagIcon class="w-6 h-6" />
                </div>
                <p class="text-xs font-extrabold text-slate-800">Cart is Empty &mdash; Counter Ready</p>
                <p class="text-[11px] text-slate-500 mt-1 max-w-[260px]">
                    Click catalog products, scan a barcode (<kbd class="px-1 rounded bg-white border border-slate-200 font-mono text-[10px]">F2</kbd>), or search full catalog (<kbd class="px-1 rounded bg-white border border-slate-200 font-mono text-[10px]">F3</kbd>).
                </p>
                <div class="mt-3 flex flex-wrap items-center justify-center gap-1.5">
                    <button
                        type="button"
                        @click="emit('focus-scan')"
                        class="px-2.5 py-1.5 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-[11px] font-bold flex items-center gap-1 transition cursor-pointer"
                    >
                        <BarcodeIcon class="w-3.5 h-3.5 text-teal-400" />
                        <span>Scan [F2]</span>
                    </button>
                    <button
                        type="button"
                        @click="emit('open-catalog')"
                        class="px-2.5 py-1.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white text-[11px] font-bold flex items-center gap-1 transition cursor-pointer"
                    >
                        <SearchIcon class="w-3.5 h-3.5" />
                        <span>Catalog [F3]</span>
                    </button>
                    <button
                        v-if="parkedCount > 0"
                        type="button"
                        @click="emit('open-parked')"
                        class="px-2.5 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 border border-amber-300 text-amber-800 text-[11px] font-bold flex items-center gap-1 transition cursor-pointer"
                    >
                        <PauseIcon class="w-3.5 h-3.5" />
                        <span>Resume ({{ parkedCount }})</span>
                    </button>
                </div>
            </div>
        </div>

        <!-- Discount, Tax & Optional Financial Ticket Summary -->
        <div class="p-2.5 sm:p-3 bg-white border-t border-slate-200 space-y-2 text-xs shrink-0">
            <!-- Discount (F4) & VAT/Tax Row -->
            <div class="grid grid-cols-2 gap-2" :class="{ 'pb-2 border-b border-slate-100': showSummary }">
                <div>
                    <div class="flex items-center justify-between text-[11px] text-slate-600 mb-1">
                        <span class="font-bold flex items-center gap-1">
                            <PercentIcon class="w-3 h-3 text-blue-600" />
                            <span>Discount</span>
                            <kbd class="px-1 rounded bg-slate-100 border border-slate-200 text-[9px] font-mono">F4</kbd>
                        </span>
                        <div class="flex items-center gap-0.5 font-bold">
                            <button
                                type="button"
                                @click="emit('update:discountType', 'fixed')"
                                class="px-1.5 py-0.2 rounded text-[10px] cursor-pointer transition"
                                :class="discountType === 'fixed' ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'"
                            >
                                &#2547;
                            </button>
                            <button
                                type="button"
                                @click="emit('update:discountType', 'percent')"
                                class="px-1.5 py-0.2 rounded text-[10px] cursor-pointer transition"
                                :class="discountType === 'percent' ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'"
                            >
                                %
                            </button>
                        </div>
                    </div>
                    <input
                        ref="discountInput"
                        :value="discountValue"
                        @input="emit('update:discountValue', Math.max(0, Number($event.target.value) || 0))"
                        type="number"
                        min="0"
                        step="any"
                        class="w-full bg-slate-50 border border-slate-200 rounded-lg px-2.5 py-1 text-xs text-slate-900 font-mono tabular-nums font-bold focus:border-blue-500 focus:ring-1 focus:ring-blue-500"
                    />
                </div>

                <div>
                    <div class="flex items-center justify-between text-[11px] font-bold text-slate-600 mb-1">
                        <span>VAT / Tax (%)</span>
                        <span v-if="!applyVat" class="text-[9px] px-1.5 py-0.2 rounded bg-slate-100 text-slate-500 font-semibold">Off</span>
                    </div>
                    <input
                        :value="taxPercent"
                        @input="emit('update:taxPercent', Math.max(0, Number($event.target.value) || 0))"
                        :disabled="!applyVat"
                        type="number"
                        min="0"
                        step="any"
                        class="w-full bg-slate-50 border border-slate-200 rounded-lg px-2.5 py-1 text-xs text-slate-900 font-mono tabular-nums font-bold focus:border-blue-500 focus:ring-1 focus:ring-blue-500 disabled:opacity-50"
                    />
                </div>
            </div>

            <!-- Summary Breakdown Lines (Rendered inline only when showSummary is true) -->
            <template v-if="showSummary">
                <div class="space-y-1 text-xs text-slate-500">
                    <div class="flex justify-between">
                        <span>Subtotal ({{ cart.length }} items &bull; {{ totalQuantity }} qty):</span>
                        <span class="font-bold text-slate-800 font-mono tabular-nums"><CurrencyDisplay :amount="subtotal" /></span>
                    </div>
                    <div v-if="discountAmount > 0" class="flex justify-between text-emerald-600 font-semibold">
                        <span>Discount ({{ discountType === 'percent' ? `${discountValue}%` : 'Fixed' }}):</span>
                        <span class="font-mono tabular-nums">-<CurrencyDisplay :amount="discountAmount" /></span>
                    </div>
                    <div v-if="taxAmount > 0" class="flex justify-between text-slate-600">
                        <span>VAT / Tax ({{ taxPercent }}%):</span>
                        <span class="font-mono tabular-nums">+<CurrencyDisplay :amount="taxAmount" /></span>
                    </div>
                    <div v-if="roundingDiff !== 0" class="flex justify-between text-[10px] text-slate-400">
                        <span>Rounding adjustment:</span>
                        <span class="font-mono tabular-nums">{{ roundingDiff > 0 ? '+' : '' }}{{ roundingDiff.toFixed(2) }}</span>
                    </div>
                </div>

                <!-- Net Payable Summary Banner -->
                <div class="p-2.5 rounded-xl bg-slate-900 text-white flex items-center justify-between shadow-xs">
                    <div>
                        <span class="text-[10px] uppercase font-bold text-teal-400 tracking-wider block">Net Payable</span>
                        <span class="text-[10px] text-slate-300 font-medium">
                            {{ activeWarehouseName }} &bull; {{ cart.length }} items ({{ totalQuantity }} qty)
                        </span>
                    </div>
                    <div class="text-xl font-black text-emerald-400 font-mono tabular-nums">
                        <CurrencyDisplay :amount="calculatedTotal" />
                    </div>
                </div>
            </template>
        </div>
    </div>
</template>
