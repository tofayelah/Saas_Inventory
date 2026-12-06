/**
 * Scoped & validated browser persistence helpers for InoManage POS Terminal.
 *
 * Security & data integrity invariants:
 * - Keys are strictly scoped by authenticated tenant (`teamId`) and user (`userId`):
 *     inomanage_pos_cart_t{teamId}_u{userId}
 *     inomanage_pos_parked_t{teamId}_u{userId}
 * - Never reads unscoped legacy keys (`pos_active_cart`, `pos_parked_carts`) as authoritative data.
 * - Never trusts stored unit prices, costs, stock counts, or order totals; always re-hydrates
 *   item metadata and pricing directly from live Inertia POS `products` props.
 * - Never persists payment credentials, card/MFS numbers, secrets, or tokens.
 * - Server remains authoritative for stock, pricing, tax, and totals on checkout.
 */

const STORAGE_SCHEMA_VERSION = 1;

function normalizePositiveId(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }
    const numeric = Number(value);
    if (!Number.isInteger(numeric) || numeric <= 0) {
        return null;
    }
    return numeric;
}

/**
 * Resolve tenant- and user-scoped localStorage keys.
 * Returns null if either teamId or userId is missing or invalid (fail-closed).
 */
export function getScopedPosStorageKeys(teamId, userId) {
    const safeTeamId = normalizePositiveId(teamId);
    const safeUserId = normalizePositiveId(userId);

    if (!safeTeamId || !safeUserId) {
        return null;
    }

    return {
        teamId: safeTeamId,
        userId: safeUserId,
        cartKey: `inomanage_pos_cart_t${safeTeamId}_u${safeUserId}`,
        parkedKey: `inomanage_pos_parked_t${safeTeamId}_u${safeUserId}`,
    };
}

/**
 * Strip stored cart items down to safe structural identifiers and positive quantities.
 * Intentionally excludes payment details, secrets, and authoritative prices/totals.
 */
export function serializeCartForStorage(cartItems) {
    if (!Array.isArray(cartItems)) {
        return [];
    }

    const sanitized = [];
    for (const item of cartItems) {
        if (!item || typeof item !== 'object') {
            continue;
        }
        const productId = normalizePositiveId(item.product_id);
        if (!productId) {
            continue;
        }
        const variantId = normalizePositiveId(item.product_variant_id);
        const rawQty = Number(item.quantity);
        if (!Number.isFinite(rawQty) || rawQty < 1) {
            continue;
        }

        sanitized.push({
            product_id: productId,
            product_variant_id: variantId,
            quantity: Number(rawQty.toFixed(2)),
        });
    }

    return sanitized;
}

/**
 * Hydrate stored cart items strictly against live POS catalog products.
 * Validates product & variant identity, overwrites pricing/SKU/stock from live props,
 * merges duplicate keys, clamps over-stock quantities, and drops stale/out-of-stock entries.
 */
export function hydrateCartItems(rawItems, liveProducts) {
    if (!Array.isArray(rawItems) || !Array.isArray(liveProducts)) {
        return {
            items: [],
            droppedCount: Array.isArray(rawItems) ? rawItems.length : 0,
            adjustedCount: 0,
        };
    }

    const productMap = new Map();
    for (const prod of liveProducts) {
        const pid = normalizePositiveId(prod?.id);
        if (pid) {
            productMap.set(pid, prod);
        }
    }

    const hydratedByKey = new Map();
    let droppedCount = 0;
    let adjustedCount = 0;

    for (const raw of rawItems) {
        if (!raw || typeof raw !== 'object') {
            droppedCount += 1;
            continue;
        }

        const productId = normalizePositiveId(raw.product_id);
        if (!productId) {
            droppedCount += 1;
            continue;
        }

        const prod = productMap.get(productId);
        if (!prod) {
            droppedCount += 1;
            continue;
        }

        const hasVariants = Boolean(prod.has_variants) && Array.isArray(prod.variants) && prod.variants.length > 0;
        const requestedVariantId = normalizePositiveId(raw.product_variant_id);
        let matchedVariant = null;

        if (hasVariants) {
            if (!requestedVariantId) {
                droppedCount += 1;
                continue;
            }
            matchedVariant = prod.variants.find((v) => normalizePositiveId(v?.id) === requestedVariantId) || null;
            if (!matchedVariant) {
                droppedCount += 1;
                continue;
            }
        } else if (requestedVariantId !== null) {
            // Stored item claims a variant that does not exist on this non-variant product
            droppedCount += 1;
            continue;
        }

        const availableStock = Number(matchedVariant ? (matchedVariant.stock ?? 0) : (prod.stock ?? 0));
        if (!Number.isFinite(availableStock) || availableStock <= 0) {
            droppedCount += 1;
            continue;
        }

        let qty = Number(raw.quantity);
        if (!Number.isFinite(qty) || qty < 1) {
            qty = 1;
            adjustedCount += 1;
        }
        qty = Number(qty.toFixed(2));

        const key = matchedVariant ? `${productId}-v${matchedVariant.id}` : `${productId}-simple`;
        const existing = hydratedByKey.get(key);
        const combinedQty = existing ? Number((existing.quantity + qty).toFixed(2)) : qty;
        let finalQty = combinedQty;
        if (combinedQty > availableStock) {
            finalQty = availableStock;
            adjustedCount += 1;
        }

        const liveUnitPrice = Number(matchedVariant ? matchedVariant.unit_price : prod.unit_price);

        hydratedByKey.set(key, {
            key,
            product_id: productId,
            product_variant_id: matchedVariant ? normalizePositiveId(matchedVariant.id) : null,
            name: prod.name,
            variant_name: matchedVariant ? matchedVariant.name : null,
            attributes: matchedVariant ? matchedVariant.attributes : null,
            sku: matchedVariant ? matchedVariant.sku : prod.sku,
            unit_price: Number.isFinite(liveUnitPrice) ? liveUnitPrice : 0,
            cost_price: Number(prod.cost_price ?? 0) || 0,
            quantity: finalQty,
            warranty_days: Number(prod.warranty_days ?? 0) || 0,
            stock: availableStock,
            unit: prod.unit || 'pcs',
            image_url: prod.image_url || null,
        });
    }

    return {
        items: Array.from(hydratedByKey.values()),
        droppedCount,
        adjustedCount,
    };
}

/**
 * Refresh an in-memory cart against updated live POS `products` props.
 */
export function reconcileLiveCart(currentCart, liveProducts) {
    return hydrateCartItems(serializeCartForStorage(currentCart), liveProducts);
}

/**
 * Resolve a valid customer ID from live tenant customer list, falling back to defaultCustomerId.
 */
export function resolveValidCustomerId(candidateId, liveCustomers, defaultCustomerId = null) {
    const safeCandidate = normalizePositiveId(candidateId);
    if (safeCandidate && Array.isArray(liveCustomers)) {
        const found = liveCustomers.find((c) => normalizePositiveId(c?.id) === safeCandidate);
        if (found) {
            return found.id;
        }
    }

    const safeDefault = normalizePositiveId(defaultCustomerId);
    if (safeDefault && Array.isArray(liveCustomers)) {
        const foundDefault = liveCustomers.find((c) => normalizePositiveId(c?.id) === safeDefault);
        if (foundDefault) {
            return foundDefault.id;
        }
    }

    return Array.isArray(liveCustomers) && liveCustomers.length > 0 ? liveCustomers[0].id : null;
}

/**
 * Compute live non-authoritative summary preview for a cart item list.
 */
export function computeCartSummaryPreview(items, discountType = 'fixed', discountValue = 0, taxPercent = 0) {
    const list = Array.isArray(items) ? items : [];
    const totalQuantity = Number(list.reduce((sum, it) => sum + (Number(it.quantity) || 0), 0).toFixed(2));
    const subtotal = list.reduce((sum, it) => sum + (Number(it.quantity) || 0) * (Number(it.unit_price) || 0), 0);
    const cleanDiscountVal = Math.max(0, Number(discountValue) || 0);
    const discountAmount = discountType === 'percent'
        ? Math.min(subtotal, (subtotal * cleanDiscountVal) / 100)
        : Math.min(subtotal, cleanDiscountVal);
    const afterDiscount = Math.max(0, subtotal - discountAmount);
    const taxAmount = (afterDiscount * Math.max(0, Number(taxPercent) || 0)) / 100;
    const total = Math.round(Math.max(0, afterDiscount + taxAmount));

    return {
        itemCount: list.length,
        totalQuantity,
        subtotal,
        discountAmount,
        taxAmount,
        total,
    };
}

/**
 * Serialize parked carts with structural identifiers only (no prices/totals/payment secrets).
 */
export function serializeParkedCartsForStorage(parkedCarts) {
    if (!Array.isArray(parkedCarts)) {
        return [];
    }

    return parkedCarts
        .map((park) => {
            if (!park || typeof park !== 'object') {
                return null;
            }
            const items = serializeCartForStorage(park.items);
            if (items.length === 0) {
                return null;
            }
            return {
                id: Number(park.id) || Date.now(),
                date: typeof park.date === 'string' ? park.date.slice(0, 32) : '',
                items,
                customer_id: normalizePositiveId(park.customer_id),
                discount_type: park.discount_type === 'percent' ? 'percent' : 'fixed',
                discount_value: Math.max(0, Number(park.discount_value) || 0),
                tax_percent: Math.max(0, Number(park.tax_percent) || 0),
                notes: typeof park.notes === 'string' ? park.notes.slice(0, 500) : '',
            };
        })
        .filter(Boolean);
}

/**
 * Hydrate parked carts against live products & customers, dropping empty/stale tickets
 * and recalculating display totals from live props.
 */
export function hydrateParkedCarts(rawParkedCarts, liveProducts, liveCustomers = [], defaultCustomerId = null) {
    if (!Array.isArray(rawParkedCarts)) {
        return {
            carts: [],
            skippedParkedCount: 0,
            adjustedItemCount: 0,
        };
    }

    const hydrated = [];
    let skippedParkedCount = 0;
    let adjustedItemCount = 0;

    for (const park of rawParkedCarts) {
        if (!park || typeof park !== 'object') {
            skippedParkedCount += 1;
            continue;
        }

        const { items, droppedCount, adjustedCount } = hydrateCartItems(park.items, liveProducts);
        adjustedItemCount += droppedCount + adjustedCount;

        if (items.length === 0) {
            skippedParkedCount += 1;
            continue;
        }

        const discountType = park.discount_type === 'percent' ? 'percent' : 'fixed';
        const discountValue = Math.max(0, Number(park.discount_value) || 0);
        const taxPercent = Math.max(0, Number(park.tax_percent) || 0);
        const customerId = resolveValidCustomerId(park.customer_id, liveCustomers, defaultCustomerId);
        const customerObj = Array.isArray(liveCustomers)
            ? liveCustomers.find((c) => Number(c?.id) === Number(customerId))
            : null;
        const summary = computeCartSummaryPreview(items, discountType, discountValue, taxPercent);

        hydrated.push({
            id: Number(park.id) || Date.now(),
            date: typeof park.date === 'string' && park.date ? park.date : '',
            items,
            item_count: summary.itemCount,
            total_quantity: summary.totalQuantity,
            subtotal: summary.subtotal,
            total: summary.total,
            customer_id: customerId,
            customer_name: customerObj?.name || 'Walk-in Customer',
            discount_type: discountType,
            discount_value: discountValue,
            tax_percent: taxPercent,
            notes: typeof park.notes === 'string' ? park.notes.slice(0, 500) : '',
        });
    }

    return {
        carts: hydrated,
        skippedParkedCount,
        adjustedItemCount,
    };
}

/**
 * Write a tenant- and user-scoped envelope to Web Storage.
 */
export function writeScopedStorage(storage, key, teamId, userId, data) {
    if (!storage || !key) {
        return false;
    }
    const safeTeamId = normalizePositiveId(teamId);
    const safeUserId = normalizePositiveId(userId);
    if (!safeTeamId || !safeUserId) {
        return false;
    }

    try {
        const envelope = {
            v: STORAGE_SCHEMA_VERSION,
            team_id: safeTeamId,
            user_id: safeUserId,
            updated_at: Date.now(),
            data,
        };
        storage.setItem(key, JSON.stringify(envelope));
        return true;
    } catch {
        return false;
    }
}

/**
 * Read and verify a tenant- and user-scoped envelope from Web Storage.
 * Rejects malformed JSON, missing envelopes, or cross-tenant/cross-user envelopes.
 */
export function readScopedStorage(storage, key, teamId, userId) {
    if (!storage || !key) {
        return null;
    }
    const safeTeamId = normalizePositiveId(teamId);
    const safeUserId = normalizePositiveId(userId);
    if (!safeTeamId || !safeUserId) {
        return null;
    }

    try {
        const raw = storage.getItem(key);
        if (!raw) {
            return null;
        }
        const parsed = JSON.parse(raw);
        if (
            !parsed ||
            typeof parsed !== 'object' ||
            parsed.v !== STORAGE_SCHEMA_VERSION ||
            normalizePositiveId(parsed.team_id) !== safeTeamId ||
            normalizePositiveId(parsed.user_id) !== safeUserId
        ) {
            return null;
        }
        return parsed.data ?? null;
    } catch {
        return null;
    }
}

/**
 * Remove a scoped storage key cleanly.
 */
export function removeScopedStorage(storage, key) {
    if (!storage || !key) {
        return;
    }
    try {
        storage.removeItem(key);
    } catch {
        // Ignore storage quota/privacy mode failures
    }
}
