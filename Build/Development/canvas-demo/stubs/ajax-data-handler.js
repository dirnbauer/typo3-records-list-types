/** Demo only: stand-in for @typo3/backend/ajax-data-handler.js. */
import { demo } from './demo-state.js';

export default {
    async process(parameters) {
        demo.record('datahandler', 'process', parameters);
        return { hasErrors: false, messages: [] };
    },
};
