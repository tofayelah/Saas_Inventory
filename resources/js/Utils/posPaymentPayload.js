/**
 * Pure payment calculation, authorized-account resolution, and PosController::store()
 * payload serialization helpers for InoManage POS Terminal Phase 4.
 *
 * Security & contract invariants:
 * - Only selects from authenticated tenant `props.financialAccounts`.
 * - Never fabricates accounts, secrets, or successful payment state on client.
 * - Matches PosController::store() validation schema identically:
 *     financial_account_id, payment_reference (<= 100 chars),
 *     paid_amount, tendered_amount,
 *     split_payments: [{ financial_account_id, payment_method, amount, reference }]
 * - Guards against negative, NaN, or non-finite numeric amounts.
 */

export const PAYMENT_MODE_ACCOUNT_TYPES = {
    cash: ['cash'],
    card: ['bank', 'card'],
    mfs: ['mobile_banking', 'mfs'],
};

export const SPLIT_METHOD_ACCOUNT_TYPES = {
    cash: ['cash'],
    card: ['bank', 'card'],
    bank: ['bank', 'card'],
    bkash: ['mobile_banking', 'mfs'],
    nagad: ['mobile_banking', 'mfs'],
    rocket: ['mobile_banking', 'mfs'],
};

export function sanitizeNonNegativeAmount(value) {
    if (value === null || value === undefined || value === '') {
        return 0;
    }
    const num = Number(value);
    if (!Number.isFinite(num) || num < 0) {
        return 0;
    }
    return Number(num.toFixed(2));
}

export function isAuthorizedAccount(financialAccounts, accountId) {
    if (!Array.isArray(financialAccounts) || accountId === null || accountId === undefined || accountId === '') {
        return false;
    }
    const target = Number(accountId);
    if (!Number.isInteger(target) || target <= 0) {
        return false;
    }
    return financialAccounts.some((acc) => Number(acc?.id) === target);
}

/**
 * Resolve an authorized tenant account matching the requested payment mode or split method.
 * Falls back only to another authorized account from `financialAccounts`, never a fabricated ID.
 */
export function resolveAccountForMode(financialAccounts, modeOrMethod, preferredAccountId = null, allowFallback = true) {
    if (!Array.isArray(financialAccounts) || financialAccounts.length === 0) {
        return { account: null, matchedExactType: false };
    }

    const typeMap = PAYMENT_MODE_ACCOUNT_TYPES[modeOrMethod]
        || SPLIT_METHOD_ACCOUNT_TYPES[modeOrMethod]
        || ['cash'];

    if (isAuthorizedAccount(financialAccounts, preferredAccountId)) {
        const current = financialAccounts.find((a) => Number(a.id) === Number(preferredAccountId));
        if (current && typeMap.includes(String(current.type || '').toLowerCase())) {
            return { account: current, matchedExactType: true };
        }
    }

    const exact = financialAccounts.find(
        (a) => a.is_default && typeMap.includes(String(a.type || '').toLowerCase())
    ) || financialAccounts.find(
        (a) => typeMap.includes(String(a.type || '').toLowerCase())
    );

    if (exact) {
        return { account: exact, matchedExactType: true };
    }

    if (!allowFallback) {
        return { account: null, matchedExactType: false };
    }

    const fallback = isAuthorizedAccount(financialAccounts, preferredAccountId)
        ? financialAccounts.find((a) => Number(a.id) === Number(preferredAccountId))
        : (financialAccounts.find((a) => a.is_default) || financialAccounts[0]);

    return { account: fallback || null, matchedExactType: false };
}

/**
 * Compute live preview breakdown matching PosController::store() & Index.vue reactive state.
 * Server remains authoritative for posted totals, tax, stock, and order balances.
 */
export function computePaymentSummary({
    subtotal = 0,
    discountAmount = 0,
    taxAmount = 0,
    roundingDiff = 0,
    grandTotal = 0,
    paymentMode = 'cash',
    tenderedAmount = 0,
    splitLines = [],
}) {
    const grossSubtotal = sanitizeNonNegativeAmount(subtotal);
    const cleanDiscount = Math.min(grossSubtotal, sanitizeNonNegativeAmount(discountAmount));
    const discountPercentEffective = grossSubtotal > 0
        ? Number(((cleanDiscount / grossSubtotal) * 100).toFixed(2))
        : 0;
    const vatAmount = sanitizeNonNegativeAmount(taxAmount);
    const safeGrandTotal = sanitizeNonNegativeAmount(grandTotal);

    if (paymentMode === 'multi') {
        const validLines = Array.isArray(splitLines) ? splitLines : [];
        const splitAllocated = Number(
            validLines.reduce((sum, line) => sum + sanitizeNonNegativeAmount(line?.amount), 0).toFixed(2)
        );
        const paidAmount = Math.min(safeGrandTotal, splitAllocated);
        const changeAmount = Math.max(0, Number((splitAllocated - safeGrandTotal).toFixed(2)));
        const dueAmount = Math.max(0, Number((safeGrandTotal - paidAmount).toFixed(2)));

        return {
            grossSubtotal,
            discountAmount: cleanDiscount,
            discountPercentEffective,
            vatAmount,
            roundingDiff: Number.isFinite(Number(roundingDiff)) ? Number(Number(roundingDiff).toFixed(2)) : 0,
            totalBill: safeGrandTotal,
            grandTotal: safeGrandTotal,
            tenderedEffective: splitAllocated,
            paidAmount,
            changeAmount,
            dueAmount,
            splitAllocated,
            splitRemaining: dueAmount,
        };
    }

    const cleanTendered = sanitizeNonNegativeAmount(tenderedAmount);
    // Single-tender behavior preserved from PosController: positive manual tendered overrides;
    // empty/0 single-tender defaults to exact Total Bill at submission.
    const tenderedEffective = cleanTendered > 0 ? cleanTendered : safeGrandTotal;
    const paidAmount = Math.min(safeGrandTotal, tenderedEffective);
    const changeAmount = Math.max(0, Number((tenderedEffective - safeGrandTotal).toFixed(2)));
    const dueAmount = Math.max(0, Number((safeGrandTotal - paidAmount).toFixed(2)));

    return {
        grossSubtotal,
        discountAmount: cleanDiscount,
        discountPercentEffective,
        vatAmount,
        roundingDiff: Number.isFinite(Number(roundingDiff)) ? Number(Number(roundingDiff).toFixed(2)) : 0,
        totalBill: safeGrandTotal,
        grandTotal: safeGrandTotal,
        tenderedEffective,
        paidAmount,
        changeAmount,
        dueAmount,
        splitAllocated: 0,
        splitRemaining: 0,
    };
}

/**
 * Format bounded payment_reference (max 100 chars per PosController validation).
 */
export function formatPaymentReference(paymentMode, details = {}) {
    const clean = (val) => String(val ?? '').trim().replace(/\s+/g, ' ');

    if (paymentMode === 'card') {
        const parts = [];
        const cardType = clean(details.cardType);
        const bankName = clean(details.bankName);
        const refCode = clean(details.approvalCode);
        if (cardType) parts.push(`CARD:${cardType}`);
        if (bankName) parts.push(`Bank:${bankName}`);
        if (refCode) parts.push(`Ref:${refCode}`);
        const joined = parts.join('|');
        return joined ? joined.slice(0, 100) : null;
    }

    if (paymentMode === 'mfs') {
        const parts = [];
        const provider = clean(details.provider);
        const trxId = clean(details.trxId);
        const sender = clean(details.senderNumber);
        if (provider) parts.push(`MFS:${provider}`);
        if (sender) parts.push(`From:${sender}`);
        if (trxId) parts.push(`Trx:${trxId}`);
        const joined = parts.join('|');
        return joined ? joined.slice(0, 100) : null;
    }

    if (paymentMode === 'cash') {
        const cashRef = clean(details.cashReference);
        return cashRef ? cashRef.slice(0, 100) : null;
    }

    return null;
}

/**
 * Validate payment parameters client-side before sending POST /pos/store.
 * Server validation remains authoritative.
 */
export function validateCheckoutPayment({
    grandTotal = 0,
    paymentMode = 'cash',
    tenderedAmount = 0,
    selectedAccountId = null,
    financialAccounts = [],
    splitLines = [],
}) {
    const safeGrandTotal = sanitizeNonNegativeAmount(grandTotal);

    if (tenderedAmount !== null && tenderedAmount !== undefined && tenderedAmount !== '' && Number(tenderedAmount) < 0) {
        return { valid: false, message: 'Tendered amount cannot be negative.' };
    }

    if (paymentMode === 'multi') {
        if (!Array.isArray(splitLines) || splitLines.length === 0) {
            return { valid: false, message: 'Add at least one payment leg in Multi-Tender mode.' };
        }

        const positiveLines = [];
        for (let i = 0; i < splitLines.length; i += 1) {
            const line = splitLines[i];
            const rawAmt = Number(line?.amount);
            if (!Number.isFinite(rawAmt) || rawAmt < 0) {
                return { valid: false, message: `Payment leg #${i + 1} has an invalid negative amount.` };
            }
            if (rawAmt === 0) {
                continue;
            }
            if (rawAmt < 0.01) {
                return { valid: false, message: `Payment leg #${i + 1} amount must be at least 0.01.` };
            }
            const method = String(line?.payment_method || '').trim();
            if (!method) {
                return { valid: false, message: `Select a payment method for leg #${i + 1}.` };
            }
            if (
                Array.isArray(financialAccounts) &&
                financialAccounts.length > 0 &&
                !isAuthorizedAccount(financialAccounts, line?.financial_account_id)
            ) {
                return { valid: false, message: `Select a valid authorized account for payment leg #${i + 1}.` };
            }
            positiveLines.push({
                financial_account_id: line?.financial_account_id ? Number(line.financial_account_id) : null,
                payment_method: method.slice(0, 50),
                amount: Number(rawAmt.toFixed(2)),
                reference: line?.reference ? String(line.reference).trim().slice(0, 100) : null,
            });
        }

        if (positiveLines.length === 0 && safeGrandTotal > 0) {
            return { valid: false, message: 'Enter positive payment amounts for Multi-Tender checkout.' };
        }

        const splitSum = Number(positiveLines.reduce((s, l) => s + l.amount, 0).toFixed(2));
        if (splitSum <= 0 && safeGrandTotal > 0) {
            return { valid: false, message: 'Multi-Tender total must be greater than zero.' };
        }

        return { valid: true, positiveLines, splitSum };
    }

    if (
        Array.isArray(financialAccounts) &&
        financialAccounts.length > 0 &&
        selectedAccountId !== null &&
        selectedAccountId !== undefined &&
        !isAuthorizedAccount(financialAccounts, selectedAccountId)
    ) {
        return { valid: false, message: 'Selected deposit account is not authorized for this workspace.' };
    }

    return { valid: true, positiveLines: [], splitSum: 0 };
}

/**
 * Build payment fields for POST /pos/store payload preserving PosController::store() contract.
 */
export function buildCheckoutPaymentPayload({
    grandTotal = 0,
    paymentMode = 'cash',
    tenderedAmount = 0,
    selectedAccountId = null,
    financialAccounts = [],
    cardDetails = {},
    mfsDetails = {},
    cashReference = '',
    splitLines = [],
}) {
    const validation = validateCheckoutPayment({
        grandTotal,
        paymentMode,
        tenderedAmount,
        selectedAccountId,
        financialAccounts,
        splitLines,
    });

    if (!validation.valid) {
        return { ok: false, message: validation.message, fields: null };
    }

    const summary = computePaymentSummary({
        grandTotal,
        paymentMode,
        tenderedAmount,
        splitLines: validation.positiveLines,
    });

    if (paymentMode === 'multi') {
        const primarySplitAcc = validation.positiveLines[0]?.financial_account_id ?? (
            isAuthorizedAccount(financialAccounts, selectedAccountId) ? Number(selectedAccountId) : null
        );
        return {
            ok: true,
            summary,
            fields: {
                paid_amount: summary.paidAmount,
                tendered_amount: summary.tenderedEffective,
                financial_account_id: primarySplitAcc,
                payment_reference: null,
                split_payments: validation.positiveLines,
            },
        };
    }

    const authorizedAccountId = isAuthorizedAccount(financialAccounts, selectedAccountId)
        ? Number(selectedAccountId)
        : null;

    const refDetails = paymentMode === 'card'
        ? cardDetails
        : (paymentMode === 'mfs' ? mfsDetails : { cashReference });

    return {
        ok: true,
        summary,
        fields: {
            paid_amount: summary.paidAmount,
            tendered_amount: summary.tenderedEffective,
            financial_account_id: authorizedAccountId,
            payment_reference: formatPaymentReference(paymentMode, refDetails),
        },
    };
}

const SENSITIVE_REF_PATTERN = /\b(secret|password|passwd|pin|cvv|cvc|api[_-]?key|private[_-]?key|(?:access[_-]?|refresh[_-]?|auth[_-]?)?token|bearer|client_secret)\b/i;
const RAW_CARD_PAN_PATTERN = /\b(?:\d[ -]*?){13,19}\b/;

/**
 * Return safe bounded reference text for UI display, omitting secrets, tokens, or raw PANs.
 */
export function sanitizeDisplayReference(rawRef) {
    if (rawRef === null || rawRef === undefined) {
        return null;
    }
    const text = String(rawRef).trim().replace(/\s+/g, ' ');
    if (!text) {
        return null;
    }
    if (SENSITIVE_REF_PATTERN.test(text) || RAW_CARD_PAN_PATTERN.test(text)) {
        return null;
    }
    return text.slice(0, 100);
}

/**
 * Normalize backend or split payment method code into a clean display label.
 */
export function normalizePaymentMethodLabel(method) {
    const m = String(method ?? '').trim().toLowerCase();
    const map = {
        cash: 'Cash',
        card: 'Card',
        bank: 'Bank / Card',
        bkash: 'bKash',
        nagad: 'Nagad',
        rocket: 'Rocket',
        upay: 'Upay',
        mfs: 'MFS',
        mobile_banking: 'MFS',
        multi: 'Multi-Tender',
    };
    return map[m] || (m ? m.charAt(0).toUpperCase() + m.slice(1) : 'Payment');
}

function classifySingleModeFromCode(code, paymentReference = null) {
    const normalized = String(code ?? '').trim().toLowerCase();
    if (['card', 'bank'].includes(normalized)) return 'card';
    if (['mobile_banking', 'mfs', 'bkash', 'nagad', 'rocket', 'upay'].includes(normalized)) return 'mfs';
    if (normalized === 'cash') return 'cash';

    const ref = String(paymentReference ?? '').trim().toUpperCase();
    if (ref.startsWith('CARD:')) return 'card';
    if (ref.startsWith('MFS:')) return 'mfs';
    return null;
}

/**
 * Build confirmed success-modal order state strictly from verified server checkout response
 * and confirmed submission payload (never trusting a stale UI tab when server data differs).
 */
export function buildSuccessModalOrderState({
    serverData = {},
    submittedPayload = {},
    paymentMode = 'cash',
    financialAccounts = [],
    fallbackInvoicePageUrl = '',
}) {
    const totalAmount = sanitizeNonNegativeAmount(serverData?.total_amount);
    const paidAmount = sanitizeNonNegativeAmount(serverData?.paid_amount);
    const tenderedAmount = serverData?.tendered_amount !== undefined
        ? sanitizeNonNegativeAmount(serverData.tendered_amount)
        : paidAmount;
    const dueAmount = serverData?.due_amount !== undefined
        ? sanitizeNonNegativeAmount(serverData.due_amount)
        : Math.max(0, Number((totalAmount - paidAmount).toFixed(2)));
    const changeAmount = serverData?.change_amount !== undefined
        ? sanitizeNonNegativeAmount(serverData.change_amount)
        : Math.max(0, Number((tenderedAmount - totalAmount).toFixed(2)));

    const isPartial = dueAmount > 0;
    const rawServerSplits = Array.isArray(serverData?.split_payments) && serverData.split_payments.length > 0
        ? serverData.split_payments
        : null;
    const rawServerSingleMethod = serverData?.payment_method ? String(serverData.payment_method).trim().toLowerCase() : null;

    let resolvedMode = 'cash';
    let breakdownLines = [];
    let safeReference = null;

    const findAccountName = (accountId) => {
        if (!accountId || !Array.isArray(financialAccounts)) return null;
        return financialAccounts.find((a) => Number(a?.id) === Number(accountId))?.name || null;
    };

    if (rawServerSplits) {
        resolvedMode = 'multi';
        breakdownLines = rawServerSplits
            .map((leg) => ({
                method: String(leg?.payment_method ?? 'payment').toLowerCase(),
                method_label: normalizePaymentMethodLabel(leg?.payment_method),
                account_name: findAccountName(leg?.financial_account_id),
                amount: sanitizeNonNegativeAmount(leg?.amount),
                reference: sanitizeDisplayReference(leg?.reference),
            }))
            .filter((l) => l.amount > 0);
    } else if (rawServerSingleMethod && rawServerSingleMethod !== 'multi') {
        resolvedMode = classifySingleModeFromCode(rawServerSingleMethod, serverData?.payment_reference ?? submittedPayload?.payment_reference) || 'cash';
        safeReference = sanitizeDisplayReference(serverData?.payment_reference ?? submittedPayload?.payment_reference);
    } else if (Array.isArray(submittedPayload?.split_payments) && submittedPayload.split_payments.length > 0) {
        resolvedMode = 'multi';
        breakdownLines = submittedPayload.split_payments
            .map((leg) => ({
                method: String(leg?.payment_method ?? 'payment').toLowerCase(),
                method_label: normalizePaymentMethodLabel(leg?.payment_method),
                account_name: findAccountName(leg?.financial_account_id),
                amount: sanitizeNonNegativeAmount(leg?.amount),
                reference: sanitizeDisplayReference(leg?.reference),
            }))
            .filter((l) => l.amount > 0);
    } else {
        const accountId = serverData?.financial_account_id ?? submittedPayload?.financial_account_id ?? null;
        const accountObj = Array.isArray(financialAccounts)
            ? financialAccounts.find((a) => Number(a?.id) === Number(accountId))
            : null;
        const refCandidate = serverData?.payment_reference ?? submittedPayload?.payment_reference ?? null;
        resolvedMode = classifySingleModeFromCode(null, refCandidate)
            || classifySingleModeFromCode(accountObj?.type, refCandidate)
            || (['cash', 'card', 'mfs'].includes(paymentMode) ? paymentMode : 'cash');
        safeReference = sanitizeDisplayReference(refCandidate);
    }

    const modeMeta = {
        cash: { label: 'Cash Tendered', badge: 'Cash', heading: 'Payment Breakdown' },
        card: { label: 'Card Payment', badge: 'Card', heading: 'Payment Breakdown' },
        mfs: { label: 'MFS Payment', badge: 'bKash / MFS', heading: 'Payment Breakdown' },
        multi: { label: 'Payment Breakdown', badge: 'Multi-Tender', heading: 'Payment Breakdown' },
    }[resolvedMode] || { label: 'Payment Amount', badge: 'Payment', heading: 'Payment Breakdown' };

    return {
        order_id: serverData?.order_id ?? null,
        order_number: serverData?.order_number ?? '',
        total_amount: totalAmount,
        paid_amount: paidAmount,
        tendered: tenderedAmount,
        change: changeAmount,
        due: dueAmount,
        is_partial: isPartial,
        status_heading: isPartial ? 'Partial Payment Recorded' : 'Payment Received!',
        payment_mode: resolvedMode,
        payment_badge: modeMeta.badge,
        tender_label: modeMeta.label,
        payment_reference: safeReference,
        breakdown_lines: breakdownLines,
        pos_slip_url: serverData?.pos_slip_url ?? null,
        invoice_url: serverData?.invoice_url ?? null,
        pos_invoice_page_url: serverData?.pos_invoice_page_url || fallbackInvoicePageUrl,
    };
}
