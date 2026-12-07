/** Demo only: stand-in for @typo3/backend/icons.js with the markup of the core icon API. */
const sprites = '../../../vendor/typo3/cms-core/Resources/Public/Icons/T3Icons/sprites/';

export default {
    async getIcon(identifier, size = 'small') {
        const category = identifier.split('-')[0];
        return `<span class="t3js-icon icon icon-size-${size} icon-state-default icon-${identifier}" data-identifier="${identifier}" aria-hidden="true">`
            + `<span class="icon-markup"><svg class="icon-color"><use xlink:href="${sprites}${category}.svg#${identifier}" /></svg></span></span>`;
    },
};
