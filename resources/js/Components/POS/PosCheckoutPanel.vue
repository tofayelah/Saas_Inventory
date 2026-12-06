<script setup>
import { ref, computed, nextTick } from 'vue';
import CurrencyDisplay from '@/Components/CurrencyDisplay.vue';
import {
    sanitizeNonNegativeAmount,
    PAYMENT_MODE_ACCOUNT_TYPES,
    SPLIT_METHOD_ACCOUNT_TYPES,
} from '@/Utils/posPaymentPayload';
import {
    AlertCircle as AlertIcon,
    Banknote as BanknoteIcon,
    CreditCard as CreditCardIcon,
    Layers as SplitIcon,
    Plus as PlusIcon,
    Smartphone as SmartphoneIcon,
    Trash2 as TrashIcon,
} from 'lucide-vue-next';

const props = defineProps({
    paymentMode: {
        type: String,
        default: 'cash', // 'cash' | 'card' | 'mfs' | 'multi'
    },
    selectedAccountId: {
        type: [Number, String, null],
        default: null,
    },
    financialAccounts: {
        type: Array,
        default: () => [],
    },
    tenderedAmount: {
        type: Number,
        default: 0,
    },
    paymentSummary: {
        type: Object,
        required: true,
    },
    taxPercent: {
        type: Number,
        default: 0,
    },
    applyVat: {
        type: Boolean,
        default: true,
    },
    cardDetails: {
        type: Object,
        default: () => ({ cardType: 'Visa', bankName: '', approvalCode: '' }),
    },
    mfsDetails: {
        type: Object,
        default: () => ({ provider: 'bKash', senderNumber: '', trxId: '' }),
    },
    cashReference: {
        type: String,
        default: '',
    },
    splitLines: {
        type: Array,
        default: () => [],
    },
    checkoutError: {
        type: String,
        default: '',
    },
});

const emit = defineEmits([
    'select-mode',
    'update:selectedAccountId',
    'update:tenderedAmount',
    'update:cardDetails',
    'update:mfsDetails',
    'update:cashReference',
    'add-split-line',
    'remove-split-line',
    'update-split-line',
    'fill-split-remaining',
    'dismiss-error',
]);

const tenderedInput = ref(null);
const quickDenominations = [500, 1000, 2000, 5000];

const paymentTabs = [
    { id: 'cash', label: 'Cash', kbd: 'F12', icon: BanknoteIcon },
    { id: 'card', label: 'Card', kbd: 'F11', icon: CreditCardIcon },
    { id: 'mfs', label: 'bKash/MFS', kbd: '', icon: SmartphoneIcon },
    { id: 'multi', label: 'Multi-Tender', kbd: '', icon: SplitIcon },
];

const splitMethodOptions = [
    { value: 'cash', label: 'Cash' },
    { value: 'card', label: 'Card' },
    { value: 'bkash', label: 'bKash' },
    { value: 'nagad', label: 'Nagad' },
    { value: 'rocket', label: 'Rocket' },
    { value: 'bank', label: 'Bank' },
];

const hasDedicatedAccountForMode = computed(() => {
    if (props.paymentMode === 'multi') return true;
    if (!Array.isArray(props.financialAccounts) || props.financialAccounts.length === 0) {
        return false;
    }
    const allowed = PAYMENT_MODE_ACCOUNT_TYPES[props.paymentMode] || ['cash'];
    return props.financialAccounts.some((acc) =>
        allowed.includes(String(acc.type || '').toLowerCase())
    );
});

const selectedAccountInvalidNotice = computed(() => {
    if (!Array.isArray(props.financialAccounts) || props.financialAccounts.length === 0) {
        return 'No active financial accounts found on this workspace.';
    }
    if (!hasDedicatedAccountForMode.value && props.paymentMode !== 'multi') {
        const modeLabel = props.paymentMode === 'card' ? 'bank/card' : (props.paymentMode === 'mfs' ? 'mobile banking' : 'cash');
        return `No dedicated ${modeLabel} account configured — select an authorized workspace account below.`;
    }
    return '';
});

function focusTenderedInput() {
    nextTick(() => {
        tenderedInput.value?.focus();
        tenderedInput.value?.select?.();
    });
}

function handleManualTendered(event) {
    const clean = sanitizeNonNegativeAmount(event?.target?.value);
    emit('update:tenderedAmount', clean);
}

function addDenomination(amount) {
    const base = sanitizeNonNegativeAmount(props.tenderedAmount);
    emit('update:tenderedAmount', Number((base + amount).toFixed(2)));
}

function setExactTendered() {
    emit('update:tenderedAmount', sanitizeNonNegativeAmount(props.paymentSummary.totalBill));
}

function resetTendered() {
    emit('update:tenderedAmount', 0);
}

function updateCardField(field, value) {
    emit('update:cardDetails', { ...props.cardDetails, [field]: value });
}

function updateMfsField(field, value) {
    emit('update:mfsDetails', { ...props.mfsDetails, [field]: value });
}

function handleSplitMethodChange(idx, method) {
    const allowed = SPLIT_METHOD_ACCOUNT_TYPES[method] || ['cash'];
    const matchingAcc = props.financialAccounts.find((a) =>
        allowed.includes(String(a.type || '').toLowerCase())
    );
    emit('update-split-line', idx, {
        payment_method: method,
        ...(matchingAcc ? { financial_account_id: matchingAcc.id } : {}),
    });
}

function handleSplitAccountChange(idx, accountId) {
    const parsed = accountId ? Number(accountId) : null;
    emit('update-split-line', idx, { financial_account_id: parsed });
}

function handleSplitAmountInput(idx, rawValue) {
    emit('update-split-line', idx, { amount: sanitizeNonNegativeAmount(rawValue) });
}

function handleSplitRefInput(idx, rawValue) {
    emit('update-split-line', idx, { reference: String(rawValue ?? '').slice(0, 100) });
}

defineExpose({
    focusTenderedInput,
});
</script>

<template>
    <div class="p-2.5 sm:p-3 bg-slate-50 border-t border-slate-200 space-y-2.5 text-xs shrink-0 overflow-y-auto max-h-[42vh] lg:max-h-[48vh] custom-scrollbar">
        <!-- Failed Payment Recovery Alert -->
        <div
            v-if="checkoutError"
            class="flex items-start justify-between gap-2 px-2.5 py-2 rounded-xl bg-rose-50 border border-rose-300 text-rose-800 text-[11px] font-semibold"
        >
            <div class="flex items-start gap-1.5 min-w-0">
                <AlertIcon class="w-4 h-4 text-rose-600 shrink-0 mt-0.5" />
                <span class="leading-snug">{{ checkoutError }}</span>
            </div>
            <button
                type="button"
                @click="emit('dismiss-error')"
                class="text-rose-500 hover:text-rose-800 font-bold text-sm leading-none shrink-0 cursor-pointer"
                title="Dismiss error"
            >
                &times;
            </button>
        </div>

        <!-- 1. PAYMENT SUMMARY KPI CARDS -->
        <div class="grid grid-cols-3 gap-1.5">
            <div class="p-2 rounded-xl bg-gradient-to-br from-emerald-700 to-teal-700 text-white shadow-xs">
                <div class="text-[9px] uppercase font-bold tracking-wider text-emerald-100">Total Bill</div>
                <div class="text-sm sm:text-base font-black font-mono tabular-nums mt-0.5 leading-tight">
                    <CurrencyDisplay :amount="paymentSummary.totalBill" />
                </div>
            </div>

            <div class="p-2 rounded-xl bg-slate-900 text-white shadow-xs">
                <div class="text-[9px] uppercase font-bold tracking-wider text-slate-300">Paid Amount</div>
                <div class="text-sm sm:text-base font-black font-mono tabular-nums text-teal-300 mt-0.5 leading-tight">
                    <CurrencyDisplay :amount="paymentSummary.paidAmount" />
                </div>
            </div>

            <div
                class="p-2 rounded-xl shadow-xs"
                :class="[
                    paymentSummary.changeAmount > 0
                        ? 'bg-amber-600 text-white'
                        : (paymentSummary.dueAmount > 0 ? 'bg-rose-600 text-white' : 'bg-blue-700 text-white')
                ]"
            >
                <div class="text-[9px] uppercase font-bold tracking-wider opacity-90">
                    {{ paymentSummary.changeAmount > 0 ? 'Change' : (paymentSummary.dueAmount > 0 ? 'Due Balance' : 'Settled') }}
                </div>
                <div class="text-sm sm:text-base font-black font-mono tabular-nums mt-0.5 leading-tight">
                    <CurrencyDisplay
                        :amount="paymentSummary.changeAmount > 0 ? paymentSummary.changeAmount : paymentSummary.dueAmount"
                    />
                </div>
            </div>
        </div>

        <!-- Compact Financial Breakdown Strip -->
        <div class="px-2.5 py-1.5 bg-white border border-slate-200 rounded-xl grid grid-cols-2 gap-x-3 gap-y-1 text-[11px]">
            <div class="flex items-center justify-between text-slate-500">
                <span>Gross Subtotal:</span>
                <span class="font-bold text-slate-800 font-mono tabular-nums">
                    <CurrencyDisplay :amount="paymentSummary.grossSubtotal" />
                </span>
            </div>
            <div class="flex items-center justify-between text-slate-500">
                <span>Discount ({{ paymentSummary.discountPercentEffective }}%):</span>
                <span
                    class="font-bold font-mono tabular-nums"
                    :class="paymentSummary.discountAmount > 0 ? 'text-emerald-600' : 'text-slate-700'"
                >
                    -<CurrencyDisplay :amount="paymentSummary.discountAmount" />
                </span>
            </div>
            <div class="flex items-center justify-between text-slate-500">
                <span>VAT / Tax ({{ applyVat ? `${taxPercent}%` : 'Off' }}):</span>
                <span class="font-bold text-slate-800 font-mono tabular-nums">
                    +<CurrencyDisplay :amount="paymentSummary.vatAmount" />
                </span>
            </div>
            <div class="flex items-center justify-between text-slate-700 font-bold">
                <span>Grand Total:</span>
                <span class="font-black text-emerald-700 font-mono tabular-nums">
                    <CurrencyDisplay :amount="paymentSummary.grandTotal" />
                </span>
            </div>
        </div>

        <!-- 2. PAYMENT METHOD TABS (Cash [F12], Card [F11], bKash/MFS, Multi-Tender) -->
        <div class="grid grid-cols-4 gap-1 bg-slate-200/70 p-1 rounded-xl">
            <button
                v-for="tab in paymentTabs"
                :key="tab.id"
                type="button"
                @click="emit('select-mode', tab.id)"
                class="py-1.5 px-1 rounded-lg text-[10px] sm:text-[11px] font-bold flex flex-col sm:flex-row items-center justify-center gap-1 transition cursor-pointer"
                :class="[
                    paymentMode === tab.id
                        ? (tab.id === 'mfs'
                            ? 'bg-pink-600 text-white shadow-xs'
                            : (tab.id === 'multi'
                                ? 'bg-slate-900 text-teal-300 shadow-xs'
                                : (tab.id === 'card' ? 'bg-blue-600 text-white shadow-xs' : 'bg-emerald-600 text-white shadow-xs')))
                        : 'text-slate-600 hover:bg-white/80 hover:text-slate-900'
                ]"
            >
                <component :is="tab.icon" class="w-3.5 h-3.5 shrink-0" />
                <span class="truncate">{{ tab.label }}</span>
                <kbd
                    v-if="tab.kbd"
                    class="hidden xl:inline px-1 rounded text-[9px] font-mono"
                    :class="paymentMode === tab.id ? 'bg-black/20 text-white' : 'bg-slate-300/70 text-slate-700'"
                >
                    {{ tab.kbd }}
                </kbd>
            </button>
        </div>

        <!-- SINGLE-TENDER CONTROLS (Cash / Card / bKash-MFS) -->
        <div v-if="paymentMode !== 'multi'" class="bg-white border border-slate-200 rounded-xl p-2.5 space-y-2">
            <div v-if="selectedAccountInvalidNotice" class="px-2 py-1 rounded-lg bg-amber-50 border border-amber-200 text-[10px] font-semibold text-amber-800">
                {{ selectedAccountInvalidNotice }}
            </div>

            <div class="grid grid-cols-2 gap-2">
                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-500 mb-1">
                        Authorized Account
                    </label>
                    <select
                        :value="selectedAccountId ?? ''"
                        @change="emit('update:selectedAccountId', $event.target.value ? Number($event.target.value) : null)"
                        class="w-full bg-slate-50 border border-slate-200 rounded-lg py-1.5 px-2 text-xs text-slate-900 font-semibold focus:border-blue-500 focus:ring-1 focus:ring-blue-500 truncate"
                    >
                        <option v-if="financialAccounts.length === 0" value="">Default Workspace Account</option>
                        <option v-for="acc in financialAccounts" :key="acc.id" :value="acc.id">
                            {{ acc.name }} ({{ acc.type }})
                        </option>
                    </select>
                </div>

                <div>
                    <div class="flex items-center justify-between text-[10px] uppercase font-bold text-slate-500 mb-1">
                        <span>Tendered <kbd class="px-1 rounded bg-slate-100 border border-slate-200 text-[9px] font-mono">F10</kbd></span>
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                @click="resetTendered"
                                class="text-slate-400 hover:text-rose-600 font-bold lowercase cursor-pointer"
                                title="Reset tendered to 0"
                            >
                                zero
                            </button>
                            <button
                                type="button"
                                @click="setExactTendered"
                                class="text-blue-600 hover:text-blue-800 font-bold lowercase cursor-pointer"
                                title="Set exact payable amount"
                            >
                                exact
                            </button>
                        </div>
                    </div>
                    <input
                        ref="tenderedInput"
                        :value="tenderedAmount"
                        @input="handleManualTendered"
                        type="number"
                        min="0"
                        step="any"
                        placeholder="0.00"
                        class="w-full bg-slate-50 border border-slate-200 rounded-lg py-1.5 px-2 text-xs text-slate-900 font-bold font-mono tabular-nums text-right focus:border-blue-500 focus:ring-1 focus:ring-blue-500"
                    />
                </div>
            </div>

            <!-- Quick BDT Denomination Increment Buttons (+500, +1000, +2000, +5000) -->
            <div class="flex items-center justify-between gap-1.5 flex-wrap">
                <div class="flex items-center gap-1 flex-wrap">
                    <button
                        v-for="amt in quickDenominations"
                        :key="amt"
                        type="button"
                        @click="addDenomination(amt)"
                        class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-blue-50 hover:text-blue-700 hover:border-blue-300 text-slate-700 text-[10px] font-bold font-mono border border-slate-200 transition cursor-pointer"
                        :title="`Add +${amt} to tendered amount`"
                    >
                        +{{ amt }}
                    </button>
                </div>
                <span class="text-[10px] text-slate-400">
                    {{ tenderedAmount > 0 ? 'Manual tender active' : '0/blank settles exact bill' }}
                </span>
            </div>

            <!-- Card Metadata Fields -->
            <div v-if="paymentMode === 'card'" class="grid grid-cols-3 gap-1.5 pt-1 border-t border-slate-100">
                <select
                    :value="cardDetails.cardType"
                    @change="updateCardField('cardType', $event.target.value)"
                    class="bg-slate-50 border border-slate-200 rounded-lg py-1 px-1.5 text-[11px] font-semibold text-slate-800 focus:border-blue-500 focus:ring-0"
                >
                    <option value="Visa">Visa</option>
                    <option value="Mastercard">Mastercard</option>
                    <option value="Amex">Amex</option>
                    <option value="NexusPay">NexusPay</option>
                    <option value="Other">Other</option>
                </select>
                <input
                    :value="cardDetails.bankName"
                    @input="updateCardField('bankName', $event.target.value)"
                    type="text"
                    maxlength="40"
                    placeholder="Bank / Last 4"
                    class="bg-slate-50 border border-slate-200 rounded-lg py-1 px-2 text-[11px] text-slate-900 focus:border-blue-500 focus:ring-0"
                />
                <input
                    :value="cardDetails.approvalCode"
                    @input="updateCardField('approvalCode', $event.target.value)"
                    type="text"
                    maxlength="40"
                    placeholder="Auth / Ref #"
                    class="bg-slate-50 border border-slate-200 rounded-lg py-1 px-2 text-[11px] font-mono text-slate-900 focus:border-blue-500 focus:ring-0"
                />
            </div>

            <!-- bKash / MFS Metadata Fields -->
            <div v-else-if="paymentMode === 'mfs'" class="grid grid-cols-3 gap-1.5 pt-1 border-t border-slate-100">
                <select
                    :value="mfsDetails.provider"
                    @change="updateMfsField('provider', $event.target.value)"
                    class="bg-slate-50 border border-slate-200 rounded-lg py-1 px-1.5 text-[11px] font-semibold text-slate-800 focus:border-pink-500 focus:ring-0"
                >
                    <option value="bKash">bKash</option>
                    <option value="Nagad">Nagad</option>
                    <option value="Rocket">Rocket</option>
                    <option value="Upay">Upay</option>
                </select>
                <input
                    :value="mfsDetails.senderNumber"
                    @input="updateMfsField('senderNumber', $event.target.value)"
                    type="text"
                    maxlength="30"
                    placeholder="Sender / Last 4"
                    class="bg-slate-50 border border-slate-200 rounded-lg py-1 px-2 text-[11px] font-mono text-slate-900 focus:border-pink-500 focus:ring-0"
                />
                <input
                    :value="mfsDetails.trxId"
                    @input="updateMfsField('trxId', $event.target.value)"
                    type="text"
                    maxlength="50"
                    placeholder="TrxID"
                    class="bg-slate-50 border border-slate-200 rounded-lg py-1 px-2 text-[11px] font-mono text-slate-900 focus:border-pink-500 focus:ring-0"
                />
            </div>

            <!-- Cash Reference Field -->
            <div v-else class="pt-1 border-t border-slate-100">
                <input
                    :value="cashReference"
                    @input="emit('update:cashReference', String($event.target.value ?? '').slice(0, 100))"
                    type="text"
                    maxlength="100"
                    placeholder="Optional receipt / drawer reference..."
                    class="w-full bg-slate-50 border border-slate-200 rounded-lg py-1 px-2 text-[11px] text-slate-900 focus:border-blue-500 focus:ring-0"
                />
            </div>
        </div>

        <!-- MULTI-TENDER SPLIT PAYMENTS PANEL -->
        <div v-else class="bg-white border border-slate-200 rounded-xl p-2.5 space-y-2">
            <div class="flex items-center justify-between gap-2">
                <div class="text-[11px] font-bold text-slate-700">
                    Split Tenders
                    <span class="font-mono text-blue-600 ml-1">
                        Allocated: <CurrencyDisplay :amount="paymentSummary.splitAllocated" />
                    </span>
                </div>
                <button
                    type="button"
                    @click="emit('add-split-line')"
                    class="px-2 py-1 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-[10px] font-bold flex items-center gap-1 cursor-pointer"
                >
                    <PlusIcon class="w-3 h-3 text-teal-400" />
                    <span>Add Leg</span>
                </button>
            </div>

            <div class="space-y-1.5 max-h-36 overflow-y-auto custom-scrollbar pr-0.5">
                <div
                    v-for="(line, idx) in splitLines"
                    :key="line.id"
                    class="p-2 rounded-lg bg-slate-50 border border-slate-200 space-y-1.5"
                >
                    <div class="grid grid-cols-12 gap-1.5 items-center">
                        <select
                            :value="line.payment_method"
                            @change="handleSplitMethodChange(idx, $event.target.value)"
                            class="col-span-4 bg-white border border-slate-200 rounded-md py-1 px-1.5 text-[11px] font-bold text-slate-800 focus:border-blue-500 focus:ring-0"
                        >
                            <option v-for="m in splitMethodOptions" :key="m.value" :value="m.value">{{ m.label }}</option>
                        </select>

                        <select
                            :value="line.financial_account_id ?? ''"
                            @change="handleSplitAccountChange(idx, $event.target.value)"
                            class="col-span-5 bg-white border border-slate-200 rounded-md py-1 px-1.5 text-[11px] text-slate-800 truncate focus:border-blue-500 focus:ring-0"
                        >
                            <option v-if="financialAccounts.length === 0" value="">Default Account</option>
                            <option v-for="acc in financialAccounts" :key="acc.id" :value="acc.id">
                                {{ acc.name }}
                            </option>
                        </select>

                        <div class="col-span-3 flex items-center gap-1">
                            <input
                                :value="line.amount"
                                @input="handleSplitAmountInput(idx, $event.target.value)"
                                type="number"
                                min="0"
                                step="any"
                                class="w-full bg-white border border-slate-200 rounded-md py-1 px-1.5 text-[11px] font-mono font-bold text-right text-slate-900 focus:border-blue-500 focus:ring-0"
                            />
                            <button
                                v-if="splitLines.length > 1"
                                type="button"
                                @click="emit('remove-split-line', idx)"
                                class="p-1 rounded text-rose-500 hover:bg-rose-50 cursor-pointer shrink-0"
                                title="Remove tender leg"
                            >
                                <TrashIcon class="w-3.5 h-3.5" />
                            </button>
                        </div>
                    </div>

                    <div class="flex items-center justify-between gap-1.5">
                        <input
                            :value="line.reference"
                            @input="handleSplitRefInput(idx, $event.target.value)"
                            type="text"
                            maxlength="100"
                            placeholder="TrxID / Card auth / Receipt ref..."
                            class="flex-1 bg-white border border-slate-200 rounded-md py-1 px-2 text-[10px] font-mono text-slate-800 focus:border-blue-500 focus:ring-0"
                        />
                        <button
                            type="button"
                            @click="emit('fill-split-remaining', idx)"
                            class="px-2 py-1 rounded bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 text-[10px] font-bold shrink-0 cursor-pointer"
                            title="Fill remaining bill balance into this leg"
                        >
                            Fill Rem.
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
