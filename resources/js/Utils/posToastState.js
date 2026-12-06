/**
 * Manage POS floating toast state and timer ownership cleanly across retries,
 * confirmed checkout success, manual dismissal, and component unmount.
 */

export const CHECKOUT_ERROR_TOAST_CATEGORY = 'checkout-error';

/**
 * Cancel any active timer on a toast state object.
 */
export function clearToastTimer(toastState, clearTimer = clearTimeout) {
    if (toastState && toastState.timer) {
        clearTimer(toastState.timer);
        toastState.timer = null;
    }
}

/**
 * Show a toast notification while replacing any prior owned timer (preventing duplicate timers).
 */
export function showToastState(
    toastState,
    message,
    type = 'error',
    {
        category = 'general',
        durationMs = 4000,
        setTimer = setTimeout,
        clearTimer = clearTimeout,
    } = {}
) {
    if (!toastState) {
        return null;
    }

    clearToastTimer(toastState, clearTimer);

    const nextSeq = (Number(toastState.sequence) || 0) + 1;
    toastState.sequence = nextSeq;
    toastState.message = message;
    toastState.type = type;
    toastState.category = category;
    toastState.show = true;

    toastState.timer = setTimer(() => {
        if (toastState.sequence !== nextSeq) {
            return;
        }
        toastState.show = false;
        toastState.timer = null;
    }, durationMs);

    return nextSeq;
}

/**
 * Dismiss a toast immediately and cancel its timer only when its category matches.
 * Preserves unrelated notifications (e.g. scan/mode/hold alerts).
 */
export function clearToastByCategory(
    toastState,
    category = CHECKOUT_ERROR_TOAST_CATEGORY,
    clearTimer = clearTimeout
) {
    if (!toastState || toastState.category !== category) {
        return false;
    }

    clearToastTimer(toastState, clearTimer);
    toastState.sequence = (Number(toastState.sequence) || 0) + 1;
    toastState.show = false;
    toastState.message = '';
    toastState.category = 'general';
    return true;
}

/**
 * Dismiss any active toast and clean up its owned timer (for user close & onUnmounted).
 */
export function dismissToastState(toastState, clearTimer = clearTimeout) {
    if (!toastState) {
        return;
    }

    clearToastTimer(toastState, clearTimer);
    toastState.sequence = (Number(toastState.sequence) || 0) + 1;
    toastState.show = false;
}
