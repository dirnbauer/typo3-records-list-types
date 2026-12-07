/** Demo only: stand-in for @typo3/backend/viewport.js. */
import Notification from './notification.js';
import { demo } from './demo-state.js';

export default {
    ContentContainer: {
        setUrl(url) {
            demo.record('navigate', url);
            Notification.info('Demo', `The backend would open ${url}`);
        },
    },
};
