<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Clock,
    ClipboardList,
    LogOut,
    PauseCircle,
    Store,
    UserCheck,
    Warehouse,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    nextOrderNumber: {
        type: String,
        default: '#POS-0001',
    },
    currentTime: {
        type: String,
        default: '',
    },
    warehouses: {
        type: Array,
        default: () => [],
    },
    activeWarehouseId: {
        type: [Number, String, null],
        default: null,
    },
    parkedCount: {
        type: Number,
        default: 0,
    },
    cartCount: {
        type: Number,
        default: 0,
    },
    mobileActiveTab: {
        type: String,
        default: 'catalog',
    },
    isProcessingSale: {
        type: Boolean,
        default: false,
    },
    isCashierInfoOpen: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits([
    'update:activeWarehouseId',
    'update:mobileActiveTab',
    'update:isCashierInfoOpen',
    'open-parked',
    'open-recent',
    'shortcut',
]);

const page = usePage();

const teamName = computed(() => page.props.auth?.team?.name || 'InoManage Workspace');
const teamStatus = computed(() => (page.props.auth?.team?.status || 'active').toUpperCase());
const cashierName = computed(() => page.props.auth?.user?.name || 'Cashier');
const cashierEmail = computed(() => page.props.auth?.user?.email || '');

const selectedWarehouse = computed(() =>
    props.warehouses.find((w) => Number(w.id) === Number(props.activeWarehouseId)) || props.warehouses[0] || null
);

const shortcutItems = [
    { keyLabel: 'F2', text: 'Scan', action: 'F2', keyColor: 'text-teal-400', title: 'Focus barcode / SKU search input [F2]' },
    { keyLabel: 'F3', text: 'Search', action: 'F3', keyColor: 'text-blue-400', title: 'Open product catalog search modal [F3] (Camera: Shift+F3)' },
    { keyLabel: 'F4', text: 'Discount', action: 'F4', keyColor: 'text-amber-400', title: 'Focus discount input [F4]' },
    { keyLabel: 'F5', text: 'Customer', action: 'F5', keyColor: 'text-cyan-400', title: 'Open customer selector [F5]' },
    { keyLabel: 'F6', text: 'Hold', action: 'F6', keyColor: 'text-amber-300', title: 'Hold current cart or view held carts [F6]' },
    { keyLabel: 'F7', text: 'Mobile', action: 'F7', keyColor: 'text-indigo-400', title: 'Quick add customer by mobile [F7]' },
    { keyLabel: 'F8', text: 'Directory', action: 'F8', keyColor: 'text-violet-400', title: 'Open customer directory [F8]' },
    { keyLabel: 'F9', text: 'Staff Info', action: 'F9', keyColor: 'text-teal-300', title: 'View active cashier & session info [F9]' },
    { keyLabel: 'F10', text: 'Pay', action: 'F10', keyColor: 'text-emerald-400', title: 'Focus payment tendered amount [F10]' },
    { keyLabel: 'F11', text: 'Card', action: 'F11', keyColor: 'text-blue-300', title: 'Select bank/card deposit account [F11]' },
    { keyLabel: 'F12', text: 'Cash', action: 'F12', keyColor: 'text-emerald-300', title: 'Select cash deposit account [F12]' },
    { keyLabel: 'Ctrl+Enter', text: 'Save', action: 'CTRL_ENTER', keyColor: 'text-emerald-400', title: 'Complete sale and record payment [Ctrl+Enter]' },
    { keyLabel: 'Alt+N', text: 'New', action: 'NEW', keyColor: 'text-rose-300', title: 'Clear / Start new sale [Alt+N]' },
    { keyLabel: 'Esc', text: 'Close', action: 'Escape', keyColor: 'text-slate-300', title: 'Close active modal or dropdown [Esc]' },
];

function handleWarehouseChange(event) {
    const val = Number(event.target.value);
    if (!Number.isNaN(val) && val > 0) {
        emit('update:activeWarehouseId', val);
    }
}
</script>

<template>
    <div class="shrink-0 z-30 select-none relative">
        <!-- PRIMARY DARK NAVY HEADER -->
        <header class="h-14 bg-slate-900 text-white border-b border-slate-800 px-2.5 sm:px-4 flex items-center justify-between gap-2 shadow-sm">
            <!-- Left Cluster: Exit, InoManage Branding, Business Name, Terminal ID, Record ID, Clock -->
            <div class="flex items-center gap-2 sm:gap-2.5 flex-1 min-w-0">
                <Link
                    :href="route('dashboard')"
                    class="px-2 sm:px-2.5 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700/90 text-slate-300 hover:text-white border border-slate-700 transition flex items-center gap-1.5 text-xs font-semibold shrink-0 cursor-pointer"
                    title="Exit POS & Return to Dashboard"
                >
                    <ArrowLeft class="w-3.5 h-3.5 text-slate-400" />
                    <span class="hidden sm:inline">Exit</span>
                </Link>

                <div class="flex items-center gap-2 min-w-0 flex-1">
                    <div class="w-8 h-8 rounded-lg bg-gradient-to-br from-blue-500 to-teal-500 flex items-center justify-center shadow-md shadow-teal-500/20 shrink-0">
                        <Store class="w-4 h-4 text-white" />
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-1.5 sm:gap-2 min-w-0">
                            <span class="text-xs sm:text-sm font-extrabold tracking-tight text-white truncate max-w-[135px] sm:max-w-[170px] lg:max-w-[180px] xl:max-w-[210px]">
                                {{ teamName }}
                            </span>
                            <span class="hidden sm:inline-flex items-center gap-1.5 px-1.5 lg:px-2 py-0.5 rounded bg-slate-800 border border-slate-700 text-teal-400 font-mono font-bold text-[10px] shrink-0">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>
                                <span class="lg:hidden">POS #1</span>
                                <span class="hidden lg:inline">POS TERMINAL #1</span>
                            </span>
                        </div>
                        <div class="flex items-center gap-2 text-[10px] text-slate-400 font-mono leading-tight mt-0.5">
                            <span class="truncate">
                                REC: <strong class="text-slate-200">{{ nextOrderNumber }}</strong>
                            </span>
                            <span class="hidden xl:inline-flex items-center gap-1 text-slate-300 shrink-0">
                                <Clock class="w-3 h-3 text-teal-400" />
                                {{ currentTime }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Cluster: Desktop Warehouse Selector, Cashier Info, Held, Recent, Close Session -->
            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                <!-- Active Warehouse Selector (Desktop Row 1; Tablet/Mobile renders cleanly in Row 2 Strip) -->
                <div
                    v-if="warehouses.length > 0"
                    class="hidden lg:flex items-center gap-1.5 px-2 py-1 rounded-lg bg-slate-800 border border-slate-700 text-[11px]"
                    title="Active Fulfillment Warehouse"
                >
                    <Warehouse class="w-3.5 h-3.5 text-teal-400 shrink-0" />
                    <select
                        :value="activeWarehouseId"
                        @change="handleWarehouseChange"
                        class="bg-transparent border-0 p-0 pr-5 text-xs font-semibold text-slate-100 focus:ring-0 cursor-pointer max-w-[125px] xl:max-w-[150px] truncate"
                    >
                        <option
                            v-for="wh in warehouses"
                            :key="wh.id"
                            :value="wh.id"
                            class="bg-slate-900 text-slate-100"
                        >
                            {{ wh.name }}
                        </option>
                    </select>
                </div>

                <!-- Authenticated Cashier Read-Only Info Pill -->
                <button
                    type="button"
                    @click="emit('update:isCashierInfoOpen', !isCashierInfoOpen)"
                    class="hidden sm:flex px-2 lg:px-2.5 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700/90 border border-slate-700 text-xs items-center gap-1.5 transition cursor-pointer"
                    title="Active Authenticated Cashier & Session Info [F9]"
                >
                    <UserCheck class="w-3.5 h-3.5 text-blue-400 shrink-0" />
                    <span class="font-mono text-[10px] font-bold text-teal-300">F9</span>
                    <span class="font-semibold text-slate-100 truncate max-w-[78px] lg:max-w-[95px] xl:max-w-[110px]">{{ cashierName }}</span>
                </button>

                <!-- Held Carts Modal Trigger -->
                <button
                    type="button"
                    @click="emit('open-parked')"
                    class="relative px-2 sm:px-2.5 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-200 hover:text-amber-300 border border-slate-700 transition flex items-center gap-1.5 text-xs font-semibold shrink-0 cursor-pointer"
                    title="View Held / Parked Carts [F6]"
                >
                    <PauseCircle class="w-3.5 h-3.5 text-amber-400" />
                    <span class="hidden xl:inline">Held</span>
                    <span
                        v-if="parkedCount > 0"
                        class="px-1.5 py-0.2 rounded-full bg-amber-500 text-slate-950 font-black text-[9px] leading-tight"
                    >
                        {{ parkedCount }}
                    </span>
                </button>

                <!-- Recent Sales Modal Trigger -->
                <button
                    type="button"
                    @click="emit('open-recent')"
                    class="px-2 sm:px-2.5 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-200 hover:text-white border border-slate-700 transition flex items-center gap-1.5 text-xs font-semibold shrink-0 cursor-pointer"
                    title="Recent POS Sales & Receipts"
                >
                    <ClipboardList class="w-3.5 h-3.5 text-blue-400" />
                    <span class="hidden xl:inline">Recent</span>
                </button>

                <!-- Existing Close Session / POS Operations Navigation -->
                <Link
                    :href="route('pos.operations')"
                    class="px-2 sm:px-2.5 py-1.5 rounded-lg bg-rose-600/90 hover:bg-rose-600 text-white text-[11px] font-bold transition flex items-center gap-1.5 shrink-0 cursor-pointer shadow-xs"
                    title="Open Shift Management / Close POS Session"
                >
                    <LogOut class="w-3.5 h-3.5" />
                    <span class="hidden sm:inline">Close<span class="hidden lg:inline"> Session</span></span>
                </Link>
            </div>
        </header>

        <!-- TABLET & MOBILE CONTROL STRIP (< lg screens): Items/Cart Switcher + Warehouse Selector + Mobile Cashier -->
        <div class="flex lg:hidden bg-slate-800/95 text-slate-200 border-b border-slate-700/80 px-2.5 sm:px-4 py-1.5 items-center justify-between gap-2">
            <!-- View Switcher (Items vs Cart) -->
            <div class="inline-flex items-center p-0.5 bg-slate-900 border border-slate-700 rounded-lg text-xs font-bold shrink-0">
                <button
                    type="button"
                    @click="emit('update:mobileActiveTab', 'catalog')"
                    class="px-2.5 py-1 rounded-md transition cursor-pointer"
                    :class="mobileActiveTab === 'catalog' ? 'bg-blue-600 text-white shadow-xs' : 'text-slate-300 hover:text-white'"
                >
                    Items
                </button>
                <button
                    type="button"
                    @click="emit('update:mobileActiveTab', 'cart')"
                    class="px-2.5 py-1 rounded-md transition flex items-center gap-1 cursor-pointer"
                    :class="mobileActiveTab === 'cart' ? 'bg-blue-600 text-white shadow-xs' : 'text-slate-300 hover:text-white'"
                >
                    <span>Cart</span>
                    <span
                        v-if="cartCount > 0"
                        class="px-1.5 py-0.2 rounded-full text-[9px] bg-teal-500 text-slate-950 font-extrabold"
                    >
                        {{ cartCount }}
                    </span>
                </button>
            </div>

            <!-- Right Secondary Strip: Warehouse Selector & Mobile Cashier Pill -->
            <div class="flex items-center gap-1.5 min-w-0">
                <div
                    v-if="warehouses.length > 0"
                    class="flex items-center gap-1.5 px-2 py-1 rounded-lg bg-slate-900 border border-slate-700 text-[11px] min-w-0"
                    title="Active Fulfillment Warehouse"
                >
                    <Warehouse class="w-3.5 h-3.5 text-teal-400 shrink-0" />
                    <select
                        :value="activeWarehouseId"
                        @change="handleWarehouseChange"
                        class="bg-transparent border-0 p-0 pr-5 text-xs font-semibold text-slate-100 focus:ring-0 cursor-pointer max-w-[130px] sm:max-w-[200px] truncate"
                    >
                        <option
                            v-for="wh in warehouses"
                            :key="wh.id"
                            :value="wh.id"
                            class="bg-slate-900 text-slate-100"
                        >
                            {{ wh.name }}
                        </option>
                    </select>
                </div>

                <button
                    type="button"
                    @click="emit('update:isCashierInfoOpen', !isCashierInfoOpen)"
                    class="sm:hidden px-2 py-1 rounded-lg bg-slate-900 border border-slate-700 text-[11px] flex items-center gap-1 text-slate-100 shrink-0 cursor-pointer"
                    title="Active Authenticated Cashier & Session Info [F9]"
                >
                    <UserCheck class="w-3.5 h-3.5 text-blue-400 shrink-0" />
                    <span class="font-mono text-[10px] font-bold text-teal-300">F9</span>
                </button>
            </div>
        </div>

        <!-- Read-Only Cashier & Session Info Popover (Anchored cleanly across all viewports) -->
        <div
            v-if="isCashierInfoOpen"
            class="absolute right-2.5 sm:right-4 top-14 mt-1 w-72 max-w-[calc(100vw-1.25rem)] rounded-xl bg-slate-900 border border-slate-700 shadow-2xl p-3.5 text-xs text-slate-200 z-50"
        >
            <div class="flex items-center justify-between pb-2 border-b border-slate-800">
                <span class="font-bold text-white flex items-center gap-1.5">
                    <UserCheck class="w-3.5 h-3.5 text-teal-400" />
                    Active Cashier &amp; Session
                </span>
                <button
                    type="button"
                    @click="emit('update:isCashierInfoOpen', false)"
                    class="p-0.5 rounded hover:bg-slate-800 text-slate-400 hover:text-white cursor-pointer"
                >
                    <X class="w-3.5 h-3.5" />
                </button>
            </div>
            <div class="mt-2.5 space-y-1.5 text-[11px]">
                <div class="flex justify-between gap-2">
                    <span class="text-slate-400">Cashier:</span>
                    <span class="font-bold text-white truncate">{{ cashierName }}</span>
                </div>
                <div v-if="cashierEmail" class="flex justify-between gap-2">
                    <span class="text-slate-400">Identity:</span>
                    <span class="font-mono text-slate-300 truncate">{{ cashierEmail }}</span>
                </div>
                <div class="flex justify-between gap-2">
                    <span class="text-slate-400">Workspace:</span>
                    <span class="font-semibold text-teal-300 truncate">{{ teamName }}</span>
                </div>
                <div class="flex justify-between gap-2">
                    <span class="text-slate-400">Session Status:</span>
                    <span class="font-mono font-bold text-emerald-400">{{ teamStatus }}</span>
                </div>
                <div v-if="selectedWarehouse" class="flex justify-between gap-2">
                    <span class="text-slate-400">Warehouse:</span>
                    <span class="font-semibold text-slate-200 truncate">{{ selectedWarehouse.name }}</span>
                </div>
            </div>
            <div class="mt-3 pt-2.5 border-t border-slate-800 flex items-center justify-between gap-2">
                <span class="text-[10px] text-slate-400">Shift locked to authenticated user</span>
                <Link
                    :href="route('pos.operations')"
                    class="px-2.5 py-1 rounded bg-blue-600 hover:bg-blue-500 text-white font-bold text-[10px] transition shrink-0"
                >
                    Shifts &amp; Cash
                </Link>
            </div>
        </div>

        <!-- SECONDARY KEYBOARD SHORTCUT TOOLBAR -->
        <div class="hidden lg:flex h-9 bg-slate-800/95 text-slate-300 border-b border-slate-700/90 px-2 xl:px-3 items-center justify-between gap-1.5 xl:gap-2 text-[10px] xl:text-[11px]">
            <div class="flex items-center gap-1 xl:gap-1.5 overflow-x-auto no-scrollbar">
                <button
                    v-for="item in shortcutItems"
                    :key="item.action"
                    type="button"
                    @click="emit('shortcut', item.action)"
                    :disabled="item.action === 'CTRL_ENTER' && (cartCount === 0 || isProcessingSale)"
                    :title="item.title"
                    class="px-1.5 xl:px-2 py-0.5 rounded bg-slate-700/80 hover:bg-slate-700 text-slate-200 border border-slate-600/60 flex items-center gap-0.5 xl:gap-1 whitespace-nowrap font-medium transition cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                >
                    <kbd class="font-mono font-bold text-[9px] xl:text-[10px]" :class="item.keyColor">{{ item.keyLabel }}</kbd>
                    <span>{{ item.text }}</span>
                </button>
            </div>
            <div class="hidden xl:block text-[10px] font-mono text-teal-400/90 shrink-0 pl-2 border-l border-slate-700">
                InoManage POS
            </div>
        </div>
    </div>
</template>
