/**
 * Demo only: stand-in for @typo3/core/ajax/ajax-request.js.
 *
 * Answers the endpoints the canvas and the record actions call, the way the
 * backend does: `{success: true}` for save and reset, a non-2xx answer with
 * `{success: false, message}` when the demo is told to fail.
 */
import { demo } from './demo-state.js';

class AjaxResponse {
    constructor(body, status = 200) {
        this.body = body;
        this.response = { status, ok: status < 300 };
    }

    async resolve() {
        return this.body;
    }
}

export default class AjaxRequest {
    constructor(url) {
        this.url = String(url);
    }

    addMiddleware() {
        return this;
    }

    async post(data) {
        const body = typeof data === 'string' ? JSON.parse(data) : data;
        const entry = demo.record('POST', this.url, body);
        await new Promise(resolve => window.setTimeout(resolve, demo.latency));
        entry.answered = Math.round(performance.now());
        if (demo.failing) {
            entry.failed = true;
            throw new AjaxResponse({ success: false, message: 'The stand-in for the server was told to fail.' }, 500);
        }
        if (this.url.endsWith('demo-api/save')) {
            // The server merges: submitted positions win over stored ones.
            demo.store({ ...(demo.stored() ?? demo.fixturePositions ?? {}), ...body.positions });
            return new AjaxResponse({ success: true });
        }
        if (this.url.endsWith('demo-api/reset')) {
            demo.store({});
            return new AjaxResponse({ success: true });
        }
        if (this.url.endsWith('demo-api/toggle-visibility')) {
            return new AjaxResponse({ hasErrors: false, messages: [] });
        }
        return new AjaxResponse({ success: true });
    }
}
