/**
 * Generate a client-side idempotency key for financial submissions.
 * Retain the returned key across network retries/double-clicks; rotate only after success or when starting a new operation.
 */
export function generateIdempotencyKey(prefix = 'fin') {
    const cleanPrefix = String(prefix || 'fin').replace(/[^A-Za-z0-9_-]/g, '').slice(0, 16) || 'fin';
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return `${cleanPrefix}-${crypto.randomUUID()}`;
    }
    const rand = () => Math.floor((1 + Math.random()) * 0x10000).toString(16).substring(1);
    return `${cleanPrefix}-${Date.now().toString(36)}-${rand()}${rand()}${rand()}`;
}
