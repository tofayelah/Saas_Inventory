import { ref, onMounted, onUnmounted, unref } from 'vue';

const NON_TEXT_INPUT_TYPES = new Set([
    'button',
    'submit',
    'reset',
    'checkbox',
    'radio',
    'file',
    'image',
    'range',
    'color',
]);

const MODIFIER_ONLY_KEYS = new Set([
    'Shift',
    'Control',
    'Alt',
    'Meta',
    'CapsLock',
]);

/**
 * Determine whether keyboard events from the target element belong to normal form input
 * rather than a global background HID barcode scanner stream.
 */
export function isScannerEditableTarget(target) {
    if (!target || typeof target !== 'object') {
        return false;
    }

    const attr = target.getAttribute?.('data-barcode-scanner');
    if (target.dataset?.barcodeScanner === 'true' || attr === 'true') {
        return false;
    }

    if (target.isContentEditable) {
        return true;
    }

    const tag = String(target.tagName || '').toLowerCase();
    if (tag === 'textarea' || tag === 'select') {
        return true;
    }

    if (tag === 'input') {
        const inputType = String(target.type || 'text').toLowerCase();
        return !NON_TEXT_INPUT_TYPES.has(inputType);
    }

    return false;
}

/**
 * Determine whether focus sits inside an open dialog/modal overlay.
 */
export function isInsideModalDialog(target) {
    if (!target || typeof target.closest !== 'function') {
        return false;
    }

    return Boolean(target.closest('[role="dialog"], [aria-modal="true"]'));
}

/**
 * Global HID hardware barcode scanner listener (USB / Bluetooth / 2.4GHz guns).
 * Hardware scanners burst characters rapidly (<= maxInterval ms) followed by Enter or Tab.
 *
 * @param {Object} options
 * @param {Function} options.onScan - Callback with (barcode: string)
 * @param {number} [options.minLength=3] - Minimum barcode string length
 * @param {number} [options.maxInterval=50] - Max milliseconds between scanner characters
 * @param {import('vue').Ref<boolean>|boolean} [options.enabled=true] - Toggle listening
 * @param {boolean} [options.allowInModals=false] - Allow scanner capture while focus is inside a modal dialog
 */
export function useBarcodeScanner(options = {}) {
    const {
        onScan,
        minLength = 3,
        maxInterval = 50,
        enabled = true,
        allowInModals = false,
    } = options;

    const buffer = ref('');
    const lastKeyTime = ref(0);
    const lastScannedCode = ref('');
    const isScanning = ref(false);

    function resetBuffer() {
        buffer.value = '';
        isScanning.value = false;
    }

    function handleKeydown(e) {
        if (!unref(enabled)) {
            resetBuffer();
            return;
        }

        // Never intercept modified browser/OS/POS shortcuts (Ctrl/Alt/Meta combos)
        if (e.ctrlKey || e.altKey || e.metaKey) {
            resetBuffer();
            return;
        }

        if (MODIFIER_ONLY_KEYS.has(e.key)) {
            return;
        }

        // Guard active form inputs and modal dialogs so manual typing & Tab/Enter stay intact
        if ((!allowInModals && isInsideModalDialog(e.target)) || isScannerEditableTarget(e.target)) {
            resetBuffer();
            return;
        }

        const now = Date.now();
        const delta = now - lastKeyTime.value;
        lastKeyTime.value = now;

        if (e.key === 'Enter' || e.key === 'Tab') {
            const scannedText = buffer.value.trim();
            const terminatorWindow = Math.max(maxInterval * 2, 100);
            const isRapidTerminator = delta <= terminatorWindow;

            if (scannedText.length >= minLength && isRapidTerminator) {
                e.preventDefault();
                e.stopPropagation();

                lastScannedCode.value = scannedText;
                resetBuffer();

                if (typeof onScan === 'function') {
                    onScan(scannedText);
                }
                return;
            }

            resetBuffer();
            return;
        }

        // Only buffer printable single characters; navigation/function keys clear stale scanner buffers
        if (e.key && e.key.length === 1) {
            if (delta > maxInterval) {
                buffer.value = e.key;
            } else {
                buffer.value += e.key;
            }
            isScanning.value = buffer.value.length >= 2;
            return;
        }

        resetBuffer();
    }

    onMounted(() => {
        if (typeof window !== 'undefined') {
            window.addEventListener('keydown', handleKeydown, true);
        }
    });

    onUnmounted(() => {
        if (typeof window !== 'undefined') {
            window.removeEventListener('keydown', handleKeydown, true);
        }
    });

    return {
        buffer,
        lastScannedCode,
        isScanning,
        handleKeydown,
        resetBuffer,
    };
}
