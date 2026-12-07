/**
 * Demo only: the glue of the demo page. It runs before the canvas script.
 *
 * - puts the arrangement the stand-in "server" has stored into the page, the
 *   way the backend renders it into `data-canvas-config`;
 * - light / dark switch (the backend sets `data-color-scheme` on <html>);
 * - the list of requests at the bottom of the page.
 */
import { demo } from './stubs/demo-state.js';

const root = document.querySelector('[data-canvas]');
if (root) {
    const config = JSON.parse(root.dataset.canvasConfig);
    demo.fixturePositions = Array.isArray(config.positions) ? {} : config.positions;
    const stored = demo.stored();
    if (stored !== null) {
        config.positions = stored;
        config.hasSavedLayout = Object.keys(stored).length > 0;
        root.dataset.canvasConfig = JSON.stringify(config);
    }
}

const scheme = new URLSearchParams(window.location.search).get('scheme');
if (scheme === 'dark' || scheme === 'light') {
    document.documentElement.dataset.colorScheme = scheme;
}

document.addEventListener('click', (event) => {
    const control = event.target instanceof Element ? event.target.closest('[data-demo-action]') : null;
    if (!control) {
        return;
    }
    if (control.dataset.demoAction === 'scheme') {
        const dark = document.documentElement.dataset.colorScheme === 'dark'
            || (!document.documentElement.dataset.colorScheme && window.matchMedia('(prefers-color-scheme: dark)').matches);
        document.documentElement.dataset.colorScheme = dark ? 'light' : 'dark';
    }
    if (control.dataset.demoAction === 'fail-saves') {
        demo.failing = control.checked;
    }
});

document.addEventListener('canvas-demo:log', (event) => {
    const list = document.querySelector('[data-demo-log]');
    const count = document.querySelector('[data-demo-log-count]');
    if (!list || !count) {
        return;
    }
    const { type, target, detail } = event.detail;
    const item = document.createElement('li');
    const summary = detail?.positions ? `${Object.keys(detail.positions).length} positions` : JSON.stringify(detail ?? '');
    item.textContent = `${type} ${target} ${summary.length > 160 ? `${summary.slice(0, 160)}…` : summary}`;
    list.append(item);
    count.textContent = String(demo.log.length);
});
