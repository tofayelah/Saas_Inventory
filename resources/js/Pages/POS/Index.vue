<script setup>
import { ref, computed, onMounted, onUnmounted, nextTick, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import PosHeader from '@/Components/POS/PosHeader.vue';
import PosCatalogModal from '@/Components/POS/PosCatalogModal.vue';
import PosCartPanel from '@/Components/POS/PosCartPanel.vue';
import PosCheckoutPanel from '@/Components/POS/PosCheckoutPanel.vue';
import PosActionBar from '@/Components/POS/PosActionBar.vue';
import {
    Barcode as BarcodeIcon,
    Camera as CameraIcon,
    RefreshCw as RefreshIcon,
    Search as SearchIcon,
    Warehouse as WarehouseIcon,
} from 'lucide-vue-next';
import Modal from '@/Components/Modal.vue';
import ConfirmationModal from '@/Components/ConfirmationModal.vue';
import CurrencyDisplay from '@/Components/CurrencyDisplay.vue';
import BarcodeCameraModal from '@/Components/BarcodeCameraModal.vue';
import { useBarcodeScanner } from '@/Composables/useBarcodeScanner';
import { playScanSuccess, playScanError } from '@/Utils/sound';
import { generateIdempotencyKey } from '@/Utils/idempotency';
import {
    buildCheckoutPaymentPayload,
    buildSuccessModalOrderState,
    computePaymentSummary,
    resolveAccountForMode,
    sanitizeNonNegativeAmount,
} from '@/Utils/posPaymentPayload';
import {
    computeCartSummaryPreview,
    getScopedPosStorageKeys,
    hydrateCartItems,
    hydrateParkedCarts,
    readScopedStorage,
    reconcileLiveCart,
    removeScopedStorage,
    resolveValidCustomerId,
    serializeCartForStorage,
    serializeParkedCartsForStorage,
    writeScopedStorage,
} from '@/Utils/posCartStorage';
import {
    CHECKOUT_ERROR_TOAST_CATEGORY,
    clearToastByCategory,
    dismissToastState,
    showToastState,
} from '@/Utils/posToastState';
import axios from 'axios';

const props = defineProps({
    warehouses: {
        type: Array,
        default: () => [],
    },
    selectedWarehouseId: {
        type: Number,
        default: 0,
    },
    categories: {
        type: Array,
        default: () => [],
    },
    brands: {
        type: Array,
        default: () => [],
    },
    products: {
        type: Array,
        default: () => [],
    },
    customers: {
        type: Array,
        default: () => [],
    },
    defaultCustomerId: {
        type: Number,
        default: null,
    },
    financialAccounts: {
        type: Array,
        default: () => [],
    },
    recentOrders: {
        type: Array,
        default: () => [],
    },
    nextOrderNumber: {
        type: String,
        default: '#POS-0001',
    },
});

// State
const page = usePage();
const activeWarehouseId = ref(props.selectedWarehouseId || props.warehouses[0]?.id || null);
const selectedCategory = ref('all');
const selectedBrand = ref('all');
const searchQuery = ref('');
const searchInput = ref(null);
const cartPanelRef = ref(null);
const checkoutPanelRef = ref(null);
const isCashierInfoOpen = ref(false);
const isCatalogModalOpen = ref(false);
const isCatalogLoading = ref(false);
const catalogError = ref('');
const focusedGridIndex = ref(-1);
const mobileActiveTab = ref('catalog'); // 'catalog' | 'cart'

const storageKeys = computed(() =>
    getScopedPosStorageKeys(
        page.props.auth?.team?.id ?? page.props.auth?.user?.current_team_id,
        page.props.auth?.user?.id
    )
);

const activeWarehouseName = computed(() =>
    props.warehouses.find((w) => Number(w.id) === Number(activeWarehouseId.value))?.name || 'Default Warehouse'
);

// Toast / Alert Notification System
const toast = ref({
    show: false,
    message: '',
    type: 'error',
    category: 'general',
    timer: null,
    sequence: 0,
});

function showToast(message, type = 'error', category = 'general') {
    showToastState(toast.value, message, type, { category });
}

function dismissToast() {
    dismissToastState(toast.value);
}

// Clock
const currentTime = ref('');
let clockTimer = null;
function updateClock() {
    const now = new Date();
    currentTime.value = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
}

// Customers
const customersList = ref([...props.customers]);
const activeCustomerId = ref(props.defaultCustomerId || (props.customers[0]?.id ?? null));
const customerSearch = ref('');
const isCustomerDropdownOpen = ref(false);

const selectedCustomer = computed(() => {
    return customersList.value.find(c => c.id === activeCustomerId.value) || null;
});

const filteredCustomers = computed(() => {
    if (!customerSearch.value) return customersList.value.slice(0, 30);
    const q = customerSearch.value.toLowerCase();
    return customersList.value.filter(c =>
        c.name.toLowerCase().includes(q) ||
        (c.phone && c.phone.includes(q))
    ).slice(0, 30);
});

function selectCustomer(cust) {
    activeCustomerId.value = cust.id;
    isCustomerDropdownOpen.value = false;
    customerSearch.value = '';
}

// Financial Accounts & Phase 4 Tender State
const paymentMode = ref('cash'); // 'cash' | 'card' | 'mfs' | 'multi'
const selectedAccountId = ref(
    resolveAccountForMode(props.financialAccounts, 'cash', null, true).account?.id ?? null
);
const applyVat = ref(true);
const autoPrint = ref(false);
const cardDetails = ref({ cardType: 'Visa', bankName: '', approvalCode: '' });
const mfsDetails = ref({ provider: 'bKash', senderNumber: '', trxId: '' });
const cashReference = ref('');
const splitLines = ref([]);
let splitLineSeq = 0;

function createDefaultSplitLine(method = 'cash', amount = 0) {
    const resolved = resolveAccountForMode(props.financialAccounts, method, null, true).account;
    return {
        id: ++splitLineSeq,
        payment_method: method,
        financial_account_id: resolved?.id ?? null,
        amount: sanitizeNonNegativeAmount(amount),
        reference: '',
    };
}

function selectPaymentMode(mode) {
    paymentMode.value = mode;
    checkoutError.value = '';

    if (mode === 'multi') {
        if (splitLines.value.length === 0) {
            splitLines.value = [createDefaultSplitLine('cash', calculatedTotal.value)];
        }
        return;
    }

    const { account } = resolveAccountForMode(props.financialAccounts, mode, selectedAccountId.value, true);
    if (account) {
        selectedAccountId.value = account.id;
    }
}

function addSplitLine() {
    const remaining = Math.max(0, Number((calculatedTotal.value - paymentSummary.value.splitAllocated).toFixed(2)));
    const nextMethod = splitLines.value.some((l) => l.payment_method === 'cash') ? 'bkash' : 'cash';
    splitLines.value.push(createDefaultSplitLine(nextMethod, remaining));
}

function removeSplitLine(index) {
    if (splitLines.value.length <= 1) return;
    splitLines.value.splice(index, 1);
}

function updateSplitLine(index, patch) {
    const target = splitLines.value[index];
    if (!target) return;
    Object.assign(target, patch);
}

function fillSplitRemaining(index) {
    const target = splitLines.value[index];
    if (!target) return;
    const otherSum = splitLines.value.reduce(
        (sum, line, i) => (i === index ? sum : sum + sanitizeNonNegativeAmount(line.amount)),
        0
    );
    target.amount = Math.max(0, Number((calculatedTotal.value - otherSum).toFixed(2)));
}

// Cart
const cart = ref([]);
const discountType = ref('fixed'); // 'fixed' or 'percent'
const discountValue = ref(0);
const taxPercent = ref(0);
const shippingCost = ref(0);
const roundToInteger = ref(true);
const tenderedAmount = ref(0);
const notes = ref('');

const totalQuantity = computed(() =>
    Number(cart.value.reduce((acc, it) => acc + (Number(it.quantity) || 0), 0).toFixed(2))
);

// Scoped browser persistence (strictly team + user scoped; never reads unscoped legacy keys)
function loadSavedCart() {
    const keys = storageKeys.value;
    if (!keys) {
        cart.value = [];
        return;
    }

    const stored = readScopedStorage(window.localStorage, keys.cartKey, keys.teamId, keys.userId);
    if (!stored) {
        cart.value = [];
        return;
    }

    const { items, droppedCount, adjustedCount } = hydrateCartItems(stored, props.products);
    cart.value = items;

    if (droppedCount > 0 || adjustedCount > 0) {
        persistCart();
        showToast('Saved cart items were refreshed against live catalog pricing and stock.', 'warning');
    }
}

function persistCart() {
    const keys = storageKeys.value;
    if (!keys) {
        return;
    }

    if (cart.value.length === 0) {
        removeScopedStorage(window.localStorage, keys.cartKey);
        return;
    }

    writeScopedStorage(
        window.localStorage,
        keys.cartKey,
        keys.teamId,
        keys.userId,
        serializeCartForStorage(cart.value)
    );
}

watch(cart, persistCart, { deep: true });

watch(() => props.products, (newProducts) => {
    if (!newProducts || !Array.isArray(newProducts)) return;
    const { items, droppedCount, adjustedCount } = reconcileLiveCart(cart.value, newProducts);
    if (cart.value.length > 0 && (droppedCount > 0 || adjustedCount > 0 || items.length !== cart.value.length)) {
        cart.value = items;
    } else if (items.length > 0) {
        cart.value = items;
    }

    if (parkedCarts.value.length > 0) {
        const reconciledParked = hydrateParkedCarts(
            parkedCarts.value,
            newProducts,
            customersList.value,
            props.defaultCustomerId
        );
        parkedCarts.value = reconciledParked.carts;
        persistParkedCarts();
    }
}, { deep: true });

watch(() => storageKeys.value?.cartKey, (newKey, oldKey) => {
    if (newKey && oldKey && newKey !== oldKey) {
        cart.value = [];
        parkedCarts.value = [];
        loadSavedCart();
        loadParkedCarts();
    }
});

// Filtered Products
const filteredProducts = computed(() => {
    let list = props.products;

    if (selectedCategory.value !== 'all') {
        list = list.filter(p => p.category_id === parseInt(selectedCategory.value));
    }

    if (selectedBrand.value !== 'all') {
        list = list.filter(p => p.brand_name === selectedBrand.value);
    }

    if (searchQuery.value.trim()) {
        const q = searchQuery.value.trim().toLowerCase();
        list = list.filter(p =>
            p.name.toLowerCase().includes(q) ||
            (p.sku && p.sku.toLowerCase().includes(q)) ||
            (p.barcode && p.barcode.toLowerCase().includes(q)) ||
            (p.category_name && p.category_name.toLowerCase().includes(q)) ||
            (p.brand_name && p.brand_name.toLowerCase().includes(q)) ||
            (Array.isArray(p.variants) && p.variants.some(v =>
                (v.sku && v.sku.toLowerCase().includes(q)) ||
                (v.barcode && v.barcode.toLowerCase().includes(q)) ||
                (v.name && v.name.toLowerCase().includes(q))
            ))
        );
    }

    return list;
});

watch(filteredProducts, (list) => {
    if (list.length === 0) {
        focusedGridIndex.value = -1;
    } else if (focusedGridIndex.value >= list.length) {
        focusedGridIndex.value = 0;
    }
});

function refreshCatalog() {
    isCatalogLoading.value = true;
    catalogError.value = '';
    router.reload({
        only: ['products', 'categories', 'brands'],
        preserveState: true,
        preserveScroll: true,
        onError: () => {
            catalogError.value = 'Unable to refresh catalog right now. Please try again.';
            showToast(catalogError.value, 'error');
        },
        onFinish: () => {
            isCatalogLoading.value = false;
        },
    });
}

function resetCatalogFilters() {
    searchQuery.value = '';
    selectedCategory.value = 'all';
    selectedBrand.value = 'all';
    focusedGridIndex.value = -1;
    nextTick(() => searchInput.value?.focus());
}

// Image fallback handler
const failedImages = ref(new Set());
function onImageError(id) {
    failedImages.value.add(id);
}
function hasValidImage(p) {
    return p.image_url && !failedImages.value.has(p.id);
}

// Variant Selection Modal
const isVariantModalOpen = ref(false);
const activeProductForVariant = ref(null);

function openVariantModal(p) {
    activeProductForVariant.value = p;
    isVariantModalOpen.value = true;
}

function selectVariant(p, v) {
    const vStock = Number(v.stock ?? 0);
    if (vStock <= 0) {
        showToast(`Variant '${v.name}' is currently out of stock in this fulfillment store!`, 'error');
        return;
    }
    addToCart(p, v);
    isVariantModalOpen.value = false;
}

// Add to Cart
function handleProductClick(p) {
    if (p.has_variants && p.variants && p.variants.length > 0) {
        openVariantModal(p);
    } else {
        const pStock = Number(p.stock ?? 0);
        if (pStock <= 0) {
            showToast(`'${p.name}' is currently out of stock in this fulfillment store!`, 'error');
            return;
        }
        addToCart(p, null);
    }
}

function addToCart(p, variant = null) {
    const availableStock = Number(variant ? (variant.stock ?? 0) : (p.stock ?? 0));
    const itemName = variant ? `${p.name} (${variant.name})` : p.name;

    if (availableStock <= 0) {
        showToast(`'${itemName}' is currently out of stock!`, 'error');
        return;
    }

    const key = variant ? `${p.id}-v${variant.id}` : `${p.id}-simple`;
    const existing = cart.value.find(item => item.key === key);

    if (existing) {
        if (existing.quantity >= availableStock) {
            showToast(`Cannot add more. Stock limit of ${availableStock} ${existing.unit} reached for '${itemName}'.`, 'error');
            return;
        }
        existing.quantity += 1;
    } else {
        const price = variant ? variant.unit_price : p.unit_price;
        cart.value.push({
            key,
            product_id: p.id,
            product_variant_id: variant ? variant.id : null,
            name: p.name,
            variant_name: variant ? variant.name : null,
            attributes: variant ? variant.attributes : null,
            sku: variant ? variant.sku : p.sku,
            unit_price: price,
            cost_price: p.cost_price,
            quantity: 1,
            warranty_days: p.warranty_days || 0,
            stock: availableStock,
            unit: p.unit || 'pcs',
            image_url: p.image_url,
        });
    }

    if (searchQuery.value) {
        searchQuery.value = '';
    }
}

// Barcode Scanning System (Hardware Laser Guns + Camera)
const isCameraModalOpen = ref(false);
let lastScanGuard = { code: '', timestamp: 0 };

function handleBarcodeScanned(rawCode) {
    if (!rawCode) return;
    const code = rawCode.trim();
    if (!code) return;

    const now = Date.now();
    const normalized = code.toLowerCase();
    if (lastScanGuard.code === normalized && now - lastScanGuard.timestamp < 180) {
        return;
    }
    lastScanGuard = { code: normalized, timestamp: now };

    // 1. Check for exact match against product variants first
    for (const p of props.products) {
        if (p.variants && p.variants.length > 0) {
            const matchedVariant = p.variants.find(v => 
                (v.barcode && v.barcode.toLowerCase() === code.toLowerCase()) ||
                (v.sku && v.sku.toLowerCase() === code.toLowerCase())
            );
            if (matchedVariant) {
                const vStock = Number(matchedVariant.stock ?? 0);
                if (vStock <= 0) {
                    playScanError();
                    showToast(`Variant '${matchedVariant.name}' of '${p.name}' is out of stock in this fulfillment store!`, 'error');
                    return;
                }
                addToCart(p, matchedVariant);
                playScanSuccess();
                showToast(`Scanned & added: ${p.name} (${matchedVariant.name})`, 'success');
                if (searchQuery.value) searchQuery.value = '';
                return;
            }
        }
    }

    // 2. Check for exact match against base products (barcode or SKU)
    const matchedProduct = props.products.find(p => 
        (p.barcode && p.barcode.toLowerCase() === code.toLowerCase()) ||
        (p.sku && p.sku.toLowerCase() === code.toLowerCase())
    );

    if (matchedProduct) {
        if (matchedProduct.has_variants && matchedProduct.variants && matchedProduct.variants.length > 0) {
            playScanSuccess();
            openVariantModal(matchedProduct);
            showToast(`Scanned '${matchedProduct.name}'. Please choose a variant.`, 'warning');
            if (searchQuery.value) searchQuery.value = '';
            return;
        }

        const pStock = Number(matchedProduct.stock ?? 0);
        if (pStock <= 0) {
            playScanError();
            showToast(`'${matchedProduct.name}' is out of stock in this fulfillment store!`, 'error');
            return;
        }

        addToCart(matchedProduct, null);
        playScanSuccess();
        showToast(`Scanned & added: ${matchedProduct.name}`, 'success');
        if (searchQuery.value) searchQuery.value = '';
        return;
    }

    // 3. Not found in catalog
    playScanError();
    showToast(`Unknown barcode '${code}' - item not found in catalog!`, 'error');
}

// Hook up hardware barcode scanner globally on window (USB, Bluetooth, 2.4GHz HID guns)
useBarcodeScanner({
    enabled: computed(() => !isAnyBlockingModalOpen.value),
    onScan: (code) => {
        handleBarcodeScanned(code);
    },
});

function updateQuantity(item, delta) {
    const maxStock = item.stock !== undefined ? Number(item.stock) : Infinity;
    const newQty = Number((item.quantity + delta).toFixed(2));
    const itemName = item.variant_name ? `${item.name} (${item.variant_name})` : item.name;

    if (delta > 0 && newQty > maxStock) {
        showToast(`Cannot increase quantity. Only ${maxStock} ${item.unit} available for '${itemName}'.`, 'error');
        return;
    }

    item.quantity = Math.max(1, newQty);
}

function setItemQuantity(item, rawValue) {
    const parsed = Number(rawValue);
    item.quantity = Number.isFinite(parsed) ? parsed : 1;
    validateItemQuantity(item);
}

function validateItemQuantity(item) {
    const maxStock = item.stock !== undefined ? Number(item.stock) : Infinity;
    const itemName = item.variant_name ? `${item.name} (${item.variant_name})` : item.name;

    if (!item.quantity || item.quantity < 1) {
        item.quantity = 1;
        return;
    }

    if (item.quantity > maxStock) {
        showToast(`Quantity exceeded available stock! Automatically set to maximum (${maxStock} ${item.unit}) for '${itemName}'.`, 'error');
        item.quantity = maxStock;
    }
}

function removeCartItem(index) {
    cart.value.splice(index, 1);
}

const showClearCartModal = ref(false);

function clearCart() {
    if (cart.value.length === 0) return;
    showClearCartModal.value = true;
}

function executeClearCart() {
    cart.value = [];
    discountValue.value = 0;
    taxPercent.value = 0;
    shippingCost.value = 0;
    tenderedAmount.value = 0;
    notes.value = '';
    cardDetails.value = { cardType: 'Visa', bankName: '', approvalCode: '' };
    mfsDetails.value = { provider: 'bKash', senderNumber: '', trxId: '' };
    cashReference.value = '';
    splitLines.value = [];
    checkoutError.value = '';
    removeScopedStorage(window.localStorage, storageKeys.value?.cartKey);
    showClearCartModal.value = false;
}

// Calculations
const subtotal = computed(() => {
    return cart.value.reduce((acc, it) => acc + (it.quantity * it.unit_price), 0);
});

const discountAmount = computed(() => {
    const sub = subtotal.value;
    const val = sanitizeNonNegativeAmount(discountValue.value);
    if (discountType.value === 'percent') {
        return Math.min(sub, (sub * val) / 100);
    }
    return Math.min(sub, val);
});

const taxAmount = computed(() => {
    if (!applyVat.value) {
        return 0;
    }
    const afterDiscount = Math.max(0, subtotal.value - discountAmount.value);
    const pct = sanitizeNonNegativeAmount(taxPercent.value);
    return (afterDiscount * pct) / 100;
});

const calculatedTotal = computed(() => {
    const raw = Math.max(0, subtotal.value - discountAmount.value + taxAmount.value + (parseFloat(shippingCost.value) || 0));
    return roundToInteger.value ? Math.round(raw) : Number(raw.toFixed(2));
});

const roundingDiff = computed(() => {
    const raw = Math.max(0, subtotal.value - discountAmount.value + taxAmount.value + (parseFloat(shippingCost.value) || 0));
    return calculatedTotal.value - raw;
});

const paymentSummary = computed(() =>
    computePaymentSummary({
        subtotal: subtotal.value,
        discountAmount: discountAmount.value,
        taxAmount: taxAmount.value,
        roundingDiff: roundingDiff.value,
        grandTotal: calculatedTotal.value,
        paymentMode: paymentMode.value,
        tenderedAmount: tenderedAmount.value,
        splitLines: splitLines.value,
    })
);

// Park / Hold Cart (strictly team + user scoped; hydrated against live POS props)
const parkedCarts = ref([]);
const isParkedModalOpen = ref(false);

function persistParkedCarts() {
    const keys = storageKeys.value;
    if (!keys) return;

    if (parkedCarts.value.length === 0) {
        removeScopedStorage(window.localStorage, keys.parkedKey);
        return;
    }

    writeScopedStorage(
        window.localStorage,
        keys.parkedKey,
        keys.teamId,
        keys.userId,
        serializeParkedCartsForStorage(parkedCarts.value)
    );
}

function loadParkedCarts() {
    const keys = storageKeys.value;
    if (!keys) {
        parkedCarts.value = [];
        return;
    }

    const stored = readScopedStorage(window.localStorage, keys.parkedKey, keys.teamId, keys.userId);
    if (!stored) {
        parkedCarts.value = [];
        return;
    }

    const { carts, skippedParkedCount, adjustedItemCount } = hydrateParkedCarts(
        stored,
        props.products,
        customersList.value,
        props.defaultCustomerId
    );
    parkedCarts.value = carts;

    if (skippedParkedCount > 0 || adjustedItemCount > 0) {
        persistParkedCarts();
    }
}

function buildParkedSnapshot() {
    const summary = computeCartSummaryPreview(
        cart.value,
        discountType.value,
        discountValue.value,
        taxPercent.value
    );
    const validCustomerId = resolveValidCustomerId(
        activeCustomerId.value,
        customersList.value,
        props.defaultCustomerId
    );
    const customerObj = customersList.value.find((c) => c.id === validCustomerId) || null;

    return {
        id: Date.now(),
        date: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
        items: serializeCartForStorage(cart.value).length > 0
            ? hydrateCartItems(serializeCartForStorage(cart.value), props.products).items
            : [...cart.value],
        item_count: summary.itemCount,
        total_quantity: summary.totalQuantity,
        subtotal: summary.subtotal,
        total: summary.total,
        customer_id: validCustomerId,
        customer_name: customerObj?.name || 'Walk-in Customer',
        discount_type: discountType.value,
        discount_value: Math.max(0, Number(discountValue.value) || 0),
        tax_percent: Math.max(0, Number(taxPercent.value) || 0),
        notes: notes.value || '',
    };
}

function parkCurrentCart() {
    if (cart.value.length === 0) return;

    parkedCarts.value.unshift(buildParkedSnapshot());
    persistParkedCarts();

    cart.value = [];
    discountValue.value = 0;
    taxPercent.value = 0;
    tenderedAmount.value = 0;
    notes.value = '';
    cashReference.value = '';
    splitLines.value = [];
    checkoutError.value = '';
    removeScopedStorage(window.localStorage, storageKeys.value?.cartKey);
}

function restoreParkedCart(park) {
    const { items, droppedCount, adjustedCount } = hydrateCartItems(park?.items, props.products);
    if (items.length === 0) {
        parkedCarts.value = parkedCarts.value.filter((p) => p.id !== park.id);
        persistParkedCarts();
        showToast('Held ticket items are no longer available or out of stock.', 'error');
        return;
    }

    if (cart.value.length > 0) {
        parkedCarts.value.unshift(buildParkedSnapshot());
        showToast('Previous active cart moved to Held tickets before resuming.', 'warning');
    }

    cart.value = items;
    activeCustomerId.value = resolveValidCustomerId(
        park.customer_id,
        customersList.value,
        props.defaultCustomerId
    );
    discountType.value = park.discount_type === 'percent' ? 'percent' : 'fixed';
    discountValue.value = Math.max(0, Number(park.discount_value) || 0);
    taxPercent.value = Math.max(0, Number(park.tax_percent) || 0);
    notes.value = typeof park.notes === 'string' ? park.notes : '';

    parkedCarts.value = parkedCarts.value.filter((p) => p.id !== park.id);
    persistParkedCarts();
    isParkedModalOpen.value = false;

    if (droppedCount > 0 || adjustedCount > 0) {
        showToast('Held cart resumed with live catalog prices & stock limits.', 'warning');
    }
}

function deleteParkedCart(id) {
    parkedCarts.value = parkedCarts.value.filter((p) => p.id !== id);
    persistParkedCarts();
}

// Recent Invoices Modal
const isRecentModalOpen = ref(false);

// Quick Add Customer by Mobile
const isAddingCustomer = ref(false);
const customerPhoneInput = ref('');
const isSavingCustomer = ref(false);

function enableAddingCustomer() {
    isAddingCustomer.value = true;
    isCustomerDropdownOpen.value = false;
    customerPhoneInput.value = '';
    nextTick(() => {
        cartPanelRef.value?.focusCustomerPhone();
    });
}

function cancelAddingCustomer() {
    isAddingCustomer.value = false;
    customerPhoneInput.value = '';
}

function saveQuickCustomerPhone() {
    if (isSavingCustomer.value) return;
    const phone = customerPhoneInput.value.trim();
    if (!phone) return;

    isSavingCustomer.value = true;
    axios.post(route('pos.customer.store'), { phone })
        .then(res => {
            if (res.data.success && res.data.customer) {
                const cust = res.data.customer;
                const exists = customersList.value.find(c => c.id === cust.id);
                if (!exists) {
                    customersList.value.unshift(cust);
                }
                activeCustomerId.value = cust.id;
                isAddingCustomer.value = false;
                customerPhoneInput.value = '';
            }
        })
        .catch(err => {
            alert(err.response?.data?.message || 'Failed to save customer phone.');
        })
        .finally(() => {
            isSavingCustomer.value = false;
        });
}

// Checkout & Submit
const isProcessingSale = ref(false);
const checkoutError = ref('');
const isSuccessModalOpen = ref(false);
const lastCompletedOrder = ref(null);
const handledSuccessOrderIds = new Set();

const checkoutIdempotencyKey = ref(generateIdempotencyKey('pos'));

function completeSale() {
    if (isProcessingSale.value) {
        return;
    }

    if (cart.value.length === 0) {
        showToast('Cart is empty. Please add items before checking out.', 'error');
        return;
    }

    // Verify stock availability for all cart items
    for (const it of cart.value) {
        const itemName = it.variant_name ? `${it.name} (${it.variant_name})` : it.name;
        if (it.stock !== undefined && it.quantity > it.stock) {
            showToast(`Cannot checkout: '${itemName}' quantity (${it.quantity}) exceeds available stock (${it.stock}).`, 'error');
            return;
        }
        if (it.stock !== undefined && it.stock <= 0) {
            showToast(`Cannot checkout: '${itemName}' is currently out of stock.`, 'error');
            return;
        }
    }

    const paymentResult = buildCheckoutPaymentPayload({
        grandTotal: calculatedTotal.value,
        paymentMode: paymentMode.value,
        tenderedAmount: tenderedAmount.value,
        selectedAccountId: selectedAccountId.value,
        financialAccounts: props.financialAccounts,
        cardDetails: cardDetails.value,
        mfsDetails: mfsDetails.value,
        cashReference: cashReference.value,
        splitLines: splitLines.value,
    });

    if (!paymentResult.ok) {
        checkoutError.value = paymentResult.message;
        showToast(paymentResult.message, 'error', CHECKOUT_ERROR_TOAST_CATEGORY);
        return;
    }

    isProcessingSale.value = true;
    checkoutError.value = '';

    if (!checkoutIdempotencyKey.value) {
        checkoutIdempotencyKey.value = generateIdempotencyKey('pos');
    }

    const requestPaymentMode = paymentMode.value;
    const payload = {
        _idempotency_key: checkoutIdempotencyKey.value,
        warehouse_id: activeWarehouseId.value,
        customer_id: isAddingCustomer.value && customerPhoneInput.value.trim() ? null : activeCustomerId.value,
        customer_phone: isAddingCustomer.value && customerPhoneInput.value.trim() ? customerPhoneInput.value.trim() : null,
        items: cart.value.map(it => ({
            product_id: it.product_id,
            product_variant_id: it.product_variant_id,
            quantity: it.quantity,
            unit_price: it.unit_price,
            warranty_days: it.warranty_days,
        })),
        subtotal: subtotal.value,
        discount_amount: discountAmount.value,
        tax_amount: taxAmount.value,
        shipping_cost: parseFloat(shippingCost.value) || 0,
        total_amount: calculatedTotal.value,
        ...paymentResult.fields,
        notes: notes.value,
    };

    axios.post(route('pos.store'), payload, {
        headers: {
            'Idempotency-Key': checkoutIdempotencyKey.value,
        },
    })
        .then(res => {
            if (res.data && res.data.success) {
                checkoutError.value = '';
                clearToastByCategory(toast.value, CHECKOUT_ERROR_TOAST_CATEGORY);

                const resolvedOrderId = res.data.order_id ? Number(res.data.order_id) : null;
                const alreadyHandledOrder = Boolean(resolvedOrderId && handledSuccessOrderIds.has(resolvedOrderId));
                const isDuplicateReplayUi = Boolean(
                    alreadyHandledOrder || (
                        isSuccessModalOpen.value &&
                        lastCompletedOrder.value?.order_id &&
                        resolvedOrderId &&
                        Number(lastCompletedOrder.value.order_id) === resolvedOrderId
                    )
                );

                checkoutIdempotencyKey.value = generateIdempotencyKey('pos');

                if (alreadyHandledOrder && !isSuccessModalOpen.value) {
                    return;
                }

                if (resolvedOrderId) {
                    handledSuccessOrderIds.add(resolvedOrderId);
                    if (handledSuccessOrderIds.size > 100) {
                        const firstKey = handledSuccessOrderIds.values().next().value;
                        handledSuccessOrderIds.delete(firstKey);
                    }
                }

                lastCompletedOrder.value = buildSuccessModalOrderState({
                    serverData: res.data,
                    submittedPayload: payload,
                    paymentMode: requestPaymentMode,
                    financialAccounts: props.financialAccounts,
                    fallbackInvoicePageUrl: res.data.order_id ? route('pos.invoice', res.data.order_id) : '',
                });

                // Clear current cart ONLY after confirmed successful server checkout
                cart.value = [];
                discountValue.value = 0;
                taxPercent.value = 0;
                shippingCost.value = 0;
                tenderedAmount.value = 0;
                notes.value = '';
                cardDetails.value = { cardType: 'Visa', bankName: '', approvalCode: '' };
                mfsDetails.value = { provider: 'bKash', senderNumber: '', trxId: '' };
                cashReference.value = '';
                splitLines.value = [];
                isAddingCustomer.value = false;
                customerPhoneInput.value = '';
                removeScopedStorage(window.localStorage, storageKeys.value?.cartKey);

                isSuccessModalOpen.value = true;

                if (!isDuplicateReplayUi && autoPrint.value && lastCompletedOrder.value?.pos_slip_url) {
                    printThermalReceipt(lastCompletedOrder.value.pos_slip_url);
                }
            } else {
                checkoutError.value = res.data?.message || 'Unexpected payment response from server.';
                showToast(checkoutError.value, 'error', CHECKOUT_ERROR_TOAST_CATEGORY);
            }
        })
        .catch(err => {
            // Preserve active cart and checkoutIdempotencyKey on failed payment so cashier can safely retry
            checkoutError.value = err.response?.data?.message || 'An error occurred during checkout. Cart & idempotency key preserved for retry.';
            showToast(checkoutError.value, 'error', CHECKOUT_ERROR_TOAST_CATEGORY);
        })
        .finally(() => {
            isProcessingSale.value = false;
        });
}

function startNewSale() {
    isSuccessModalOpen.value = false;
    lastCompletedOrder.value = null;
    isAddingCustomer.value = false;
    customerPhoneInput.value = '';
    mobileActiveTab.value = 'catalog';
    nextTick(() => {
        searchInput.value?.focus();
    });
}

// Print Handlers
function printThermalReceipt(url) {
    // Open high-speed 0ms HTML receipt preview with 1-click thermal printing and PDF download
    const targetUrl = url ? (url.includes('?') ? `${url}&preview=1` : `${url}?preview=1`) : url;
    const win = window.open(targetUrl, '_blank', 'width=460,height=720,menubar=no,toolbar=no,location=no,status=no');
    if (win) {
        win.focus();
    }
}

function printStandardInvoice(url) {
    const win = window.open(url, '_blank');
    if (win) {
        win.focus();
    }
}

// Keyboard Shortcuts & Focus Guards (Option 1: Sonari Mapping)
const isAnyBlockingModalOpen = computed(() =>
    isVariantModalOpen.value ||
    isCatalogModalOpen.value ||
    isParkedModalOpen.value ||
    isRecentModalOpen.value ||
    showClearCartModal.value ||
    isCameraModalOpen.value ||
    isSuccessModalOpen.value
);

function activatePaymentModeShortcut(mode) {
    selectPaymentMode(mode);
    mobileActiveTab.value = 'cart';
    const resolved = resolveAccountForMode(props.financialAccounts, mode, selectedAccountId.value, true);
    nextTick(() => {
        checkoutPanelRef.value?.focusTenderedInput();
    });
    if (resolved.account && resolved.matchedExactType) {
        showToast(`${mode.toUpperCase()} payment selected (${resolved.account.name}).`, 'success');
    } else if (props.financialAccounts.length > 0) {
        showToast(`${mode.toUpperCase()} tab selected (using authorized workspace account).`, 'warning');
    } else {
        showToast(`${mode.toUpperCase()} tab selected.`, 'info');
    }
}

function handleEscape() {
    isCashierInfoOpen.value = false;
    isVariantModalOpen.value = false;
    isCatalogModalOpen.value = false;
    isAddingCustomer.value = false;
    isParkedModalOpen.value = false;
    isRecentModalOpen.value = false;
    isCustomerDropdownOpen.value = false;
    isCameraModalOpen.value = false;
    showClearCartModal.value = false;
}

function dispatchShortcut(action) {
    if (action === 'Escape') {
        handleEscape();
        return;
    }

    if (action === 'NEW') {
        if (isSuccessModalOpen.value) {
            startNewSale();
            return;
        }
        if (isAnyBlockingModalOpen.value) return;
        clearCart();
        return;
    }

    // Block operational cart/payment shortcuts while a blocking modal is open
    if (isAnyBlockingModalOpen.value) {
        return;
    }

    switch (action) {
        case 'F2':
            isCashierInfoOpen.value = false;
            isCustomerDropdownOpen.value = false;
            mobileActiveTab.value = 'catalog';
            nextTick(() => searchInput.value?.focus());
            break;
        case 'F3':
            isCashierInfoOpen.value = false;
            isCustomerDropdownOpen.value = false;
            mobileActiveTab.value = 'catalog';
            isCatalogModalOpen.value = true;
            break;
        case 'CAMERA':
            isCameraModalOpen.value = !isCameraModalOpen.value;
            break;
        case 'F4':
            isCashierInfoOpen.value = false;
            isCustomerDropdownOpen.value = false;
            mobileActiveTab.value = 'cart';
            nextTick(() => {
                cartPanelRef.value?.focusDiscountInput();
            });
            break;
        case 'F5':
        case 'F8':
            isCashierInfoOpen.value = false;
            isAddingCustomer.value = false;
            mobileActiveTab.value = 'cart';
            isCustomerDropdownOpen.value = true;
            nextTick(() => cartPanelRef.value?.focusCustomerSearch());
            break;
        case 'F6':
            isCashierInfoOpen.value = false;
            if (cart.value.length > 0) {
                parkCurrentCart();
                showToast('Cart placed on hold.', 'success');
            } else {
                isParkedModalOpen.value = true;
            }
            break;
        case 'F7':
            isCashierInfoOpen.value = false;
            mobileActiveTab.value = 'cart';
            enableAddingCustomer();
            break;
        case 'F9':
            isCustomerDropdownOpen.value = false;
            isCashierInfoOpen.value = !isCashierInfoOpen.value;
            break;
        case 'F10':
            isCashierInfoOpen.value = false;
            mobileActiveTab.value = 'cart';
            nextTick(() => {
                checkoutPanelRef.value?.focusTenderedInput();
            });
            break;
        case 'F11':
            isCashierInfoOpen.value = false;
            activatePaymentModeShortcut('card');
            break;
        case 'F12':
            isCashierInfoOpen.value = false;
            activatePaymentModeShortcut('cash');
            break;
        case 'CTRL_ENTER':
            if (cart.value.length > 0 && !isProcessingSale.value) {
                completeSale();
            }
            break;
    }
}

function handleGlobalKeydown(e) {
    if (e.key === 'Escape') {
        handleEscape();
        return;
    }

    if (e.key === 'Enter' && isSuccessModalOpen.value) {
        e.preventDefault();
        startNewSale();
        return;
    }

    // Do NOT intercept Enter or printable typing inside non-search inputs/textarea/select/contenteditable
    const targetTag = e.target?.tagName?.toLowerCase() || '';
    const isEditableTarget =
        ['input', 'textarea', 'select'].includes(targetTag) ||
        Boolean(e.target?.isContentEditable);

    if (e.key === 'ArrowDown' && e.target === searchInput.value && !isAnyBlockingModalOpen.value) {
        if (filteredProducts.value.length > 0) {
            e.preventDefault();
            focusedGridIndex.value = (focusedGridIndex.value + 1) % filteredProducts.value.length;
        }
        return;
    }

    if (e.key === 'ArrowUp' && e.target === searchInput.value && !isAnyBlockingModalOpen.value) {
        if (filteredProducts.value.length > 0) {
            e.preventDefault();
            focusedGridIndex.value = focusedGridIndex.value <= 0
                ? filteredProducts.value.length - 1
                : focusedGridIndex.value - 1;
        }
        return;
    }

    if (e.key === 'Enter' && e.target === searchInput.value) {
        e.preventDefault();
        const trimmed = searchQuery.value.trim();
        if (trimmed) {
            const lower = trimmed.toLowerCase();
            const hasExactCode = props.products.some((p) =>
                (p.barcode && p.barcode.toLowerCase() === lower) ||
                (p.sku && p.sku.toLowerCase() === lower) ||
                (Array.isArray(p.variants) && p.variants.some((v) =>
                    (v.barcode && v.barcode.toLowerCase() === lower) ||
                    (v.sku && v.sku.toLowerCase() === lower)
                ))
            );
            if (hasExactCode) {
                handleBarcodeScanned(trimmed);
                return;
            }
            if (focusedGridIndex.value >= 0 && focusedGridIndex.value < filteredProducts.value.length) {
                handleProductClick(filteredProducts.value[focusedGridIndex.value]);
                return;
            }
            handleBarcodeScanned(trimmed);
        } else if (focusedGridIndex.value >= 0 && focusedGridIndex.value < filteredProducts.value.length) {
            handleProductClick(filteredProducts.value[focusedGridIndex.value]);
        }
        return;
    }

    // Shift+F3 opens Camera scanner cleanly without conflicting with F3 Catalog Search
    if (e.key === 'F3' && e.shiftKey) {
        e.preventDefault();
        dispatchShortcut('CAMERA');
        return;
    }

    const mappedFKeys = ['F2', 'F3', 'F4', 'F5', 'F6', 'F7', 'F8', 'F9', 'F10', 'F11', 'F12'];
    if (mappedFKeys.includes(e.key) && !e.ctrlKey && !e.altKey && !e.metaKey) {
        e.preventDefault();
        dispatchShortcut(e.key);
        return;
    }

    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && !isEditableTarget) {
        e.preventDefault();
        dispatchShortcut('CTRL_ENTER');
        return;
    }

    // Also allow Ctrl+Enter from POS checkout numeric/search inputs, but NOT textarea or modal fields
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && targetTag === 'input' && !isAnyBlockingModalOpen.value) {
        e.preventDefault();
        dispatchShortcut('CTRL_ENTER');
        return;
    }

    // Safe non-hijacking New/Clear alias: Alt+N (Ctrl+N is intentionally NOT intercepted)
    if (e.altKey && !e.ctrlKey && !e.metaKey && e.key.toLowerCase() === 'n' && !isEditableTarget) {
        e.preventDefault();
        dispatchShortcut('NEW');
    }
}

onMounted(() => {
    updateClock();
    clockTimer = setInterval(updateClock, 1000);
    loadSavedCart();
    loadParkedCarts();
    window.addEventListener('keydown', handleGlobalKeydown);
    nextTick(() => {
        searchInput.value?.focus();
    });
});

onUnmounted(() => {
    if (clockTimer) clearInterval(clockTimer);
    dismissToastState(toast.value);
    window.removeEventListener('keydown', handleGlobalKeydown);
});
</script>

<template>
    <Head title="Point of Sale (POS) Terminal" />

    <div class="h-[100dvh] max-h-[100dvh] w-full max-w-full bg-slate-100 text-slate-800 flex flex-col overflow-hidden font-sans select-none relative">
        <!-- Floating Alert / Toast Notification -->
        <transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0 -translate-y-3 scale-95"
            enter-to-class="opacity-100 translate-y-0 scale-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="opacity-100 translate-y-0 scale-100"
            leave-to-class="opacity-0 -translate-y-3 scale-95"
        >
            <div
                v-if="toast.show"
                class="fixed top-4 left-1/2 -translate-x-1/2 z-[100] max-w-lg w-[90%] sm:w-auto min-w-[320px] pointer-events-auto"
            >
                <div
                    class="flex items-center gap-2.5 px-4 py-3 rounded-2xl shadow-xl border text-xs font-bold"
                    :class="[
                        toast.type === 'error' ? 'bg-rose-600 text-white border-rose-500 shadow-rose-900/30' :
                        toast.type === 'warning' ? 'bg-amber-500 text-white border-amber-400 shadow-amber-900/30' :
                        'bg-emerald-600 text-white border-emerald-500 shadow-emerald-900/30'
                    ]"
                >
                    <svg v-if="toast.type === 'error'" class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                    </svg>
                    <svg v-else class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <div class="flex-1 leading-snug">{{ toast.message }}</div>
                    <button
                        @click="dismissToast"
                        class="p-1 hover:bg-black/20 rounded-lg transition shrink-0 ml-1 text-white"
                        title="Dismiss"
                    >
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
            </div>
        </transition>

        <!-- ============================================== -->
        <!-- PHASE 1: DARK NAVY POS HEADER & SHORTCUT BAR   -->
        <!-- ============================================== -->
        <PosHeader
            :next-order-number="nextOrderNumber"
            :current-time="currentTime"
            :warehouses="warehouses"
            v-model:active-warehouse-id="activeWarehouseId"
            :parked-count="parkedCarts.length"
            :cart-count="cart.length"
            v-model:mobile-active-tab="mobileActiveTab"
            :is-processing-sale="isProcessingSale"
            v-model:is-cashier-info-open="isCashierInfoOpen"
            @open-parked="isParkedModalOpen = true"
            @open-recent="isRecentModalOpen = true"
            @shortcut="dispatchShortcut"
        />

        <!-- MAIN LAYOUT: LEFT CATALOG + RIGHT CART -->
        <div class="flex-1 flex flex-col lg:flex-row overflow-hidden min-h-0 bg-slate-100 relative">
            <!-- ==================================================== -->
            <!-- LEFT PANEL: SEARCH & PRODUCT CATALOG WITH IMAGES     -->
            <!-- ==================================================== -->
            <div
                :class="mobileActiveTab === 'catalog' ? 'flex' : 'hidden lg:flex'"
                class="flex-1 flex-col overflow-hidden border-r border-slate-200 bg-slate-100 min-h-0"
            >
                <!-- Search & Filters Toolbar -->
                <div class="p-2.5 sm:p-3 bg-white border-b border-slate-200 space-y-2 shrink-0 shadow-2xs">
                    <div class="flex flex-wrap sm:flex-nowrap items-center gap-1.5 sm:gap-2">
                        <!-- Barcode / SKU / Product Search Input (F2) -->
                        <div class="relative flex-1 min-w-[200px] flex items-center bg-slate-900 rounded-xl p-0.5 shadow-xs ring-1 ring-slate-900/10 focus-within:ring-2 focus-within:ring-blue-500">
                            <div class="pl-2.5 pr-1.5 flex items-center gap-1.5 text-slate-300 pointer-events-none shrink-0">
                                <BarcodeIcon class="w-4 h-4 text-teal-400" />
                                <kbd class="hidden sm:inline-flex px-1.5 py-0.5 rounded bg-slate-800 border border-slate-700 text-[10px] font-bold text-slate-200">
                                    F2
                                </kbd>
                            </div>
                            <input
                                ref="searchInput"
                                v-model="searchQuery"
                                type="text"
                                data-barcode-scanner="true"
                                placeholder="Scan barcode, enter SKU or search product..."
                                class="w-full bg-white border-0 rounded-lg pl-2.5 pr-7 py-1.5 sm:py-2 text-xs text-slate-900 placeholder:text-slate-400 focus:ring-0 font-medium"
                            />
                            <button
                                v-if="searchQuery"
                                type="button"
                                @click="searchQuery = ''; focusedGridIndex = -1; searchInput?.focus()"
                                class="absolute right-2 inset-y-0 flex items-center text-slate-400 hover:text-slate-600 cursor-pointer text-sm font-bold"
                                title="Clear search"
                            >
                                &times;
                            </button>
                        </div>

                        <!-- Scan Focus Action (F2) -->
                        <button
                            type="button"
                            @click="searchInput?.focus()"
                            class="px-2.5 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 border border-slate-200 text-slate-700 font-bold text-xs flex items-center gap-1.5 transition shrink-0 cursor-pointer"
                            title="Focus barcode scanner input (F2)"
                        >
                            <BarcodeIcon class="w-3.5 h-3.5 text-teal-600" />
                            <span class="hidden md:inline">Scan</span>
                        </button>

                        <!-- F3 Product Catalog Modal Button -->
                        <button
                            type="button"
                            @click="isCatalogModalOpen = true"
                            class="px-3 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs flex items-center gap-1.5 transition shrink-0 shadow-xs shadow-blue-600/20 cursor-pointer"
                            title="Open full product catalog modal (F3)"
                        >
                            <SearchIcon class="w-3.5 h-3.5" />
                            <span>Catalog</span>
                            <kbd class="hidden sm:inline-flex px-1 py-0.5 rounded bg-blue-500/70 text-[10px] font-bold text-white">F3</kbd>
                        </button>

                        <!-- Camera Barcode Scan Trigger (Shift+F3) -->
                        <button
                            type="button"
                            @click="isCameraModalOpen = true"
                            class="p-2 sm:px-2.5 sm:py-2 rounded-xl bg-slate-50 hover:bg-teal-50 border border-slate-200 hover:border-teal-300 text-slate-700 hover:text-teal-700 font-semibold text-xs flex items-center gap-1.5 transition shrink-0 shadow-2xs cursor-pointer"
                            title="Scan Barcode with Camera (Shift+F3)"
                        >
                            <CameraIcon class="w-4 h-4 text-teal-600" />
                            <span class="hidden xl:inline">Camera</span>
                        </button>

                        <!-- Refresh Catalog -->
                        <button
                            type="button"
                            @click="refreshCatalog"
                            :disabled="isCatalogLoading"
                            class="p-2 rounded-xl bg-slate-50 hover:bg-slate-100 border border-slate-200 text-slate-600 hover:text-blue-600 transition shrink-0 cursor-pointer disabled:opacity-50"
                            title="Refresh product catalog"
                        >
                            <RefreshIcon class="w-4 h-4" :class="{ 'animate-spin text-blue-600': isCatalogLoading }" />
                        </button>

                        <!-- Brand Filter -->
                        <select
                            v-if="brands.length > 0"
                            v-model="selectedBrand"
                            class="bg-slate-50 text-slate-700 border border-slate-200 rounded-xl text-xs py-2 px-2 sm:px-3 focus:border-blue-500 focus:ring-0 max-w-[110px] sm:max-w-[140px] shrink-0 font-medium truncate"
                        >
                            <option value="all">All Brands</option>
                            <option v-for="b in brands" :key="b.id" :value="b.name">{{ b.name }}</option>
                        </select>
                    </div>

                    <!-- Category Pills & Warehouse Honesty Context -->
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5 overflow-x-auto pb-1 custom-scrollbar text-xs flex-1 min-w-0">
                            <button
                                type="button"
                                @click="selectedCategory = 'all'"
                                class="px-2.5 sm:px-3 py-1.5 rounded-lg font-bold shrink-0 transition-all text-xs whitespace-nowrap cursor-pointer"
                                :class="selectedCategory === 'all' ? 'bg-blue-600 text-white shadow-sm shadow-blue-600/25' : 'bg-slate-50 text-slate-600 hover:bg-slate-200 border border-slate-200'"
                            >
                                All Categories ({{ products.length }})
                            </button>
                            <button
                                v-for="cat in categories"
                                :key="cat.id"
                                type="button"
                                @click="selectedCategory = cat.id"
                                class="px-2.5 sm:px-3 py-1.5 rounded-lg font-semibold shrink-0 transition-all text-xs whitespace-nowrap cursor-pointer"
                                :class="selectedCategory === cat.id ? 'bg-blue-600 text-white shadow-sm shadow-blue-600/25' : 'bg-slate-50 text-slate-600 hover:bg-slate-200 border border-slate-200'"
                            >
                                {{ cat.name }}
                            </button>
                        </div>

                        <div
                            class="hidden md:flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-200 text-[11px] font-semibold text-slate-600 shrink-0"
                            title="Checkout deducts from the active warehouse. Stock badges reflect catalog availability; server validates exact warehouse stock on sale."
                        >
                            <WarehouseIcon class="w-3.5 h-3.5 text-teal-600" />
                            <span class="truncate max-w-[120px]">{{ activeWarehouseName }}</span>
                        </div>
                    </div>

                    <!-- Catalog Load Error Banner -->
                    <div
                        v-if="catalogError"
                        class="flex items-center justify-between gap-2 px-3 py-2 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700 font-medium"
                    >
                        <span>{{ catalogError }}</span>
                        <button
                            type="button"
                            @click="refreshCatalog"
                            class="px-2 py-0.5 rounded bg-rose-600 text-white font-bold hover:bg-rose-700 cursor-pointer shrink-0"
                        >
                            Retry
                        </button>
                    </div>
                </div>

                <!-- Product Catalog Grid with Images -->
                <div class="flex-1 overflow-y-auto p-2.5 sm:p-3 custom-scrollbar">
                    <!-- Loading State -->
                    <div
                        v-if="isCatalogLoading && products.length === 0"
                        class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-5 gap-2 sm:gap-3"
                    >
                        <div
                            v-for="idx in 10"
                            :key="idx"
                            class="bg-white border border-slate-200 rounded-xl sm:rounded-2xl p-2.5 animate-pulse space-y-2"
                        >
                            <div class="w-full h-24 sm:h-28 rounded-lg bg-slate-200/70"></div>
                            <div class="h-3 w-2/3 rounded bg-slate-200/70"></div>
                            <div class="h-4 w-full rounded bg-slate-200/70"></div>
                            <div class="h-4 w-1/2 rounded bg-slate-200/70"></div>
                        </div>
                    </div>

                    <div
                        v-else-if="filteredProducts.length > 0"
                        class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-5 gap-2 sm:gap-3"
                    >
                        <div
                            v-for="(p, idx) in filteredProducts"
                            :key="p.id"
                            @click="focusedGridIndex = idx; handleProductClick(p)"
                            class="group relative bg-white hover:bg-slate-50/80 rounded-xl sm:rounded-2xl p-2 sm:p-2.5 flex flex-col justify-between transition-all duration-150 cursor-pointer shadow-xs hover:shadow-md hover:shadow-blue-500/10 active:scale-[0.98] border"
                            :class="focusedGridIndex === idx ? 'border-blue-600 ring-2 ring-blue-500/30 bg-blue-50/20' : 'border-slate-200/90 hover:border-blue-400'"
                        >
                            <div>
                                <!-- Product Image Container -->
                                <div class="relative w-full h-24 sm:h-28 mb-1.5 sm:mb-2 rounded-lg sm:rounded-xl bg-slate-50 border border-slate-100 flex items-center justify-center overflow-hidden group-hover:scale-[1.02] transition-transform">
                                    <img
                                        v-if="hasValidImage(p)"
                                        :src="p.image_url"
                                        :alt="p.name"
                                        @error="onImageError(p.id)"
                                        class="w-full h-full object-contain p-1"
                                    />
                                    <!-- Fallback Placeholder when no image -->
                                    <div v-else class="flex flex-col items-center justify-center text-slate-300">
                                        <svg class="w-7 h-7 sm:w-8 sm:h-8 text-slate-300 mb-1" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                        </svg>
                                        <span class="text-[9px] font-bold uppercase tracking-wider text-slate-400 truncate max-w-full px-1">{{ p.category_name }}</span>
                                    </div>

                                    <!-- Honest Catalog Availability Badge -->
                                    <span
                                        class="absolute top-1.5 right-1.5 px-1.5 py-0.5 rounded-md font-black uppercase text-[9px] tracking-tight shadow-xs"
                                        :class="p.stock > 0 ? 'bg-teal-600 text-white' : 'bg-rose-500 text-white'"
                                        title="Aggregated catalog availability; warehouse stock validated on checkout"
                                    >
                                        {{ p.stock > 0 ? `Avail: ${p.stock}` : 'Out' }}
                                    </span>
                                </div>

                                <!-- Category & Brand -->
                                <div class="flex items-center justify-between text-[10px] text-slate-400 font-semibold mb-0.5">
                                    <span class="truncate">{{ p.category_name }}</span>
                                    <span v-if="p.brand_name" class="text-blue-600 truncate ml-1">{{ p.brand_name }}</span>
                                </div>

                                <!-- Product Title -->
                                <h4 class="text-xs font-bold text-slate-900 group-hover:text-blue-600 line-clamp-2 leading-tight transition-colors min-h-[2rem]">
                                    {{ p.name }}
                                </h4>

                                <!-- SKU & Warranty info -->
                                <div class="text-[10px] text-slate-400 font-mono mt-0.5 truncate">
                                    {{ p.sku }}
                                    <span v-if="p.warranty_days > 0" class="text-teal-700 font-sans ml-1">&bull; {{ p.warranty_days }}d War.</span>
                                </div>
                            </div>

                            <!-- Bottom Price & Variant / Add Button -->
                            <div class="mt-2 pt-1.5 sm:mt-2.5 sm:pt-2 border-t border-slate-100 flex items-center justify-between">
                                <div class="text-xs sm:text-sm font-black text-emerald-700 font-mono">
                                    <CurrencyDisplay :amount="p.unit_price" />
                                </div>
                                <span
                                    v-if="p.has_variants"
                                    class="text-[9px] font-bold px-1.5 py-0.5 rounded-lg bg-blue-50 text-blue-700 border border-blue-200 shrink-0"
                                >
                                    Variants
                                </span>
                                <span
                                    v-else
                                    class="w-5 h-5 sm:w-6 sm:h-6 rounded-lg bg-slate-100 group-hover:bg-blue-600 text-slate-600 group-hover:text-white flex items-center justify-center transition-colors font-bold text-xs sm:text-sm shadow-2xs"
                                >
                                    +
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Empty State -->
                    <div v-else class="h-full flex flex-col items-center justify-center text-center p-8 text-slate-400">
                        <div class="w-16 h-16 rounded-2xl bg-white border border-slate-200 flex items-center justify-center mb-3 text-slate-300 shadow-sm">
                            <svg class="w-8 h-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                            </svg>
                        </div>
                        <p class="text-sm font-bold text-slate-700">No matching products</p>
                        <p class="text-xs text-slate-500 mt-1">Try searching a different keyword, clearing filters, or pressing F3 for the catalog modal</p>
                        <div class="mt-3 flex items-center gap-2">
                            <button
                                v-if="searchQuery || selectedCategory !== 'all' || selectedBrand !== 'all'"
                                type="button"
                                @click="resetCatalogFilters"
                                class="px-3 py-1.5 rounded-lg bg-white border border-slate-200 hover:border-blue-400 text-xs font-bold text-slate-700 hover:text-blue-600 transition cursor-pointer"
                            >
                                Reset Filters
                            </button>
                            <button
                                type="button"
                                @click="isCatalogModalOpen = true"
                                class="px-3 py-1.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-xs font-bold text-white transition cursor-pointer"
                            >
                                Open F3 Catalog
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Sticky Mobile Cart Bar (Visible on mobile when in catalog view and cart has items) -->
                <div
                    v-if="cart.length > 0"
                    class="lg:hidden p-2.5 bg-white border-t border-slate-200 shadow-lg flex items-center justify-between gap-2 shrink-0 z-20"
                >
                    <div class="flex items-center gap-2 min-w-0">
                        <div class="w-8 h-8 rounded-xl bg-slate-900 text-teal-400 font-extrabold text-xs flex items-center justify-center shrink-0">
                            {{ totalQuantity }}
                        </div>
                        <div class="truncate">
                            <div class="text-[10px] text-slate-400 uppercase font-bold tracking-wider">Payable Total ({{ cart.length }} items)</div>
                            <div class="text-sm font-black text-emerald-600 font-mono leading-none">
                                <CurrencyDisplay :amount="calculatedTotal" />
                            </div>
                        </div>
                    </div>
                    <button
                        type="button"
                        @click="mobileActiveTab = 'cart'"
                        class="px-3.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold transition flex items-center gap-1.5 shadow-sm shadow-blue-600/30 shrink-0 cursor-pointer"
                    >
                        <span>View Cart &amp; Pay</span>
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                        </svg>
                    </button>
                </div>
            </div>

            <!-- ============================================== -->
            <!-- RIGHT PANEL: CART WORKSPACE & CHECKOUT LANE    -->
            <!-- ============================================== -->
            <div
                :class="mobileActiveTab === 'cart' ? 'flex' : 'hidden lg:flex'"
                class="w-full lg:w-[460px] xl:w-[500px] flex-col bg-white shrink-0 border-l border-slate-200 shadow-sm min-h-0 flex-1 lg:flex-initial overflow-hidden"
            >
                <!-- Mobile Return to Catalog Bar -->
                <div class="lg:hidden px-3 py-2 bg-slate-50 border-b border-slate-200 flex items-center justify-between gap-2 shrink-0">
                    <button
                        type="button"
                        @click="mobileActiveTab = 'catalog'"
                        class="inline-flex items-center gap-1.5 text-xs font-bold text-blue-600 hover:text-blue-800 cursor-pointer"
                    >
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                        <span>Add More Products</span>
                    </button>
                    <span class="text-xs font-mono font-bold text-slate-700">
                        {{ cart.length }} item(s) &bull; {{ totalQuantity }} qty
                    </span>
                </div>

                <!-- PHASE 3: Scoped Cart Workspace & Discount/Summary Panel -->
                <PosCartPanel
                    ref="cartPanelRef"
                    :cart="cart"
                    :total-quantity="totalQuantity"
                    :parked-count="parkedCarts.length"
                    :selected-customer="selectedCustomer"
                    :active-customer-id="activeCustomerId"
                    :filtered-customers="filteredCustomers"
                    v-model:customer-search="customerSearch"
                    v-model:is-customer-dropdown-open="isCustomerDropdownOpen"
                    :is-adding-customer="isAddingCustomer"
                    v-model:customer-phone-input="customerPhoneInput"
                    :is-saving-customer="isSavingCustomer"
                    v-model:discount-type="discountType"
                    v-model:discount-value="discountValue"
                    v-model:tax-percent="taxPercent"
                    :subtotal="subtotal"
                    :discount-amount="discountAmount"
                    :tax-amount="taxAmount"
                    :rounding-diff="roundingDiff"
                    :calculated-total="calculatedTotal"
                    :active-warehouse-name="activeWarehouseName"
                    :apply-vat="applyVat"
                    :show-summary="false"
                    @select-customer="selectCustomer"
                    @enable-add-customer="enableAddingCustomer"
                    @cancel-add-customer="cancelAddingCustomer"
                    @save-quick-customer="saveQuickCustomerPhone"
                    @update-qty="updateQuantity"
                    @set-qty="setItemQuantity"
                    @remove-item="removeCartItem"
                    @clear-cart="clearCart"
                    @park-cart="parkCurrentCart"
                    @open-parked="isParkedModalOpen = true"
                    @focus-scan="dispatchShortcut('F2')"
                    @open-catalog="dispatchShortcut('F3')"
                />

                <!-- PHASE 4: Payment Summary, BDT Tenders (Cash/Card/MFS/Multi-Tender) & Split Panel -->
                <PosCheckoutPanel
                    ref="checkoutPanelRef"
                    :payment-mode="paymentMode"
                    v-model:selected-account-id="selectedAccountId"
                    :financial-accounts="financialAccounts"
                    v-model:tendered-amount="tenderedAmount"
                    :payment-summary="paymentSummary"
                    :tax-percent="taxPercent"
                    :apply-vat="applyVat"
                    v-model:card-details="cardDetails"
                    v-model:mfs-details="mfsDetails"
                    v-model:cash-reference="cashReference"
                    :split-lines="splitLines"
                    :checkout-error="checkoutError"
                    @select-mode="selectPaymentMode"
                    @add-split-line="addSplitLine"
                    @remove-split-line="removeSplitLine"
                    @update-split-line="updateSplitLine"
                    @fill-split-remaining="fillSplitRemaining"
                    @dismiss-error="checkoutError = ''"
                />
            </div>
        </div>

        <!-- PHASE 4: Dark Navy Bottom Action Bar -->
        <PosActionBar
            v-model:notes="notes"
            v-model:apply-vat="applyVat"
            v-model:auto-print="autoPrint"
            :cart-count="cart.length"
            :is-processing-sale="isProcessingSale"
            :is-success-modal-open="isSuccessModalOpen"
            @hold-sale="parkCurrentCart"
            @new-sale="dispatchShortcut('NEW')"
            @save-sale="completeSale"
        />

        <!-- ===================================== -->
        <!-- MODAL: VARIANT SELECTOR MODAL         -->
        <!-- ===================================== -->
        <Modal :show="isVariantModalOpen" @close="isVariantModalOpen = false" max-width="lg">
            <div class="p-4 sm:p-6 bg-white text-slate-900 rounded-2xl border border-slate-200 shadow-xl">
                <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                    <div>
                        <h3 class="text-base font-bold text-slate-900">{{ activeProductForVariant?.name }}</h3>
                        <p class="text-xs text-slate-500 mt-0.5">Select a product variant to add to cart</p>
                    </div>
                    <button @click="isVariantModalOpen = false" class="text-slate-400 hover:text-slate-600 text-xl leading-none">&times;</button>
                </div>

                <div class="mt-4 space-y-2 max-h-80 overflow-y-auto custom-scrollbar">
                    <div
                        v-for="v in activeProductForVariant?.variants"
                        :key="v.id"
                        @click="selectVariant(activeProductForVariant, v)"
                        class="p-3 border rounded-xl flex items-center justify-between transition"
                        :class="[
                            (v.stock ?? 0) > 0 
                                ? 'bg-slate-50 hover:bg-indigo-50/60 border-slate-200 hover:border-indigo-400 cursor-pointer' 
                                : 'bg-slate-100/70 border-slate-200 opacity-60 cursor-not-allowed hover:bg-slate-100/70'
                        ]"
                    >
                        <div>
                            <div class="font-bold text-slate-900 text-xs">{{ v.name }}</div>
                            <div class="text-[10px] text-slate-400 font-mono mt-0.5">SKU: {{ v.sku }}</div>
                        </div>
                        <div class="text-right">
                            <div class="font-bold text-emerald-600 text-xs font-mono">
                                <CurrencyDisplay :amount="v.unit_price" />
                            </div>
                            <div class="text-[10px] mt-0.5" :class="(v.stock ?? 0) > 0 ? 'text-slate-500 font-semibold' : 'text-rose-600 font-bold'">
                                <span v-if="(v.stock ?? 0) > 0">{{ v.stock }} in stock</span>
                                <span v-else class="px-1.5 py-0.5 rounded bg-rose-50 border border-rose-200 text-rose-600">Out of Stock</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </Modal>


        <!-- ===================================== -->
        <!-- MODAL: PARKED / HELD CARTS MODAL      -->
        <!-- ===================================== -->
        <Modal :show="isParkedModalOpen" @close="isParkedModalOpen = false" max-width="lg">
            <div class="overflow-hidden bg-white text-slate-900 rounded-2xl border border-slate-200 shadow-xl">
                <div class="px-5 py-4 bg-slate-900 text-white flex items-center justify-between border-b border-slate-800">
                    <div>
                        <div class="flex items-center gap-2">
                            <h3 class="text-base font-bold text-white">Held / Parked Invoices</h3>
                            <kbd class="px-1.5 py-0.5 rounded bg-slate-800 border border-slate-700 text-[10px] font-bold text-amber-300">F6</kbd>
                        </div>
                        <p class="text-xs text-slate-300 mt-0.5">Resume a paused ticket (prices &amp; stock re-validated against live catalog)</p>
                    </div>
                    <button
                        type="button"
                        @click="isParkedModalOpen = false"
                        class="text-slate-300 hover:text-white text-xl leading-none cursor-pointer"
                    >
                        &times;
                    </button>
                </div>

                <div class="p-4 sm:p-5 space-y-2 max-h-80 overflow-y-auto custom-scrollbar">
                    <div
                        v-for="p in parkedCarts"
                        :key="p.id"
                        class="p-3 bg-slate-50 border border-slate-200 rounded-xl flex items-center justify-between gap-3 text-xs hover:border-blue-300 transition"
                    >
                        <div class="min-w-0">
                            <div class="font-bold text-slate-900 truncate">{{ p.customer_name || 'Walk-in Customer' }}</div>
                            <div class="text-[10px] text-slate-500 mt-0.5 font-mono">
                                Held at {{ p.date || '--:--' }} &bull; {{ p.item_count ?? p.items.length }} items &bull; {{ p.total_quantity ?? p.items.reduce((s, i) => s + Number(i.quantity || 0), 0) }} qty
                            </div>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <div class="font-extrabold text-emerald-600 mr-1 font-mono tabular-nums">
                                <CurrencyDisplay :amount="p.total" />
                            </div>
                            <button
                                type="button"
                                @click="restoreParkedCart(p)"
                                class="px-3 py-1.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs transition cursor-pointer"
                            >
                                Resume
                            </button>
                            <button
                                type="button"
                                @click="deleteParkedCart(p.id)"
                                class="px-2 py-1.5 rounded-lg bg-slate-200 hover:bg-rose-100 hover:text-rose-600 text-slate-600 font-bold transition cursor-pointer"
                                title="Delete held ticket"
                            >
                                &times;
                            </button>
                        </div>
                    </div>

                    <div v-if="parkedCarts.length === 0" class="py-8 text-center text-slate-400 text-xs">
                        No held tickets saved for this cashier workspace.
                    </div>
                </div>
            </div>
        </Modal>

        <!-- ===================================== -->
        <!-- MODAL: RECENT POS SALES MODAL         -->
        <!-- ===================================== -->
        <Modal :show="isRecentModalOpen" @close="isRecentModalOpen = false" max-width="xl">
            <div class="p-4 sm:p-6 bg-white text-slate-900 rounded-2xl border border-slate-200 shadow-xl">
                <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                    <div>
                        <h3 class="text-base font-bold text-slate-900">Recent POS Transactions</h3>
                        <p class="text-xs text-slate-500 mt-0.5">Recent counter orders and print receipts</p>
                    </div>
                    <button @click="isRecentModalOpen = false" class="text-slate-400 hover:text-slate-600 text-xl leading-none cursor-pointer">&times;</button>
                </div>

                <div class="mt-4 space-y-2 max-h-96 overflow-y-auto custom-scrollbar">
                    <div
                        v-for="o in recentOrders"
                        :key="o.id"
                        class="p-2.5 sm:p-3 bg-slate-50 border border-slate-200 rounded-xl flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-2.5 sm:gap-3 text-xs"
                    >
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-2">
                                <span class="font-mono font-bold text-indigo-600">{{ o.order_number }}</span>
                                <span class="text-[10px] text-slate-400">{{ o.date }}</span>
                            </div>
                            <div class="text-[11px] text-slate-700 font-semibold mt-0.5 truncate">
                                {{ o.customer_name }}
                            </div>
                            <div class="text-[10px] text-slate-400 truncate mt-0.5">
                                {{ o.items_summary }}
                            </div>
                        </div>

                        <div class="flex items-center justify-between sm:justify-end gap-2 shrink-0 pt-2 sm:pt-0 border-t sm:border-t-0 border-slate-200/60">
                            <div class="text-left sm:text-right mr-1">
                                <div class="font-bold text-slate-900 font-mono"><CurrencyDisplay :amount="o.total_amount" /></div>
                                <div class="text-[9px] uppercase font-extrabold" :class="o.payment_status === 'paid' ? 'text-emerald-600' : 'text-amber-600'">
                                    {{ o.payment_status }}
                                </div>
                            </div>

                            <div class="flex items-center gap-1.5">
                                <button
                                    @click="printThermalReceipt(o.pos_url)"
                                    class="px-2.5 py-1.5 rounded-lg bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 font-semibold text-[11px] transition shadow-2xs cursor-pointer"
                                    title="Print Thermal Slip"
                                >
                                    Thermal
                                </button>
                                <button
                                    @click="printStandardInvoice(o.invoice_url)"
                                    class="px-2.5 py-1.5 rounded-lg bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 font-semibold text-[11px] transition shadow-2xs cursor-pointer"
                                    title="Print A4 Invoice"
                                >
                                    A4
                                </button>
                            </div>
                        </div>
                    </div>

                    <div v-if="recentOrders.length === 0" class="py-8 text-center text-slate-400 text-xs">
                        No previous POS orders found.
                    </div>
                </div>
            </div>
        </Modal>

        <!-- ===================================== -->
        <!-- MODAL: CHECKOUT SUCCESS POPUP         -->
        <!-- ===================================== -->
        <Modal :show="isSuccessModalOpen" @close="startNewSale" max-width="md">
            <div class="p-4 sm:p-6 bg-white text-slate-900 rounded-2xl border border-slate-200 text-center shadow-2xl">
                <!-- Status Icon -->
                <div
                    class="w-14 h-14 rounded-full flex items-center justify-center mx-auto mb-3 shadow-md"
                    :class="lastCompletedOrder?.is_partial ? 'bg-amber-100 text-amber-600 shadow-amber-500/20' : 'bg-emerald-100 text-emerald-600 shadow-emerald-500/20'"
                >
                    <svg class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                    </svg>
                </div>

                <h3 class="text-lg font-black text-slate-900">
                    {{ lastCompletedOrder?.status_heading || 'Payment Received!' }}
                </h3>
                <div class="flex items-center justify-center gap-2 mt-1 flex-wrap">
                    <p class="text-xs text-slate-500 font-mono">Invoice #{{ lastCompletedOrder?.order_number }}</p>
                    <span
                        v-if="lastCompletedOrder?.payment_badge"
                        class="px-2 py-0.5 rounded-full bg-slate-900 text-teal-300 text-[10px] font-bold"
                    >
                        {{ lastCompletedOrder.payment_badge }}
                    </span>
                    <span
                        v-if="lastCompletedOrder?.is_partial"
                        class="px-2 py-0.5 rounded-full bg-rose-100 text-rose-700 border border-rose-200 text-[10px] font-bold"
                    >
                        Partial Payment
                    </span>
                </div>

                <!-- Amount Breakdown Card -->
                <div class="my-5 p-3.5 sm:p-4 rounded-xl bg-slate-50 border border-slate-200 text-xs space-y-2 text-left">
                    <div class="flex justify-between text-slate-500">
                        <span>Total Bill:</span>
                        <span class="font-bold text-slate-900 font-mono tabular-nums"><CurrencyDisplay :amount="lastCompletedOrder?.total_amount || 0" /></span>
                    </div>

                    <!-- Multi-Tender Breakdown -->
                    <template v-if="lastCompletedOrder?.payment_mode === 'multi' && lastCompletedOrder?.breakdown_lines?.length > 0">
                        <div class="pt-1.5 border-t border-slate-200/80 space-y-1.5">
                            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                                Payment Breakdown
                            </div>
                            <div
                                v-for="(leg, legIdx) in lastCompletedOrder.breakdown_lines"
                                :key="legIdx"
                                class="flex items-start justify-between gap-2 pl-2 border-l-2 border-blue-400"
                            >
                                <div class="min-w-0">
                                    <div class="font-semibold text-slate-800">
                                        {{ leg.method_label }}
                                        <span v-if="leg.account_name" class="text-[10px] text-slate-500 font-normal">({{ leg.account_name }})</span>
                                    </div>
                                    <div v-if="leg.reference" class="text-[10px] font-mono text-slate-500 truncate">
                                        Ref: {{ leg.reference }}
                                    </div>
                                </div>
                                <span class="font-bold text-slate-900 font-mono tabular-nums shrink-0">
                                    <CurrencyDisplay :amount="leg.amount" />
                                </span>
                            </div>
                        </div>

                        <div v-if="(lastCompletedOrder?.tendered || 0) > (lastCompletedOrder?.paid_amount || 0)" class="flex justify-between text-slate-500 pt-1 border-t border-slate-200/70">
                            <span>Total Tendered:</span>
                            <span class="font-bold text-slate-900 font-mono tabular-nums"><CurrencyDisplay :amount="lastCompletedOrder?.tendered || 0" /></span>
                        </div>
                    </template>

                    <!-- Single-Tender Payment Label & Optional Safe Reference -->
                    <template v-else>
                        <div class="flex justify-between text-slate-500">
                            <span>{{ lastCompletedOrder?.tender_label || 'Payment Amount' }}:</span>
                            <span class="font-bold text-slate-900 font-mono tabular-nums"><CurrencyDisplay :amount="lastCompletedOrder?.tendered || 0" /></span>
                        </div>
                        <div v-if="lastCompletedOrder?.payment_reference" class="flex justify-between gap-2 text-slate-500">
                            <span>Reference:</span>
                            <span class="font-mono text-[11px] font-semibold text-slate-700 truncate">{{ lastCompletedOrder.payment_reference }}</span>
                        </div>
                    </template>

                    <div class="flex justify-between text-slate-600 pt-1 border-t border-slate-200/70">
                        <span class="font-semibold">Paid Amount:</span>
                        <span
                            class="font-bold font-mono tabular-nums"
                            :class="lastCompletedOrder?.is_partial ? 'text-amber-600' : 'text-emerald-600'"
                        >
                            <CurrencyDisplay :amount="lastCompletedOrder?.paid_amount || 0" />
                        </span>
                    </div>

                    <div v-if="(lastCompletedOrder?.change || 0) > 0" class="flex justify-between text-emerald-600 pt-2 border-t border-slate-200 font-bold text-sm">
                        <span>Return Change:</span>
                        <span class="font-mono tabular-nums"><CurrencyDisplay :amount="lastCompletedOrder?.change || 0" /></span>
                    </div>
                    <div v-if="(lastCompletedOrder?.due || 0) > 0" class="flex justify-between text-rose-600 pt-2 border-t border-slate-200 font-bold text-sm">
                        <span>Due Remaining:</span>
                        <span class="font-mono tabular-nums"><CurrencyDisplay :amount="lastCompletedOrder?.due || 0" /></span>
                    </div>
                </div>

                <!-- Print Options -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 mb-2">
                    <button
                        @click="printThermalReceipt(lastCompletedOrder?.pos_slip_url)"
                        class="py-2.5 px-3 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs flex items-center justify-center gap-1.5 transition shadow-sm cursor-pointer"
                    >
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                        </svg>
                        <span>Thermal Slip</span>
                    </button>

                    <button
                        @click="printStandardInvoice(lastCompletedOrder?.invoice_url)"
                        class="py-2.5 px-3 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs flex items-center justify-center gap-1.5 transition shadow-sm cursor-pointer"
                    >
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                        </svg>
                        <span>A4 PDF Invoice</span>
                    </button>
                </div>

                <button
                    v-if="lastCompletedOrder?.pos_invoice_page_url"
                    @click="printStandardInvoice(lastCompletedOrder?.pos_invoice_page_url)"
                    type="button"
                    class="w-full py-2 px-3 rounded-xl bg-teal-50 hover:bg-teal-100 text-teal-800 font-bold text-xs border border-teal-200 flex items-center justify-center gap-1.5 transition mb-3 cursor-pointer"
                >
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                    </svg>
                    <span>View / Print Interactive Invoice Screen</span>
                </button>

                <!-- Next Sale Button -->
                <button
                    @click="startNewSale"
                    type="button"
                    class="w-full py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold text-xs transition border border-slate-200 cursor-pointer"
                >
                    Start Next Sale [Enter]
                </button>
            </div>
        </Modal>

        <!-- Clear POS Cart Confirmation Modal -->
        <ConfirmationModal
            :show="showClearCartModal"
            title="Clear POS Cart"
            variant="warning"
            icon="warning"
            :item-name="`${cart.length} item(s) / ${totalQuantity} qty in cart`"
            message="Are you sure you want to remove all items from the current active register cart? This cannot be undone."
            confirm-text="Clear Cart"
            @confirm="executeClearCart"
            @close="showClearCartModal = false"
        />

        <!-- Product Catalog Modal (F3) -->
        <PosCatalogModal
            :open="isCatalogModalOpen"
            @update:open="isCatalogModalOpen = $event"
            :products="products"
            :categories="categories"
            :brands="brands"
            :initial-query="searchQuery"
            :active-warehouse-name="activeWarehouseName"
            :is-loading="isCatalogLoading"
            :error-message="catalogError"
            @select-product="handleProductClick"
            @refresh-catalog="refreshCatalog"
        />

        <!-- Camera Barcode Scanner Modal (Shift+F3) -->
        <BarcodeCameraModal
            v-model:open="isCameraModalOpen"
            @scan="handleBarcodeScanned"
        />
    </div>
</template>
