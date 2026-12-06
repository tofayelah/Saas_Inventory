import test from 'node:test';
import assert from 'node:assert/strict';
import {
    useBarcodeScanner,
    isScannerEditableTarget,
    isInsideModalDialog,
} from 'file:///d:/Project/Saas_inventory/resources/js/Composables/useBarcodeScanner.js';

function createMockEvent({
    key,
    target = { tagName: 'BODY', isContentEditable: false },
    ctrlKey = false,
    altKey = false,
    metaKey = false,
} = {}) {
    let prevented = false;
    let stopped = false;
    return {
        key,
        target,
        ctrlKey,
        altKey,
        metaKey,
        preventDefault() {
            prevented = true;
        },
        stopPropagation() {
            stopped = true;
        },
        get defaultPrevented() {
            return prevented;
        },
        get propagationStopped() {
            return stopped;
        },
    };
}

function sendBarcodeSequence(scanner, chars, terminator, target) {
    const events = [];
    for (const ch of chars) {
        const ev = createMockEvent({ key: ch, target });
        scanner.handleKeydown(ev);
        events.push(ev);
    }
    if (terminator) {
        const endEv = createMockEvent({ key: terminator, target });
        scanner.handleKeydown(endEv);
        events.push(endEv);
        return { events, endEv };
    }
    return { events, endEv: null };
}

test('POS-UAT-DEF-03: captures rapid HID scan ending with Tab or Enter', () => {
    const scanned = [];
    const scanner = useBarcodeScanner({
        onScan: (code) => scanned.push(code),
        minLength: 3,
        maxInterval: 50,
    });

    const bodyTarget = { tagName: 'BODY', isContentEditable: false };
    const tabScan = sendBarcodeSequence(scanner, '8801234', 'Tab', bodyTarget);
    assert.deepEqual(scanned, ['8801234']);
    assert.equal(tabScan.endEv.defaultPrevented, true);
    assert.equal(tabScan.endEv.propagationStopped, true);

    const enterScan = sendBarcodeSequence(scanner, 'PB-20K', 'Enter', bodyTarget);
    assert.deepEqual(scanned, ['8801234', 'PB-20K']);
    assert.equal(enterScan.endEv.defaultPrevented, true);
});

test('POS-UAT-DEF-03: ignores editable form inputs/textareas/selects while allowing explicit scanner search input', () => {
    const scanned = [];
    const scanner = useBarcodeScanner({
        onScan: (code) => scanned.push(code),
        minLength: 3,
        maxInterval: 50,
    });

    const regularInput = { tagName: 'INPUT', type: 'text', isContentEditable: false, dataset: {} };
    const numberInput = { tagName: 'INPUT', type: 'number', isContentEditable: false, dataset: {} };
    const textArea = { tagName: 'TEXTAREA', isContentEditable: false, dataset: {} };
    const selectBox = { tagName: 'SELECT', isContentEditable: false, dataset: {} };
    const contentEditableDiv = { tagName: 'DIV', isContentEditable: true, dataset: {} };
    const scannerSearchInput = {
        tagName: 'INPUT',
        type: 'text',
        isContentEditable: false,
        dataset: { barcodeScanner: 'true' },
    };

    assert.equal(isScannerEditableTarget(regularInput), true);
    assert.equal(isScannerEditableTarget(numberInput), true);
    assert.equal(isScannerEditableTarget(textArea), true);
    assert.equal(isScannerEditableTarget(selectBox), true);
    assert.equal(isScannerEditableTarget(contentEditableDiv), true);
    assert.equal(isScannerEditableTarget(scannerSearchInput), false);

    for (const target of [regularInput, numberInput, textArea, selectBox, contentEditableDiv]) {
        const res = sendBarcodeSequence(scanner, '12345', 'Tab', target);
        assert.equal(res.endEv.defaultPrevented, false);
    }
    assert.deepEqual(scanned, []);

    const searchRes = sendBarcodeSequence(scanner, '880999', 'Tab', scannerSearchInput);
    assert.equal(searchRes.endEv.defaultPrevented, true);
    assert.deepEqual(scanned, ['880999']);
});

test('POS-UAT-DEF-03: ignores events inside modal dialogs and preserves Ctrl/Alt/Meta browser shortcuts', () => {
    const scanned = [];
    const scanner = useBarcodeScanner({
        onScan: (code) => scanned.push(code),
        minLength: 3,
        maxInterval: 50,
    });

    const modalChild = {
        tagName: 'DIV',
        isContentEditable: false,
        closest(selector) {
            return selector.includes('[role="dialog"]') ? { role: 'dialog' } : null;
        },
    };
    assert.equal(isInsideModalDialog(modalChild), true);

    const modalRes = sendBarcodeSequence(scanner, '880111', 'Enter', modalChild);
    assert.equal(modalRes.endEv.defaultPrevented, false);
    assert.deepEqual(scanned, []);

    // Modified shortcuts (Ctrl+T, Alt+N, Meta+Enter) must never be intercepted or buffered
    const ctrlEv = createMockEvent({ key: 't', ctrlKey: true });
    const altEv = createMockEvent({ key: 'n', altKey: true });
    const metaEnter = createMockEvent({ key: 'Enter', metaKey: true });
    scanner.handleKeydown(ctrlEv);
    scanner.handleKeydown(altEv);
    scanner.handleKeydown(metaEnter);
    assert.equal(ctrlEv.defaultPrevented, false);
    assert.equal(altEv.defaultPrevented, false);
    assert.equal(metaEnter.defaultPrevented, false);
    assert.deepEqual(scanned, []);
});

test('POS-UAT-DEF-03: respects enabled=false ref/boolean state', () => {
    const scanned = [];
    const scanner = useBarcodeScanner({
        onScan: (code) => scanned.push(code),
        enabled: false,
    });

    const res = sendBarcodeSequence(scanner, '880222', 'Tab', { tagName: 'BODY' });
    assert.equal(res.endEv.defaultPrevented, false);
    assert.deepEqual(scanned, []);
});
