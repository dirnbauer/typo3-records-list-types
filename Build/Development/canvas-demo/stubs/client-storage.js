/** Demo only: stand-in for @typo3/backend/storage/client.js (localStorage with the "t3-" prefix). */
const prefix = 't3-';

export default {
    get: key => localStorage.getItem(prefix + key),
    set: (key, value) => localStorage.setItem(prefix + key, value),
    unset: key => localStorage.removeItem(prefix + key),
    isset: key => localStorage.getItem(prefix + key) !== null,
};
