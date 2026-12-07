import assert from 'node:assert/strict';
import { beforeEach, describe, test } from 'node:test';

/**
 * RecordFilters.js runs in the module frame and attaches the active filter to
 * core's download form, which lives in the top document. The stand-ins below
 * are the few parts of both documents the forwarder touches.
 */
function createDocument() {
    const listeners = new Map();
    const elements = new Map();
    return {
        readyState: 'complete',
        elements,
        addEventListener(type, listener) {
            if (!listeners.has(type)) {
                listeners.set(type, new Set());
            }
            listeners.get(type).add(listener);
        },
        removeEventListener(type, listener) {
            listeners.get(type)?.delete(listener);
        },
        dispatch(type, event) {
            [...(listeners.get(type) ?? [])].forEach((listener) => listener(event));
        },
        listenerCount(type) {
            return listeners.get(type)?.size ?? 0;
        },
        getElementById(id) {
            return elements.get(id) ?? null;
        },
        querySelector() {
            return null;
        },
        querySelectorAll() {
            return [];
        },
        createElement(tagName) {
            return {
                tagName: tagName.toUpperCase(),
                attributes: {},
                setAttribute(name, value) {
                    this.attributes[name] = value;
                },
            };
        },
    };
}

/**
 * The download form as a browser exposes it: it has a field named "id", and a
 * form offers its fields as properties, so `form.id` is that field and not the
 * id attribute of the form.
 */
function createDownloadForm(ownerDocument, tableName) {
    const appended = [];
    const tableInput = { name: 'table', value: tableName };
    const form = {
        id: { name: 'id', value: '2' },
        tagName: 'FORM',
        ownerDocument,
        appended,
        appendChild(node) {
            appended.push(node);
        },
        querySelector(selector) {
            return selector === 'input[name="table"]' ? tableInput : null;
        },
        querySelectorAll() {
            return [];
        },
    };
    ownerDocument.elements.set('downloadSettingsForm', form);
    ownerDocument.querySelector = (selector) => (selector === '#downloadSettingsForm input[name="table"]' ? tableInput : null);
    return form;
}

const moduleDocument = createDocument();
let topDocument = createDocument();
globalThis.document = moduleDocument;
globalThis.window = {
    get top() {
        return { document: topDocument };
    },
    addEventListener() {},
    removeEventListener() {},
};

const { default: recordFilters } = await import('../../Resources/Public/JavaScript/RecordFilters.js');

const activeFilters = () => new Map([
    ['tt_content', { hidden: '1', dateRange: { from: '2026-01-01', to: '' }, title: '' }],
]);

describe('record download with an active filter', () => {
    beforeEach(() => {
        topDocument = createDocument();
    });

    test('the filter of the table is added to the download form', () => {
        const form = createDownloadForm(topDocument, 'tt_content');
        recordFilters.armDownloadForwarder(activeFilters());

        topDocument.dispatch('submit', { target: form });

        assert.deepEqual(
            form.appended.map((input) => [input.name, input.value]),
            [
                ['recordFilters[tt_content][hidden]', '1'],
                ['recordFilters[tt_content][dateRange][from]', '2026-01-01'],
            ],
        );
        assert.equal(topDocument.listenerCount('submit'), 0, 'the forwarder is removed after the download');
    });

    test('a download of another table gets no filter', () => {
        const form = createDownloadForm(topDocument, 'pages');
        recordFilters.armDownloadForwarder(activeFilters());

        topDocument.dispatch('submit', { target: form });

        assert.deepEqual(form.appended, []);
    });

    test('another form in the backend is left alone', () => {
        createDownloadForm(topDocument, 'tt_content');
        const otherForm = { id: 'otherForm', tagName: 'FORM', appended: [], appendChild(node) { this.appended.push(node); } };
        recordFilters.armDownloadForwarder(activeFilters());

        topDocument.dispatch('submit', { target: otherForm });

        assert.deepEqual(otherForm.appended, []);
        assert.equal(topDocument.listenerCount('submit'), 1, 'the forwarder keeps waiting for the download form');
    });

    test('closing the dialog without downloading removes the forwarder', () => {
        createDownloadForm(topDocument, 'tt_content');
        recordFilters.armDownloadForwarder(activeFilters());

        topDocument.dispatch('typo3-modal-hidden', {});

        assert.equal(topDocument.listenerCount('submit'), 0);
    });
});
