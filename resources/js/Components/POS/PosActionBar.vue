<script setup>
import {
    CheckCircle2 as CheckCircleIcon,
    PauseCircle as PauseIcon,
    Printer as PrinterIcon,
    RotateCcw as NewSaleIcon,
} from 'lucide-vue-next';

const props = defineProps({
    notes: {
        type: String,
        default: '',
    },
    applyVat: {
        type: Boolean,
        default: true,
    },
    autoPrint: {
        type: Boolean,
        default: false,
    },
    cartCount: {
        type: Number,
        default: 0,
    },
    isProcessingSale: {
        type: Boolean,
        default: false,
    },
    isSuccessModalOpen: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits([
    'update:notes',
    'update:applyVat',
    'update:autoPrint',
    'hold-sale',
    'new-sale',
    'save-sale',
]);
</script>

<template>
    <footer class="bg-slate-900 text-white border-t border-slate-800 px-2.5 sm:px-4 py-2 flex flex-col lg:flex-row items-stretch lg:items-center justify-between gap-2 shrink-0 z-20">
        <!-- Left Controls: Sales Remarks + Apply VAT/Tax + Auto Print -->
        <div class="flex flex-wrap sm:flex-nowrap items-center gap-2 sm:gap-3 flex-1 min-w-0">
            <div class="flex-1 min-w-[180px] max-w-md">
                <input
                    :value="notes"
                    @input="emit('update:notes', String($event.target.value ?? '').slice(0, 500))"
                    type="text"
                    maxlength="500"
                    placeholder="Sales remarks / invoice notes..."
                    class="w-full bg-slate-800 border border-slate-700 focus:border-teal-400 rounded-lg px-3 py-1.5 text-xs text-white placeholder:text-slate-400 focus:ring-0"
                />
            </div>

            <label class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-200 cursor-pointer select-none shrink-0">
                <input
                    type="checkbox"
                    :checked="applyVat"
                    @change="emit('update:applyVat', $event.target.checked)"
                    class="rounded border-slate-600 bg-slate-800 text-teal-500 focus:ring-teal-500 focus:ring-offset-slate-900"
                />
                <span>Apply VAT/Tax</span>
            </label>

            <label class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-200 cursor-pointer select-none shrink-0">
                <input
                    type="checkbox"
                    :checked="autoPrint"
                    @change="emit('update:autoPrint', $event.target.checked)"
                    class="rounded border-slate-600 bg-slate-800 text-blue-500 focus:ring-blue-500 focus:ring-offset-slate-900"
                />
                <PrinterIcon class="w-3.5 h-3.5 text-teal-400" />
                <span>Auto Print</span>
            </label>
        </div>

        <!-- Right Controls: HOLD [F6], NEW [Alt+N], SAVE SALE [Ctrl+Enter] -->
        <div class="flex items-center justify-end gap-2 shrink-0">
            <button
                type="button"
                @click="emit('hold-sale')"
                :disabled="cartCount === 0 || isProcessingSale"
                class="px-3 py-2 rounded-xl bg-amber-500/20 hover:bg-amber-500/30 border border-amber-400/40 text-amber-200 font-bold text-xs flex items-center gap-1.5 disabled:opacity-40 transition cursor-pointer"
                title="Hold current cart [F6]"
            >
                <PauseIcon class="w-3.5 h-3.5" />
                <span>HOLD</span>
                <kbd class="hidden sm:inline px-1 rounded bg-slate-900/60 text-[9px] font-mono text-amber-300">F6</kbd>
            </button>

            <button
                type="button"
                @click="emit('new-sale')"
                :disabled="(cartCount === 0 && !isSuccessModalOpen) || isProcessingSale"
                class="px-3 py-2 rounded-xl bg-slate-800 hover:bg-rose-600/80 border border-slate-700 hover:border-rose-500 text-slate-200 hover:text-white font-bold text-xs flex items-center gap-1.5 disabled:opacity-40 transition cursor-pointer"
                title="Clear / New sale [Alt+N]"
            >
                <NewSaleIcon class="w-3.5 h-3.5" />
                <span>NEW</span>
                <kbd class="hidden sm:inline px-1 rounded bg-slate-900/60 text-[9px] font-mono text-slate-300">Alt+N</kbd>
            </button>

            <button
                type="button"
                @click="emit('save-sale')"
                :disabled="cartCount === 0 || isProcessingSale"
                class="px-4 sm:px-5 py-2 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-500 hover:to-teal-500 text-white font-extrabold text-xs sm:text-sm shadow-md shadow-emerald-900/40 flex items-center gap-1.5 disabled:opacity-40 transition cursor-pointer"
                title="Save & Complete Sale [Ctrl+Enter]"
            >
                <svg v-if="isProcessingSale" class="w-4 h-4 animate-spin text-white" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                </svg>
                <CheckCircleIcon v-else class="w-4 h-4" />
                <span>{{ isProcessingSale ? 'Processing...' : 'SAVE SALE' }}</span>
                <kbd class="hidden sm:inline px-1.5 py-0.5 rounded bg-black/25 text-[10px] font-mono text-emerald-100">Ctrl+Enter</kbd>
            </button>
        </div>
    </footer>
</template>
