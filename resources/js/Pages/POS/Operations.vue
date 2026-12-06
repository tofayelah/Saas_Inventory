<script setup>
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import CurrencyDisplay from '@/Components/CurrencyDisplay.vue';
import { formatDate } from '@/Utils/date';

const props = defineProps({
    tab: String,
    shifts: Array,
    openShift: Object,
    receipts: Array,
    taxRules: Array,
    warehouses: Array,
    dailyClosing: Object,
});

const activeTab = ref(props.tab || 'shifts');

const openForm = useForm({
    warehouse_id: props.warehouses?.[0]?.id || '',
    opening_cash: 0,
    notes: '',
});

const movementForm = useForm({
    movement_type: 'cash_out',
    amount: 0,
    reason: '',
});

const closeForm = useForm({
    closing_cash: props.openShift?.expected_cash || 0,
    notes: '',
});

const taxForm = useForm({
    name: '',
    code: '',
    rate_percentage: 15,
    is_inclusive: false,
    mushak_category: 'Standard Rate (Mushak 6.3)',
});

function submitOpenShift() {
    openForm.post(route('pos.shifts.open'), { onSuccess: () => openForm.reset('notes') });
}

function submitMovement() {
    if (!props.openShift) return;
    movementForm.post(route('pos.shifts.movement', props.openShift.id), { onSuccess: () => movementForm.reset('amount', 'reason') });
}

function submitCloseShift() {
    if (!props.openShift) return;
    closeForm.post(route('pos.shifts.close', props.openShift.id));
}

function submitTaxRule() {
    taxForm.post(route('pos.tax-rules.store'), { onSuccess: () => taxForm.reset('name', 'code') });
}
</script>

<template>
    <AppLayout title="POS Shifts, Receipts & BD VAT" subtitle="Cashier drawer reconciliation, customer split-payment receipts & Bangladesh VAT configuration">
        <Head title="POS Operations" />

        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
            <!-- Daily Closing Strip -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div class="bg-white rounded-2xl border border-slate-200 p-4"><p class="text-[11px] font-bold uppercase text-slate-500">Today's Sales</p><p class="text-2xl font-extrabold text-slate-900 mt-1"><CurrencyDisplay :amount="dailyClosing.today_sales" /></p></div>
                <div class="bg-white rounded-2xl border border-slate-200 p-4"><p class="text-[11px] font-bold uppercase text-slate-500">Today's Receipts</p><p class="text-2xl font-extrabold text-emerald-700 mt-1"><CurrencyDisplay :amount="dailyClosing.today_receipts" /></p></div>
                <div class="bg-white rounded-2xl border border-slate-200 p-4"><p class="text-[11px] font-bold uppercase text-slate-500">Open Cashier Shifts</p><p class="text-2xl font-extrabold text-indigo-700 mt-1">{{ dailyClosing.open_shifts }}</p></div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex gap-2">
                    <button v-for="t in [['shifts','Cashier Shifts & Drawer'],['receipts','Customer Receipts'],['vat','BD VAT & Tax Rules']]" :key="t[0]" @click="activeTab = t[0]" class="px-4 py-2 rounded-xl text-xs font-bold border" :class="activeTab === t[0] ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-700 border-slate-200'">
                        {{ t[1] }}
                    </button>
                </div>
                <Link :href="route('pos.index')" class="px-4 py-2 rounded-xl bg-slate-900 text-white text-xs font-bold">&larr; Back to POS Terminal</Link>
            </div>

            <!-- Shifts & Cash Drawer -->
            <div v-if="activeTab === 'shifts'" class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div class="space-y-4">
                    <form v-if="!openShift" @submit.prevent="submitOpenShift" class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                        <h3 class="text-sm font-bold text-slate-900">Open Cashier Shift</h3>
                        <select v-model="openForm.warehouse_id" class="w-full text-xs border-slate-200 rounded-xl"><option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option></select>
                        <input v-model="openForm.opening_cash" type="number" step="0.01" min="0" required placeholder="Opening Cash Float (BDT)" class="w-full text-xs border-slate-200 rounded-xl" />
                        <textarea v-model="openForm.notes" rows="2" placeholder="Shift notes" class="w-full text-xs border-slate-200 rounded-xl"></textarea>
                        <button type="submit" class="w-full py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold">Open Shift</button>
                    </form>

                    <div v-else class="space-y-4">
                        <div class="bg-emerald-50 rounded-2xl border border-emerald-200 p-5 space-y-2 text-xs">
                            <p class="font-extrabold text-emerald-900 text-sm">Active Shift: {{ openShift.shift_number }}</p>
                            <p>Expected Drawer Cash: <CurrencyDisplay :amount="openShift.expected_cash" class="font-extrabold" /></p>
                            <p>Total Shift Sales: <CurrencyDisplay :amount="openShift.total_sales" class="font-bold" /></p>
                        </div>

                        <form @submit.prevent="submitMovement" class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                            <h4 class="text-xs font-bold uppercase text-slate-700">Cash Drawer Drop / Float</h4>
                            <select v-model="movementForm.movement_type" class="w-full text-xs border-slate-200 rounded-xl"><option value="cash_out">Cash Drop / Paid Out</option><option value="cash_in">Cash In / Top-Up</option></select>
                            <input v-model="movementForm.amount" type="number" step="0.01" min="0.01" required placeholder="Amount (BDT)" class="w-full text-xs border-slate-200 rounded-xl" />
                            <input v-model="movementForm.reason" required placeholder="Reason *" class="w-full text-xs border-slate-200 rounded-xl" />
                            <button type="submit" class="w-full py-2 rounded-xl bg-slate-900 text-white text-xs font-bold">Record Cash Movement</button>
                        </form>

                        <form @submit.prevent="submitCloseShift" class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                            <h4 class="text-xs font-bold uppercase text-slate-700">Close Shift (Z-Report)</h4>
                            <input v-model="closeForm.closing_cash" type="number" step="0.01" min="0" required placeholder="Counted Cash in Drawer" class="w-full text-xs border-slate-200 rounded-xl" />
                            <button type="submit" class="w-full py-2 rounded-xl bg-rose-600 text-white text-xs font-bold">Close Shift & Finalize</button>
                        </form>
                    </div>
                </div>

                <div class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-sm">
                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                        <thead class="bg-slate-50 text-slate-600 uppercase font-bold"><tr><th class="px-4 py-3 text-left">Shift #</th><th class="px-4 py-3 text-left">Cashier / Branch</th><th class="px-4 py-3 text-right">Expected Cash</th><th class="px-4 py-3 text-right">Variance</th><th class="px-4 py-3 text-left">Status</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="s in shifts" :key="s.id">
                                <td class="px-4 py-3 font-extrabold">{{ s.shift_number }}</td>
                                <td class="px-4 py-3">{{ s.cashier?.name }} · <span class="text-slate-500">{{ s.warehouse?.name || 'All' }}</span></td>
                                <td class="px-4 py-3 text-right font-bold"><CurrencyDisplay :amount="s.expected_cash" /></td>
                                <td class="px-4 py-3 text-right font-bold" :class="Number(s.cash_variance) < 0 ? 'text-rose-600' : 'text-emerald-700'"><CurrencyDisplay :amount="s.cash_variance" /></td>
                                <td class="px-4 py-3 uppercase font-bold">{{ s.status }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Receipts -->
            <div v-if="activeTab === 'receipts'" class="bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-sm">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50 text-slate-600 uppercase font-bold"><tr><th class="px-4 py-3 text-left">Receipt #</th><th class="px-4 py-3 text-left">Order / Customer</th><th class="px-4 py-3 text-left">Method & Account</th><th class="px-4 py-3 text-right">Amount</th><th class="px-4 py-3 text-left">Date</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="r in receipts" :key="r.id">
                            <td class="px-4 py-3 font-extrabold text-indigo-700">{{ r.receipt_number }}</td>
                            <td class="px-4 py-3">{{ r.sales_order?.order_number }} · {{ r.sales_order?.customer?.name || 'Walk-in' }}</td>
                            <td class="px-4 py-3 uppercase">{{ r.payment_method }} <span v-if="r.financial_account">({{ r.financial_account.name }})</span></td>
                            <td class="px-4 py-3 text-right font-bold"><CurrencyDisplay :amount="r.amount" /></td>
                            <td class="px-4 py-3">{{ r.paid_at ? formatDate(r.paid_at) : '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- BD VAT Rules -->
            <div v-if="activeTab === 'vat'" class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <form @submit.prevent="submitTaxRule" class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                    <h3 class="text-sm font-bold text-slate-900">Configure Bangladesh VAT Rule</h3>
                    <input v-model="taxForm.name" required placeholder="Rule Name (e.g. Service VAT 7.5%)" class="w-full text-xs border-slate-200 rounded-xl" />
                    <div class="grid grid-cols-2 gap-2">
                        <input v-model="taxForm.code" required placeholder="Code (e.g. VAT-7.5)" class="text-xs border-slate-200 rounded-xl" />
                        <input v-model="taxForm.rate_percentage" type="number" step="0.001" min="0" max="100" required class="text-xs border-slate-200 rounded-xl" />
                    </div>
                    <input v-model="taxForm.mushak_category" placeholder="Mushak Category" class="w-full text-xs border-slate-200 rounded-xl" />
                    <label class="flex items-center gap-2 text-xs"><input v-model="taxForm.is_inclusive" type="checkbox" /> VAT Inclusive Pricing</label>
                    <button type="submit" class="w-full py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">Add Tax Rule</button>
                </form>

                <div class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-sm">
                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                        <thead class="bg-slate-50 text-slate-600 uppercase font-bold"><tr><th class="px-4 py-3 text-left">Code</th><th class="px-4 py-3 text-left">Rule & Mushak Class</th><th class="px-4 py-3 text-right">Rate %</th><th class="px-4 py-3 text-left">Pricing Mode</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="t in taxRules" :key="t.id">
                                <td class="px-4 py-3 font-extrabold">{{ t.code }}</td>
                                <td class="px-4 py-3">{{ t.name }} <div class="text-[11px] text-slate-400">{{ t.mushak_category }}</div></td>
                                <td class="px-4 py-3 text-right font-mono font-bold">{{ t.rate_percentage }}%</td>
                                <td class="px-4 py-3 uppercase font-semibold">{{ t.is_inclusive ? 'Inclusive' : 'Exclusive' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
