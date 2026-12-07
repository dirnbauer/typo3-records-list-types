/**
 * Demo only: stand-ins for the two core elements on a card.
 *
 * Like core's PseudoButtonLitElement they make themselves a button with
 * `tabindex="0"` in the constructor. They are defined late on purpose: in the
 * backend the canvas script can run before these elements are upgraded, and
 * has to take the controls of unselected cards out of the tab order again
 * afterwards.
 */
import Notification from './notification.js';
import { demo } from './demo-state.js';

class PseudoButton extends HTMLElement {
    constructor() {
        super();
        this.role = 'button';
        this.tabIndex = 0;
        this.addEventListener('click', (event) => {
            event.preventDefault();
            this.activate();
        });
        this.addEventListener('keydown', (event) => {
            if (event.key === ' ') {
                event.preventDefault();
            }
            if (event.key === 'Enter') {
                event.preventDefault();
                this.activate();
            }
        });
        this.addEventListener('keyup', (event) => {
            if (event.key === ' ') {
                event.preventDefault();
                this.activate();
            }
        });
    }
}

class EditTrigger extends PseudoButton {
    activate() {
        const url = this.getAttribute('url');
        demo.record('edit', url);
        Notification.info('Demo', `The contextual editor would open ${url}`, 3);
    }
}

class LocalizationButton extends PseudoButton {
    activate() {
        const target = `${this.getAttribute('record-type')}:${this.getAttribute('record-uid')} -> language ${this.getAttribute('target-language')}`;
        demo.record('localize', target);
        Notification.info('Demo', `The localization wizard would open for ${target}`, 3);
    }
}

window.setTimeout(() => {
    customElements.define('typo3-backend-contextual-record-edit-trigger', EditTrigger);
    customElements.define('typo3-backend-localization-button', LocalizationButton);
}, 150);
