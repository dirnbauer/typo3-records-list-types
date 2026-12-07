/** Demo only: stand-in for @typo3/backend/notification.js. Shows the message and remembers it. */
import { demo } from './demo-state.js';

function show(severity, title, message = '', duration = 5) {
    demo.record('notification', severity, { title, message });
    let container = document.getElementById('alert-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'alert-container';
        container.className = 'demo-alerts';
        container.setAttribute('role', 'alert');
        document.body.append(container);
    }
    const alert = document.createElement('div');
    alert.className = `demo-alert demo-alert--${severity}`;
    const heading = document.createElement('strong');
    heading.textContent = title;
    const text = document.createElement('p');
    text.textContent = message;
    alert.append(heading, text);
    container.append(alert);
    window.setTimeout(() => alert.remove(), Math.max(1, duration || 8) * 1000);
}

export default {
    notice: (title, message, duration) => show('notice', title, message, duration),
    info: (title, message, duration) => show('info', title, message, duration),
    success: (title, message, duration) => show('success', title, message, duration),
    warning: (title, message, duration) => show('warning', title, message, duration),
    error: (title, message, duration) => show('error', title, message, duration),
};
