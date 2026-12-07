/**
 * Demo only: stand-in for @typo3/backend/modal.js.
 *
 * `confirm()` has the signature and the events the canvas uses: buttons with
 * a `trigger(event, modal)`, `hideModal()` and "typo3-modal-hidden".
 */
import { demo } from './demo-state.js';

function open(title, content, buttons) {
    const dialog = document.createElement('dialog');
    dialog.className = 'demo-modal';
    dialog.hideModal = () => dialog.close();
    const heading = document.createElement('h2');
    heading.textContent = title;
    const body = document.createElement('p');
    body.textContent = String(content);
    const footer = document.createElement('div');
    footer.className = 'demo-modal__buttons';
    for (const button of buttons) {
        const element = document.createElement('button');
        element.type = 'button';
        element.name = button.name ?? '';
        element.className = `btn ${button.btnClass ?? 'btn-default'}`;
        element.textContent = button.text;
        element.addEventListener('click', (event) => {
            if (button.trigger) {
                button.trigger(event, dialog);
            }
            element.dispatchEvent(new CustomEvent('button.clicked', { bubbles: true }));
        });
        footer.append(element);
        if (button.active) {
            element.autofocus = true;
        }
    }
    dialog.append(heading, body, footer);
    dialog.addEventListener('close', () => {
        dialog.dispatchEvent(new CustomEvent('typo3-modal-hidden'));
        dialog.remove();
    });
    document.body.append(dialog);
    dialog.showModal();
    demo.record('modal', title, { content: String(content) });
    return dialog;
}

export default {
    sizes: { full: 'full' },
    types: { iframe: 'iframe' },
    confirm(title, content, severity, buttons = []) {
        return open(title, content, buttons.length > 0 ? buttons : [
            { text: 'Cancel', name: 'cancel', active: true, trigger: (event, modal) => modal.hideModal() },
            { text: 'OK', name: 'ok', btnClass: 'btn-warning', trigger: (event, modal) => modal.hideModal() },
        ]);
    },
    advanced({ title = '', content = '' }) {
        return open(title, `The backend would open: ${content}`, [
            { text: 'Close', name: 'cancel', active: true, trigger: (event, modal) => modal.hideModal() },
        ]);
    },
};
