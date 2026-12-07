/**
 * Demo only: stand-in for @typo3/backend/context-menu-actions.js.
 * Delete asks like core does; the demo deletes nothing.
 */
import Modal from './modal.js';
import Notification from './notification.js';
import { demo } from './demo-state.js';

export default {
    deleteRecord(table, uid, options) {
        Modal.confirm(options.title, options.message, 1, [
            { text: options.buttonCloseText, name: 'cancel', active: true, trigger: (event, modal) => modal.hideModal() },
            {
                text: options.buttonOkText,
                name: 'delete',
                btnClass: 'btn-warning',
                trigger: (event, modal) => {
                    demo.record('delete', `${table}:${uid}`);
                    modal.hideModal();
                    Notification.info('Demo', `The backend would delete ${table}:${uid} and reload the module.`);
                },
            },
        ]);
    },
    copy(table, uid) {
        demo.record('copy', `${table}:${uid}`);
        Notification.info('Demo', `${table}:${uid} would be copied to the clipboard.`);
    },
    cut(table, uid) {
        demo.record('cut', `${table}:${uid}`);
        Notification.info('Demo', `${table}:${uid} would be cut to the clipboard.`);
    },
};
