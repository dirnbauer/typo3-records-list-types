class RecordFilters {
    constructor() {
        this.cleanupDownloadForwarder = null;
    }

    init() {
        document.querySelectorAll('[data-recordlist-category-filter]').forEach((filter) => {
            this.initializeCategoryFilter(filter);
        });
        this.initializeDownloadForwarding();
    }

    initializeCategoryFilter(filter) {
        const toggle = filter.querySelector('[data-recordlist-category-filter-toggle]');
        const menu = filter.querySelector('[data-recordlist-category-filter-menu]');
        if (!(toggle instanceof HTMLButtonElement) || !(menu instanceof HTMLElement)) {
            return;
        }

        toggle.addEventListener('click', (event) => {
            event.preventDefault();
            this.toggleMenu(filter, toggle, menu);
        });

        filter.querySelectorAll('[data-recordlist-category-filter-input]').forEach((input) => {
            input.addEventListener('change', () => {
                const option = input.closest('[data-recordlist-category-filter-option]');
                if (option instanceof HTMLElement) {
                    this.updateSelectedLabel(filter, toggle, option);
                }
                this.closeMenu(toggle, menu);
            });
        });

        document.addEventListener('click', (event) => {
            if (event.target instanceof Node && !filter.contains(event.target)) {
                this.closeMenu(toggle, menu);
            }
        });

        filter.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                this.closeMenu(toggle, menu);
                toggle.focus();
            }
        });
    }

    toggleMenu(filter, toggle, menu) {
        document.querySelectorAll('[data-recordlist-category-filter]').forEach((otherFilter) => {
            if (otherFilter === filter) {
                return;
            }
            const otherToggle = otherFilter.querySelector('[data-recordlist-category-filter-toggle]');
            const otherMenu = otherFilter.querySelector('[data-recordlist-category-filter-menu]');
            if (otherToggle instanceof HTMLButtonElement && otherMenu instanceof HTMLElement) {
                this.closeMenu(otherToggle, otherMenu);
            }
        });

        if (menu.hidden) {
            menu.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            return;
        }

        this.closeMenu(toggle, menu);
    }

    closeMenu(toggle, menu) {
        menu.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
    }

    updateSelectedLabel(filter, toggle, option) {
        const selectedText = toggle.querySelector('[data-recordlist-category-filter-primary]');
        const selectedTranslations = toggle.querySelector('[data-recordlist-category-filter-translations]');
        const optionPrimary = option.querySelector('.recordlist-category-filter__primary');
        const optionTranslations = option.querySelector('.recordlist-category-filter__translations');

        if (selectedText instanceof HTMLElement && optionPrimary instanceof HTMLElement) {
            selectedText.textContent = optionPrimary.textContent;
        }
        if (optionTranslations instanceof HTMLElement) {
            if (selectedTranslations instanceof HTMLElement) {
                selectedTranslations.textContent = optionTranslations.textContent;
            } else {
                const translations = document.createElement('span');
                translations.className = 'recordlist-category-filter__translations';
                translations.setAttribute('data-recordlist-category-filter-translations', '');
                translations.textContent = optionTranslations.textContent;
                toggle.querySelector('.recordlist-category-filter__text')?.appendChild(translations);
            }
        } else if (selectedTranslations instanceof HTMLElement) {
            selectedTranslations.remove();
        }

        toggle.setAttribute('title', option.getAttribute('title') || toggle.textContent?.trim() || '');
    }

    initializeDownloadForwarding() {
        const activeFilterStates = this.readActiveFilterStates();
        if (activeFilterStates.size === 0) {
            return;
        }

        const handleActivation = (event) => {
            const target = event.target;
            if (!(target instanceof Element)) {
                return;
            }
            const button = target.closest('typo3-recordlist-record-download-button');
            if (!button) {
                return;
            }
            this.armDownloadForwarder(activeFilterStates);
        };

        document.addEventListener('click', handleActivation, true);
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                handleActivation(event);
            }
        }, true);
    }

    readActiveFilterStates() {
        const states = new Map();
        document.querySelectorAll('[data-recordlist-active-filters]').forEach((element) => {
            const raw = element.getAttribute('data-recordlist-active-filters');
            if (!raw) {
                return;
            }
            try {
                const parsed = JSON.parse(raw);
                if (parsed && typeof parsed.table === 'string' && parsed.table !== '' && parsed.values && typeof parsed.values === 'object') {
                    states.set(parsed.table, parsed.values);
                }
            } catch {
                // Ignore malformed state payloads.
            }
        });

        return states;
    }

    getModalDocument() {
        try {
            if (window.top && window.top.document) {
                return window.top.document;
            }
        } catch {
            // Fall back to the current document when window.top is inaccessible.
        }

        return document;
    }

    armDownloadForwarder(activeFilterStates) {
        if (typeof this.cleanupDownloadForwarder === 'function') {
            this.cleanupDownloadForwarder();
        }

        const modalDocument = this.getModalDocument();

        const cleanup = () => {
            modalDocument.removeEventListener('submit', onSubmit, true);
            modalDocument.removeEventListener('typo3-modal-hidden', onModalClosed, true);
            modalDocument.removeEventListener('hidden.bs.modal', onModalClosed, true);
            window.removeEventListener('pagehide', cleanup);
            if (this.cleanupDownloadForwarder === cleanup) {
                this.cleanupDownloadForwarder = null;
            }
        };

        const onModalClosed = () => {
            cleanup();
        };

        const onSubmit = (event) => {
            // Core's download form has a field named "id". A form exposes its
            // fields as properties, so form.id is that field and never the
            // id attribute: the form is looked up through the document instead.
            const form = modalDocument.getElementById('downloadSettingsForm');
            if (form === null || event.target !== form) {
                return;
            }

            const tableInput = modalDocument.querySelector('#downloadSettingsForm input[name="table"]');
            const tableName = tableInput ? String(tableInput.value || '') : '';
            const filterValues = activeFilterStates.get(tableName);
            if (filterValues) {
                this.appendFilterInputs(form, tableName, filterValues);
            }

            cleanup();
        };

        modalDocument.addEventListener('submit', onSubmit, true);
        modalDocument.addEventListener('typo3-modal-hidden', onModalClosed, true);
        modalDocument.addEventListener('hidden.bs.modal', onModalClosed, true);
        window.addEventListener('pagehide', cleanup, { once: true });
        this.cleanupDownloadForwarder = cleanup;
    }

    appendFilterInputs(form, tableName, filterValues) {
        form.querySelectorAll('input[data-recordlist-filter-input="1"]').forEach((node) => node.remove());

        const ownerDoc = form.ownerDocument || document;
        const appendHidden = (name, value) => {
            const input = ownerDoc.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = String(value);
            input.setAttribute('data-recordlist-filter-input', '1');
            form.appendChild(input);
        };

        Object.entries(filterValues).forEach(([filterId, value]) => {
            if (value !== null && typeof value === 'object' && !Array.isArray(value)) {
                if (typeof value.from === 'string' && value.from !== '') {
                    appendHidden(`recordFilters[${tableName}][${filterId}][from]`, value.from);
                }
                if (typeof value.to === 'string' && value.to !== '') {
                    appendHidden(`recordFilters[${tableName}][${filterId}][to]`, value.to);
                }
                return;
            }

            if (value !== null && value !== undefined && String(value) !== '') {
                appendHidden(`recordFilters[${tableName}][${filterId}]`, value);
            }
        });
    }
}

const recordFilters = new RecordFilters();
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => recordFilters.init());
} else {
    recordFilters.init();
}

export default recordFilters;
