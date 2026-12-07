/**
 * Demo only: what the stand-ins for the TYPO3 modules share.
 *
 * The "server" of the demo is this file: it remembers the saved arrangement
 * for the lifetime of the browser tab, so "arrange, reload, it is still
 * there" can be tried without a backend.
 */

const key = `canvasDemo.layout.${window.location.pathname}`;

export const demo = {
    /** Every request and every backend call the page made, for the list at the bottom and for tests. */
    log: [],
    /** While true, requests fail the way the server reports an error. */
    failing: false,
    /** Milliseconds the stand-in waits before it answers. */
    latency: 120,

    record(type, target, detail = null) {
        const entry = { type, target, detail, time: Math.round(performance.now()) };
        this.log.push(entry);
        document.dispatchEvent(new CustomEvent('canvas-demo:log', { detail: entry }));
        return entry;
    },

    /** The saved arrangement, or null while the page still shows the one of the fixture. */
    stored() {
        try {
            return JSON.parse(sessionStorage.getItem(key) ?? 'null');
        } catch {
            return null;
        }
    },

    store(positions) {
        sessionStorage.setItem(key, JSON.stringify(positions));
    },
};

window.canvasDemo = demo;
