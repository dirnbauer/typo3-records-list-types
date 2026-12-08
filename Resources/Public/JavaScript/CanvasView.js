import AjaxRequest from '@typo3/core/ajax/ajax-request.js';
import Notification from '@typo3/backend/notification.js';
import ClientStorage from '@typo3/backend/storage/client.js';
import {
    CARD_WIDTH,
    DETAIL_FULL,
    MAX_ZOOM,
    MIN_ZOOM,
    READABLE_ZOOM,
    ZONE_HEADER,
    ZONE_PADDING,
    bounds,
    centring,
    clampZoom,
    detailLevel,
    fitView,
    headerOverflow,
    layout,
    linkPath,
    placeCard,
    placeZone,
    snapUp,
    stepCard,
    stepZone,
    worldBox,
    zoneFrames,
    zoomAt,
} from '@webconsulting/records-list-types/canvas/layout.js';
import {
    RELATION_MODES,
    clampPoint,
    contentFingerprint,
    countStates,
    createFilter,
    cycle,
    fitsLayerBudget,
    indexLinks,
    isFilterActive,
    journalCommit,
    journalConfirm,
    journalReplay,
    journalSent,
    linksToDraw,
    matchesFilter,
    neighbours,
    normalizeText,
    nudge,
    parseJournal,
    parsePositions,
    parseSession,
    parseViewState,
    resolveRelationsMode,
    sameContent,
    savePayloads,
    serializeJournal,
    serializeSession,
    serializeViewState,
    stateAfterToggle,
    wheelZoomFactor,
} from '@webconsulting/records-list-types/canvas/state.js';

/**
 * Canvas view - ES module for TYPO3 v14
 *
 * The server renders a card grid per table (Templates/CanvasView.html). On
 * screens from 768 px this script turns it into the canvas: it measures the
 * cards once, lays them out with the layout model, and then only positions,
 * zooms, scrolls, draws relation lines and moves cards. Every record action
 * stays the server-rendered one and is handled by GridViewActions.js.
 *
 * - The surface is a native scroll container. Plain wheel, touch and keyboard
 *   scrolling are never intercepted; only Ctrl/Cmd+wheel zooms.
 * - The world is one element with one CSS transform. A sizer carries its
 *   scaled size, so the scrollbars are real.
 * - Geometry and state logic live in canvas/layout.js and canvas/state.js,
 *   which are pure and tested with `node --test`.
 */

/** Below this width the zones stay a card grid. */
const WIDE_SCREEN = '(min-width: 768px)';
/** Cards and zones can be moved from this zoom on. */
const ARRANGE_MIN_ZOOM = DETAIL_FULL;
/** From the top of a zone frame to its cards. */
const HEADER_BAND = ZONE_HEADER + ZONE_PADDING;
/** Where the header box starts below the top of its frame; with its height (60 px in the stylesheet) it ends 8 px above the cards. */
const HEADER_OFFSET = 4;
const ZOOM_STEP = 1.2;
/** A press becomes a drag after this many pixels (wider for fingers on touch screens). */
const DRAG_THRESHOLD = 4;
const TOUCH_DRAG_THRESHOLD = 8;
/** A zoom gesture is over when no step followed for this long. */
const SETTLE_DELAY = 160;
/** A move is saved this long after it was made, and at once when Arrange mode is left. */
const SAVE_DELAY = 400;
/** What a former document left unconfirmed is sent again this long after the canvas has loaded: a request of that document that is still on its way should arrive first. */
const REPLAY_DELAY = 1500;
/** A request that got no answer is looked at again after this time: was it cut off because the document goes away? */
const CUT_OFF_GRACE = 100;
/** After the browser has announced that the document may go away, a request without an answer counts as cut off for this long. */
const LEAVING_WINDOW = 5000;
const VIEW_ANIMATION = 220;
/** Dragging this close to an edge of the surface scrolls it. */
const EDGE_ZONE = 40;
/** The surface is never lower than this (the stylesheet says the same). */
const MIN_SURFACE_HEIGHT = 420;
const CONTROLS = 'a[href], button, input, select, textarea, label, summary, [role="button"], '
    + 'typo3-backend-contextual-record-edit-trigger, typo3-backend-localization-button';
/** What the browser focuses without a tabindex of its own. */
const NATIVE_TAB_STOPS = 'a[href], button, input, select, textarea, summary';
/** Core pseudo-buttons: custom elements that set their own tabindex when they are upgraded. */
const PSEUDO_BUTTONS = ['typo3-backend-contextual-record-edit-trigger', 'typo3-backend-localization-button'];
const TEXT_FIELDS = 'input, textarea, select, [contenteditable=""], [contenteditable="true"]';
/** The title of a card: core's trigger of the contextual editor. */
const TITLE_TRIGGER = '.canvasview-card__title typo3-backend-contextual-record-edit-trigger';

let instances = 0;

class CanvasView {
    /**
     * @param {HTMLElement} root The element with `data-canvas`.
     */
    constructor(root) {
        this.root = root;
        this.instance = ++instances;
        this.config = this.readConfig();
        this.el = {
            live: root.querySelector('[data-canvas-live]'),
            stage: root.querySelector('.canvasview-stage'),
            surface: root.querySelector('[data-canvas-surface]'),
            sizer: root.querySelector('[data-canvas-sizer]'),
            world: root.querySelector('[data-canvas-world]'),
            toolbar: root.querySelector('.canvasview-toolbar'),
            filterInput: root.querySelector('[data-canvas-filter-input]'),
            filterCount: root.querySelector('[data-canvas-filter-count]'),
            nextMatch: root.querySelector('[data-canvas-action="next-match"]'),
            stateSelect: root.querySelector('[data-canvas-state-select]'),
            relationsSelect: root.querySelector('select[name="canvasview-relations"]'),
            zoomLevel: root.querySelector('[data-canvas-zoom-level]'),
            arrange: root.querySelector('[data-canvas-action="arrange"]'),
            arrangeHint: root.querySelector('[data-canvas-arrange-hint]'),
            reset: root.querySelector('[data-canvas-action="reset"]'),
            context: root.querySelector('[data-canvas-context]'),
            selection: root.querySelector('[data-canvas-selection]'),
            selectionCard: root.querySelector('[data-canvas-selection-card]'),
            selectionTitle: root.querySelector('[data-canvas-selection-title]'),
            selectionBadges: root.querySelector('[data-canvas-selection-chips]'),
            selectionActions: root.querySelector('[data-canvas-selection-actions]'),
            move: root.querySelector('[data-canvas-action="move"]'),
            paper: null,
            links: null,
            linkLayer: null,
        };

        /** @type {{id: string, cards: object[]}[]} Zones in display order; also the input of the layout model. */
        this.zones = [];
        /** @type {Map<string, object>} */
        this.cards = new Map();
        /** Saved positions `{cardId: [x, y]}`: what the server has or is about to get. */
        this.saved = parsePositions(this.config.positions);
        /** Current position `{x, y}` of every card, in world pixels at 100 %. */
        this.positions = {};
        this.frames = {};
        this.world = { x: 0, y: 0, w: 0, h: 0 };
        this.pad = { x: 0, y: 0 };
        this.viewport = { width: 0, height: 0 };
        this.zoom = 1;

        this.interactive = false;
        this.selectedId = null;
        this.hoveredId = null;
        this.focusedId = null;
        /** The configured mode; `off` means the server sent no relations and the control is not offered. */
        this.relationsMode = resolveRelationsMode(this.config.relationsMode, null).mode;
        /** Whether the user picked the relations mode; only then it is remembered instead of the configured default. */
        this.relationsChosen = false;
        /** The choice found in storage: kept as it is while relations are switched off. */
        this.storedRelations = null;
        this.linkIndex = { links: [], byCard: new Map() };
        /** @type {Map<number, SVGPathElement>} The lines that are drawn, by link index. */
        this.linkPaths = new Map();
        this.filter = createFilter();
        this.filterStates = new Set();
        this.stateOptions = Array.from(this.el.stateSelect?.querySelectorAll('[data-canvas-state-option]') ?? []);
        this.matchIds = [];

        this.arranging = false;
        /** The user asked for Arrange mode while the canvas was zoomed out too far. */
        this.arrangeWanted = false;
        /** A press that may become a pan or a drag. */
        this.press = null;
        /** Active touch pointers on the surface, for two-finger pinch zoom. */
        this.touches = new Map();
        this.pinch = null;
        /** A card or zone picked up with its Move button. */
        this.move = null;
        this.suppressClick = false;

        /** Cards whose committed position (in `saved`) still has to reach the server. */
        this.unsaved = new Set();
        /** The committed positions the server has not confirmed yet; kept in session storage (see canvas/state.js). */
        this.journal = {};
        /** The document has gone (`pagehide`), or the browser announced that it may go (`beforeunload`, as a time). */
        this.left = false;
        this.leavingSince = -Infinity;
        this.saveTimer = 0;
        this.saveRequest = null;
        this.saveQueued = false;
        /** A reset is being confirmed or is on its way: nothing is moved and nothing is saved until it is decided. */
        this.resetting = false;
        this.hasSavedLayout = Boolean(this.config.hasSavedLayout) || Object.keys(this.saved).length > 0;

        this.zoomTarget = null;
        this.announcedZoom = 100;
        this.zoomFrame = 0;
        this.settleTimer = 0;
        this.animation = 0;
        this.persistTimer = 0;
        this.announceTimer = 0;
        this.linksFrame = 0;

        this.readModel();
        /** What the canvas holds, as a fingerprint: a stored view is restored only for the content it was stored for. */
        this.content = contentFingerprint(this.records().map(card => card.id));
        this.replayJournal();
        this.bind();

        this.wide = window.matchMedia(WIDE_SCREEN);
        this.wide.addEventListener('change', () => (this.wide.matches ? this.enhance() : this.suspend()));
        if (this.wide.matches) {
            this.enhance();
        }
    }

    /**
     * Resolve a backend label registered via addInlineLanguageLabelFile()
     * and substitute ICU-style {name} placeholders.
     * @param {string} key - Label key (e.g. "canvas.move.dropped")
     * @param {string} fallback - Fallback text when the label is unavailable
     * @param {Object<string, string|number>} [placeholders] - Values for {name} placeholders
     * @returns {string}
     */
    lang(key, fallback, placeholders = {}) {
        const registered = window.TYPO3?.lang?.[key];
        const label = typeof registered === 'string' && registered !== '' ? registered : fallback;
        return label.replace(/\{(\w+)\}/g, (match, name) => (
            Object.hasOwn(placeholders, name) ? String(placeholders[name]) : match
        ));
    }

    /**
     * Announce a message to screen readers via the live region.
     * @param {string} message
     */
    announce(message) {
        if (!this.el.live) {
            return;
        }
        this.el.live.textContent = '';
        window.clearTimeout(this.announceTimer);
        this.announceTimer = window.setTimeout(() => {
            this.el.live.textContent = message;
        }, 50);
    }

    // =========================================================================
    // Model
    // =========================================================================

    readConfig() {
        let config = {};
        try {
            config = JSON.parse(this.root.dataset.canvasConfig || '{}') ?? {};
        } catch (error) {
            console.error('[CanvasView] The canvas configuration is not valid JSON.', error);
        }
        return typeof config === 'object' && config !== null ? config : {};
    }

    /**
     * Zones and cards as the server rendered them. DOM order is list order.
     */
    readModel() {
        this.zones = Array.from(this.root.querySelectorAll('.canvasview-zone')).map((element) => {
            const zone = {
                id: element.dataset.zoneId,
                el: element,
                title: element.querySelector('.canvasview-zone__name')?.textContent.trim() ?? '',
                name: element.querySelector('.canvasview-zone__name'),
                header: element.querySelector('[data-canvas-zone-header]'),
                cardsEl: element.querySelector('.canvasview-zone__cards'),
                match: element.querySelector('[data-canvas-zone-match]'),
                summary: element.querySelector('[data-canvas-summary]'),
                moveButton: element.querySelector('[data-canvas-action="move-zone"]'),
                toggles: Array.from(this.root.querySelectorAll('[data-canvas-action="collapse"]'))
                    .filter(button => button.dataset.zone === element.dataset.zoneId),
                frame: null,
                collapsed: false,
                cards: [],
            };
            zone.cards = Array.from(zone.cardsEl?.querySelectorAll(':scope > .canvasview-card') ?? []).map((cardEl) => {
                const title = cardEl.dataset.recordTitle
                    || cardEl.querySelector('.canvasview-card__title')?.textContent.trim()
                    || this.lang('labels.no_title', 'No title');
                const card = {
                    id: cardEl.dataset.cardId,
                    table: cardEl.dataset.table || '',
                    el: cardEl,
                    zone,
                    h: 0,
                    floating: 'cardFloating' in cardEl.dataset,
                    state: cardEl.dataset.state || 'visible',
                    stateWhenShown: cardEl.dataset.stateWhenShown || 'visible',
                    workspace: Boolean(cardEl.dataset.workspace),
                    search: normalizeText(cardEl.dataset.search || title),
                    title,
                    actions: cardEl.querySelector('[data-canvas-actions]'),
                    actionsHome: cardEl.querySelector('[data-canvas-actions-home]'),
                    follow: cardEl.querySelector('[data-canvas-follow]'),
                    matches: true,
                };
                this.cards.set(card.id, card);
                return card;
            });
            return zone;
        });
        this.linkIndex = indexLinks(this.config.links, cardId => this.cards.has(cardId) && !this.cards.get(cardId).floating);
    }

    /** The record cards: everything but the "more" and "empty" placeholders. */
    records() {
        return Array.from(this.cards.values()).filter(card => !card.floating);
    }

    cardOf(element) {
        const cardEl = element instanceof Element ? element.closest('.canvasview-card') : null;
        return cardEl ? this.cards.get(cardEl.dataset.cardId) ?? null : null;
    }

    // =========================================================================
    // Card grid <-> canvas
    // =========================================================================

    /**
     * Turns the card grid into the canvas. Runs once per switch to a wide screen.
     */
    enhance() {
        if (this.interactive || this.zones.length === 0 || !this.el.surface || !this.el.sizer || !this.el.world) {
            return;
        }
        if (this.el.surface.clientWidth === 0) {
            // Not rendered yet (a hidden frame, for example): the resize observer comes back to it.
            return;
        }
        performance.mark('canvasview:enhance');
        const stored = parseViewState(this.readStorage(), { minZoom: MIN_ZOOM, maxZoom: MAX_ZOOM });
        this.storedRelations = stored.relations;
        const relations = resolveRelationsMode(this.config.relationsMode, stored.relations);
        this.relationsMode = relations.mode;
        this.relationsChosen = relations.chosen;

        this.measure();
        this.root.classList.add('canvasview--interactive');
        this.interactive = true;
        this.createLayers();
        this.adoptFilterEditor();
        // The toolbar first, in its final form: its height decides how much is left for the surface.
        if (this.el.relationsSelect) {
            this.el.relationsSelect.value = this.relationsMode;
        }
        this.root.querySelectorAll('input[name="canvasview-relations"]').forEach((input) => {
            input.checked = input.value === this.relationsMode;
        });
        this.updateStateCounts();
        this.applyFilter({ silent: true });
        this.updateArrangeControls();
        this.updateSurfaceHeight();
        this.measureViewport();
        this.positions = layout(this.zones, this.saved, { aspect: this.viewport.width / Math.max(1, this.viewport.height) }).positions;
        this.zones.forEach(zone => this.setCollapsed(zone, stored.collapsed.includes(zone.id), { silent: true }));
        this.applyGeometry();

        this.el.surface.tabIndex = 0;
        for (const card of this.cards.values()) {
            if (!card.floating) {
                card.el.tabIndex = 0;
                card.el.setAttribute('aria-describedby', 'canvasview-card-hint');
            }
            if (card.follow) {
                card.follow.setAttribute('role', 'button');
                card.follow.title = this.lang('canvas.card.relations.title', 'Show this card together with its related cards');
            }
        }
        this.syncTabStops();
        // The core pseudo-buttons set their own tabindex when they are upgraded: adjust it again afterwards.
        PSEUDO_BUTTONS.forEach(name => customElements.whenDefined(name).then(() => this.syncTabStops()));

        // The view of the last visit, exactly as it was left, as long as the canvas holds the cards it
        // was stored for (give or take a few). Other content under the same key (another page of the
        // table, a search, a filter) is fitted like a first visit: its zoom and place would mean nothing.
        if (stored.view && sameContent(stored.content, this.content)) {
            this.setView(stored.view.zoom, 0, 0);
            if (this.measureViewport()) {
                // A scrollbar appeared with the world: without this the view would drift by half its width on every visit.
                this.setView(stored.view.zoom, 0, 0);
            }
            this.centreOn(stored.view.x, stored.view.y);
        } else {
            this.fit({ minZoom: READABLE_ZOOM, animate: false });
        }
        this.settle({ silent: true });
        this.restoreSession();
        this.updateLinks();
        // For measuring: how long the step from card grid to canvas took.
        performance.measure('canvasview:interactive', 'canvasview:enhance');
    }

    /**
     * Back to the card grid (the window became narrower than 768 px).
     */
    suspend() {
        if (!this.interactive) {
            return;
        }
        this.endMove(false);
        this.cancelPress();
        this.deselect({ silent: true });
        this.setArranging(false, { silent: true });
        window.cancelAnimationFrame(this.animation);
        window.cancelAnimationFrame(this.zoomFrame);
        window.clearTimeout(this.settleTimer);
        this.settleTimer = 0;
        this.interactive = false;
        this.hoveredId = this.focusedId = null;

        this.root.classList.remove(
            'canvasview--interactive',
            'canvasview--filtering',
            'canvasview--zooming-layer',
            'canvasview--detail-full',
            'canvasview--detail-compact',
            'canvasview--detail-overview',
        );
        for (const zone of this.zones) {
            zone.collapsed = false;
            zone.el.classList.remove('canvasview-zone--collapsed');
            zone.cardsEl.hidden = false;
            zone.frame?.remove();
            zone.frame = null;
            zone.header.removeAttribute('style');
            delete zone.header.dataset.canvasHide;
            zone.toggles.forEach(button => button.setAttribute('aria-expanded', 'true'));
        }
        for (const card of this.cards.values()) {
            card.el.removeAttribute('style');
            card.el.removeAttribute('tabindex');
            card.el.removeAttribute('aria-describedby');
            card.el.classList.remove('canvasview-card--dimmed');
            if (card.follow) {
                card.follow.removeAttribute('role');
                card.follow.removeAttribute('title');
                card.follow.removeAttribute('tabindex');
            }
        }
        this.syncTabStops();
        this.updateContextRow();
        this.el.links?.remove();
        this.el.paper?.remove();
        this.el.links = this.el.linkLayer = this.el.paper = null;
        this.linkPaths.clear();
        this.el.surface.removeAttribute('tabindex');
        this.el.sizer.removeAttribute('style');
        this.el.world.removeAttribute('style');
        this.root.style.removeProperty('--canvasview-surface-height');
    }

    /**
     * Measures every card once, at 100 % and with every detail, and locks its
     * height. From here on a card's box never changes: not with the zoom, not
     * with a level of detail.
     */
    measure() {
        this.root.classList.add('canvasview--measuring');
        for (const card of this.cards.values()) {
            card.el.style.height = '';
        }
        for (const card of this.cards.values()) {
            // Up to the grid, so cards in a row end on the same line and a font that renders a pixel taller changes nothing.
            card.h = snapUp(Math.ceil(card.el.getBoundingClientRect().height - 0.01));
        }
        this.root.classList.remove('canvasview--measuring');
    }

    createLayers() {
        const svgNamespace = 'http://www.w3.org/2000/svg';
        const paper = document.createElement('div');
        paper.className = 'canvasview-paper';
        paper.setAttribute('aria-hidden', 'true');

        // Relation lines are decoration: every card lists its related records as text.
        const links = document.createElementNS(svgNamespace, 'svg');
        links.setAttribute('class', 'canvasview-links');
        links.setAttribute('aria-hidden', 'true');
        links.setAttribute('focusable', 'false');
        const marker = document.createElementNS(svgNamespace, 'marker');
        marker.id = `canvasview-link-end-${this.instance}`;
        marker.setAttribute('viewBox', '0 0 8 8');
        marker.setAttribute('markerWidth', '6');
        marker.setAttribute('markerHeight', '6');
        marker.setAttribute('refX', '7');
        marker.setAttribute('refY', '4');
        marker.setAttribute('orient', 'auto');
        const arrow = document.createElementNS(svgNamespace, 'path');
        arrow.setAttribute('class', 'canvasview-link-end');
        arrow.setAttribute('d', 'M 0 0.5 L 8 4 L 0 7.5 z');
        marker.append(arrow);
        const defs = document.createElementNS(svgNamespace, 'defs');
        defs.append(marker);
        const layer = document.createElementNS(svgNamespace, 'g');
        links.append(defs, layer);

        this.el.world.prepend(paper, links);
        this.el.paper = paper;
        this.el.links = links;
        this.el.linkLayer = layer;

        for (const zone of this.zones) {
            zone.frame = document.createElement('div');
            zone.frame.className = 'canvasview-zone__frame';
            zone.frame.setAttribute('aria-hidden', 'true');
            zone.el.prepend(zone.frame);
        }
    }

    /**
     * The controls inside a card (title, translation strip, relations chip) are
     * tab stops for the selected card only: a canvas with 200 cards has 200 tab
     * stops, not 1 500. In the card grid everything is a tab stop as usual.
     */
    syncTabStops(cards = this.cards.values()) {
        for (const card of cards) {
            // The links of the "more" and "empty" placeholders are always reachable.
            const reachable = !this.interactive || card.floating || card.id === this.selectedId;
            for (const control of card.el.querySelectorAll(`${NATIVE_TAB_STOPS}, [role="button"], ${PSEUDO_BUTTONS.join(', ')}`)) {
                if (control.closest('[data-canvas-actions-home]')) {
                    continue;
                }
                if (!reachable) {
                    control.tabIndex = -1;
                } else if (control.matches(NATIVE_TAB_STOPS)) {
                    control.removeAttribute('tabindex');
                } else {
                    control.tabIndex = 0;
                }
            }
        }
    }

    // =========================================================================
    // Geometry
    // =========================================================================

    /**
     * What the surface shows of the canvas, without its scrollbars. Where
     * scrollbars take space they come and go with the size of the world, so
     * this is measured again after the zoom changed.
     *
     * @returns {boolean} Whether the size changed.
     */
    measureViewport() {
        const width = this.el.surface.clientWidth;
        const height = this.el.surface.clientHeight;
        const changed = width !== this.viewport.width || height !== this.viewport.height;
        this.viewport = { width, height };
        return changed;
    }

    /**
     * The surface fills the height that is left in the view below it, so both
     * scrollbars are in sight. In the backend the view is the module frame,
     * whose document scrolls under the module header.
     *
     * When less than the minimum is left (page translations, a filter panel
     * or notices stand above the canvas), the surface is as high as the view
     * without the module header and the canvas toolbar instead: one scroll
     * then shows the toolbar and the whole surface together.
     */
    updateSurfaceHeight() {
        let scroller = this.root.parentElement;
        while (scroller && !/(auto|scroll)/.test(getComputedStyle(scroller).overflowY)) {
            scroller = scroller.parentElement;
        }
        if (scroller === document.body || scroller === document.documentElement) {
            scroller = null;
        }
        const surfaceTop = this.el.surface.getBoundingClientRect().top;
        const top = scroller
            ? surfaceTop - scroller.getBoundingClientRect().top + scroller.scrollTop
            : surfaceTop + window.scrollY;
        const view = scroller ? scroller.clientHeight : window.innerHeight;
        let height = view - top - 24;
        if (height < MIN_SURFACE_HEIGHT) {
            const heightOf = element => element.getBoundingClientRect().height;
            const header = scroller ? 0 : Array.from(document.querySelectorAll('.module-docheader')).reduce((sum, element) => sum + heightOf(element), 0);
            const toolbar = this.el.toolbar ? heightOf(this.el.toolbar) + 12 : 0;
            height = view - header - toolbar - 36;
        }
        this.root.style.setProperty('--canvasview-surface-height', `${Math.floor(height)}px`);
    }

    /** The frame of a zone as it is drawn: a collapsed zone is as high as its header band. */
    displayFrame(zone) {
        const frame = this.frames[zone.id];
        if (!frame) {
            return null;
        }
        return zone.collapsed ? { ...frame, h: HEADER_BAND } : frame;
    }

    boxOf(card) {
        const position = this.positions[card.id];
        return { x: position.x, y: position.y, w: CARD_WIDTH, h: card.h };
    }

    applyCard(card) {
        const position = this.positions[card.id];
        if (!position) {
            return;
        }
        card.el.style.left = `${position.x}px`;
        card.el.style.top = `${position.y}px`;
        card.el.style.height = `${card.h}px`;
    }

    applyZone(zone) {
        const frame = this.displayFrame(zone);
        if (!frame || !zone.frame) {
            return;
        }
        zone.frame.style.left = `${frame.x}px`;
        zone.frame.style.top = `${frame.y}px`;
        zone.frame.style.width = `${frame.w}px`;
        zone.frame.style.height = `${frame.h}px`;
        zone.header.style.left = `${frame.x}px`;
        zone.header.style.top = `${frame.y + HEADER_OFFSET}px`;
        zone.header.style.width = `${frame.w}px`;
    }

    /** Writes every position to the DOM and fits the world around the result. */
    applyGeometry() {
        this.frames = zoneFrames(this.zones, this.positions);
        for (const card of this.cards.values()) {
            this.applyCard(card);
        }
        this.zones.forEach(zone => this.applyZone(zone));
        this.reframe();
    }

    /** The world box around everything that is drawn. */
    contentWorld() {
        return worldBox(this.zones.map(zone => this.displayFrame(zone)).filter(Boolean));
    }

    /**
     * Fits the world to its content without moving anything on screen: the
     * scroll position takes up the change of the origin.
     */
    reframe() {
        const next = this.contentWorld();
        const pad = centring(next, this.zoom, this.viewport);
        const scrollLeft = this.el.surface.scrollLeft + (pad.x - this.pad.x) - (next.x - this.world.x) * this.zoom;
        const scrollTop = this.el.surface.scrollTop + (pad.y - this.pad.y) - (next.y - this.world.y) * this.zoom;
        this.world = next;
        this.setView(this.zoom, scrollLeft, scrollTop);
        this.fitHeaders();
    }

    /**
     * What the header of each zone has room for. The title comes first; the
     * collapse button, the count and the other buttons are shown as far as
     * they fit beside it, in that order. A header is as wide as its zone on
     * screen, so this depends on the zoom and is decided when the zoom comes
     * to rest or a zone changed its size. One pass reads, one writes.
     *
     * The Move button of Arrange mode is not among them: it is the only way to
     * move a zone without dragging, so it has its room before the title and
     * is never hidden. A title that is too long for the rest is cut.
     */
    fitHeaders() {
        if (!this.interactive) {
            return;
        }
        for (const zone of this.zones) {
            delete zone.header.dataset.canvasHide;
        }
        const scale = Math.min(1, this.zoom);
        const plans = this.zones.map((zone) => {
            const frame = this.frames[zone.id];
            if (!frame || !zone.name) {
                return null;
            }
            const widthOf = (selector) => {
                const element = zone.header.querySelector(selector);
                return element ? element.offsetWidth : 0;
            };
            // 0 outside Arrange mode: the button is hidden then.
            const move = widthOf('[data-canvas-action="move-zone"]');
            return {
                zone,
                width: (frame.w - ZONE_PADDING * 2) * scale,
                // The name with the icon and the gap before it.
                title: zone.name.scrollWidth + 24,
                // The Move button and the gap before the buttons.
                reserved: move > 0 ? move + 12 : 0,
                parts: [
                    ['toggle', widthOf('.canvasview-zone__toggle'), move > 0 ? 4 : 12],
                    ['count', widthOf('.canvasview-zone__count'), 12],
                    ['filter', widthOf('.canvasview-zone__filter') + widthOf('.canvasview-zone__filtered'), 4],
                    ['new', widthOf('.canvasview-zone__new > *'), 4],
                ],
            };
        });
        for (const plan of plans) {
            if (plan === null) {
                continue;
            }
            const hidden = headerOverflow(plan.width, plan.title, plan.parts, plan.reserved);
            if (hidden.length > 0) {
                plan.zone.header.dataset.canvasHide = hidden.join(' ');
            }
        }
    }

    /**
     * While something is dragged outward the world only grows to the right and
     * to the bottom. Its origin stays, so nothing jumps under the pointer;
     * `reframe()` normalises it when the drag ends.
     */
    growWorld() {
        const next = this.contentWorld();
        const right = Math.max(this.world.x + this.world.w, next.x + next.w);
        const bottom = Math.max(this.world.y + this.world.h, next.y + next.h);
        if (right === this.world.x + this.world.w && bottom === this.world.y + this.world.h) {
            return;
        }
        this.world = { x: this.world.x, y: this.world.y, w: right - this.world.x, h: bottom - this.world.y };
        this.setView(this.zoom, this.el.surface.scrollLeft, this.el.surface.scrollTop, { keepPad: true });
    }

    /**
     * The one place that writes the view: zoom as a transform of the world,
     * its scaled size on the sizer, and the scroll position.
     */
    setView(zoom, scrollLeft, scrollTop, { keepPad = false } = {}) {
        const { sizer, world, paper, surface } = this.el;
        this.zoom = zoom;
        if (!keepPad) {
            this.pad = centring(this.world, zoom, this.viewport);
        }
        const width = this.world.w * zoom + this.pad.x * 2;
        const height = this.world.h * zoom + this.pad.y * 2;
        sizer.style.width = `${width}px`;
        sizer.style.height = `${height}px`;
        world.style.transform = `translate(${this.pad.x}px, ${this.pad.y}px) scale(${zoom}) translate(${-this.world.x}px, ${-this.world.y}px)`;
        if (paper) {
            paper.style.left = `${this.world.x - this.pad.x / zoom}px`;
            paper.style.top = `${this.world.y - this.pad.y / zoom}px`;
            paper.style.width = `${Math.max(width, this.viewport.width) / zoom}px`;
            paper.style.height = `${Math.max(height, this.viewport.height) / zoom}px`;
        }
        // Zone headers keep their reading size below 100 %.
        const headerScale = String(Math.max(1, 1 / zoom));
        for (const zone of this.zones) {
            zone.header.style.setProperty('--canvasview-header-scale', headerScale);
        }
        surface.scrollLeft = scrollLeft;
        surface.scrollTop = scrollTop;
    }

    /** The world point under a point of the browser window. */
    toWorld(clientX, clientY) {
        const rect = this.el.surface.getBoundingClientRect();
        return {
            x: this.world.x + (clientX - rect.left - this.el.surface.clientLeft + this.el.surface.scrollLeft - this.pad.x) / this.zoom,
            y: this.world.y + (clientY - rect.top - this.el.surface.clientTop + this.el.surface.scrollTop - this.pad.y) / this.zoom,
        };
    }

    /** The world point in the middle of the surface. */
    centre() {
        return {
            x: this.world.x + (this.el.surface.scrollLeft + this.viewport.width / 2 - this.pad.x) / this.zoom,
            y: this.world.y + (this.el.surface.scrollTop + this.viewport.height / 2 - this.pad.y) / this.zoom,
        };
    }

    /** Scrolls so that a world point is in the middle of the surface. */
    centreOn(x, y) {
        this.el.surface.scrollLeft = (x - this.world.x) * this.zoom + this.pad.x - this.viewport.width / 2;
        this.el.surface.scrollTop = (y - this.world.y) * this.zoom + this.pad.y - this.viewport.height / 2;
    }

    // =========================================================================
    // Zoom
    // =========================================================================

    /**
     * Zooms towards a point of the surface. Steps of a gesture are collected
     * and applied once per animation frame.
     */
    zoomTo(zoom, point = null) {
        this.stopAnimation();
        this.zoomTarget = {
            zoom: clampZoom(zoom),
            point: point ?? { x: this.viewport.width / 2, y: this.viewport.height / 2 },
        };
        if (!this.zoomFrame) {
            this.zoomFrame = window.requestAnimationFrame(() => {
                this.zoomFrame = 0;
                const target = this.zoomTarget;
                this.zoomTarget = null;
                if (!this.interactive || target === null) {
                    return;
                }
                this.beginGesture();
                const next = zoomAt(
                    { zoom: this.zoom, scrollLeft: this.el.surface.scrollLeft, scrollTop: this.el.surface.scrollTop },
                    target.zoom,
                    target.point,
                    this.world,
                    this.viewport,
                );
                this.setView(next.zoom, next.scrollLeft, next.scrollTop);
                this.settleSoon();
            });
        }
    }

    zoomBy(factor, point = null) {
        this.zoomTo((this.zoomTarget?.zoom ?? this.zoom) * factor, point);
    }

    /**
     * During a gesture the world gets a compositor layer of its own, so a zoom
     * step is one transform. Only a small world: the layer is as large as the
     * scaled world in device pixels, and a large one costs more memory than
     * re-rastering costs time.
     */
    beginGesture() {
        if (this.settleTimer === 0 && fitsLayerBudget(this.world, Math.max(this.zoom, 1), window.devicePixelRatio)) {
            this.root.classList.add('canvasview--zooming-layer');
        }
    }

    settleSoon() {
        window.clearTimeout(this.settleTimer);
        this.settleTimer = window.setTimeout(() => this.settle(), SETTLE_DELAY);
    }

    /**
     * The zoom came to rest: the world is rastered again at its new size, and
     * everything that depends on the zoom in steps is updated once.
     */
    settle({ silent = false } = {}) {
        window.clearTimeout(this.settleTimer);
        this.settleTimer = 0;
        this.root.classList.remove('canvasview--zooming-layer');
        // One class per level of detail. Nothing here follows the zoom continuously: a custom
        // property on the root would be inherited by every card and restyle all of them.
        const level = detailLevel(this.zoom);
        for (const name of ['full', 'compact', 'overview']) {
            this.root.classList.toggle(`canvasview--detail-${name}`, name === level);
        }
        const percent = Math.round(this.zoom * 100);
        if (this.el.zoomLevel) {
            this.el.zoomLevel.textContent = this.lang('canvas.zoom.percent', '{percent}%', { percent });
        }
        this.updateArrangeControls();
        this.fitHeaders();
        if (!silent) {
            if (percent !== this.announcedZoom) {
                this.announce(this.lang('canvas.zoom.level', 'Zoom {percent}%', { percent }));
            }
            this.persistSoon();
        }
        this.announcedZoom = percent;
    }

    /** Zoom and scroll position that show the whole content, or a part of it. */
    fit({ minZoom = MIN_ZOOM, animate = true, box = null } = {}) {
        const content = box ?? bounds(this.zones.map(zone => this.displayFrame(zone)).filter(Boolean));
        if (content === null) {
            return;
        }
        const target = fitView(content, this.viewport, this.world, { minZoom, maxZoom: 1 });
        this.showView(target.zoom, content.x + content.w / 2, content.y + content.h / 2, target, animate);
    }

    /**
     * Goes to a zoom with a world point in the middle of the surface; `exact`
     * can give the scroll position instead (content that does not fit starts
     * at its top-left corner). Animated unless the user prefers reduced motion.
     */
    showView(zoom, x, y, exact = null, animate = true) {
        this.stopAnimation();
        const apply = (currentZoom, currentX, currentY, last) => {
            this.setView(currentZoom, 0, 0);
            if (last && this.measureViewport()) {
                this.setView(currentZoom, 0, 0);
            }
            if (last && exact) {
                this.el.surface.scrollLeft = exact.scrollLeft + this.pad.x;
                this.el.surface.scrollTop = exact.scrollTop + this.pad.y;
            } else {
                this.centreOn(currentX, currentY);
            }
        };
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (!animate || reduced) {
            apply(zoom, x, y, true);
            this.settle({ silent: !animate });
            return;
        }
        const from = { zoom: this.zoom, ...this.centre() };
        // With an exact scroll position the middle of the surface is not the middle of the content.
        let to = { x, y };
        if (exact) {
            const pad = centring(this.world, zoom, this.viewport);
            to = {
                x: this.world.x + (exact.scrollLeft + this.viewport.width / 2 - pad.x) / zoom,
                y: this.world.y + (exact.scrollTop + this.viewport.height / 2 - pad.y) / zoom,
            };
        }
        const start = performance.now();
        this.beginGesture();
        const step = (now) => {
            const progress = Math.min(1, (now - start) / VIEW_ANIMATION);
            const eased = 1 - (1 - progress) ** 3;
            const last = progress === 1;
            apply(
                from.zoom * (zoom / from.zoom) ** eased,
                from.x + (to.x - from.x) * eased,
                from.y + (to.y - from.y) * eased,
                last,
            );
            if (last) {
                this.animation = 0;
                this.settle();
                return;
            }
            this.animation = window.requestAnimationFrame(step);
        };
        this.animation = window.requestAnimationFrame(step);
    }

    stopAnimation() {
        if (this.animation) {
            window.cancelAnimationFrame(this.animation);
            this.animation = 0;
            this.settleSoon();
        }
    }

    /** Brings a card into view without changing the zoom. */
    showCard(card) {
        const box = this.boxOf(card);
        this.showView(this.zoom, box.x + box.w / 2, box.y + box.h / 2);
    }

    // =========================================================================
    // View state (zoom, scroll position, collapsed zones, relations mode)
    // =========================================================================

    storageKey() {
        return `recordsListTypes.canvas.${this.config.userId ?? 0}.${this.config.pageId ?? 0}.${this.config.scope ?? '*'}`;
    }

    readStorage() {
        try {
            return ClientStorage.get(this.storageKey());
        } catch {
            return null;
        }
    }

    sessionKey() {
        return `recordsListTypes.canvas.session.${this.config.userId ?? 0}.${this.config.pageId ?? 0}.${this.config.scope ?? '*'}`;
    }

    /**
     * When the module reloads itself (a record was saved in the editor,
     * copied, cut or deleted), the canvas comes back as it was left: the same
     * card selected and focused, Arrange mode still on. Zoom and scroll
     * position come from the view state. On any other visit nothing is
     * selected.
     */
    restoreSession() {
        let raw = null;
        let reloaded = false;
        try {
            raw = window.sessionStorage.getItem(this.sessionKey());
            window.sessionStorage.removeItem(this.sessionKey());
            reloaded = performance.getEntriesByType('navigation')[0]?.type === 'reload';
        } catch {
            // No session storage: the canvas simply starts without a selection.
        }
        const session = parseSession(raw);
        if (!reloaded) {
            return;
        }
        if (session.arranging && this.el.arrange) {
            this.setArranging(true, { silent: true });
        }
        const card = session.selected !== null ? this.cards.get(session.selected) : null;
        if (card && !card.floating) {
            this.select(card, { silent: true });
            card.el.focus({ preventScroll: true });
        }
    }

    rememberSession() {
        try {
            if (this.interactive && (this.selectedId !== null || this.arranging)) {
                window.sessionStorage.setItem(this.sessionKey(), serializeSession({ selected: this.selectedId, arranging: this.arranging }));
            } else {
                window.sessionStorage.removeItem(this.sessionKey());
            }
        } catch {
            // Storage is blocked: the selection is not remembered.
        }
    }

    persistSoon() {
        window.clearTimeout(this.persistTimer);
        this.persistTimer = window.setTimeout(() => this.persist(), 250);
    }

    persist() {
        window.clearTimeout(this.persistTimer);
        if (!this.interactive) {
            return;
        }
        try {
            ClientStorage.set(this.storageKey(), serializeViewState({
                view: { zoom: this.zoom, ...this.centre() },
                content: this.content,
                collapsed: this.zones.filter(zone => zone.collapsed).map(zone => zone.id),
                relations: this.relationsChosen ? this.relationsMode : this.storedRelations,
            }));
        } catch {
            // Storage is full or blocked: the view is simply not remembered.
        }
    }

    // =========================================================================
    // Events
    // =========================================================================

    bind() {
        const { surface } = this.el;
        // The click that ends a drag belongs to nothing: it is stopped before it reaches a card, a link or a record action.
        this.root.addEventListener('click', (event) => {
            if (this.suppressClick) {
                this.suppressClick = false;
                event.preventDefault();
                event.stopPropagation();
            }
        }, true);
        this.root.addEventListener('click', event => this.onClick(event));
        this.root.addEventListener('dblclick', event => this.onDoubleClick(event));
        // Listen on document as well as this.root: Safari/WebKit does not move focus
        // onto clicked <button> elements, so after clicking a toolbar button focus falls
        // to document.body and keydown would otherwise never reach this.root.
        document.addEventListener('keydown', event => this.onKeyDown(event));
        this.root.addEventListener('change', event => this.onChange(event));
        this.root.addEventListener('input', (event) => {
            if (event.target === this.el.filterInput) {
                this.applyFilter();
            }
        });
        this.root.addEventListener('focusin', event => this.onFocusChange(event));
        this.root.addEventListener('focusout', event => this.onFocusChange(event));
        // Fallback positioning for "more actions" popovers on engines without CSS Anchor Positioning.
        this.root.addEventListener('toggle', event => this.onPopoverToggle(event), true);
        // GridViewActions.js reports a hidden or shown record on its card.
        this.root.addEventListener('records-list-types:visibility-changed', event => this.onVisibilityChanged(event));

        if (!surface) {
            return;
        }
        // Not passive: Ctrl/Cmd+wheel, which is also what a trackpad pinch sends, must not zoom the page.
        surface.addEventListener('wheel', event => this.onWheel(event), { passive: false });
        // Safari macOS fires proprietary gesture events alongside Ctrl+wheel on trackpad pinch;
        // preventing them keeps Safari from zooming the outer backend viewport.
        const blockBrowserPinch = (event) => {
            if (this.interactive) {
                event.preventDefault();
            }
        };
        surface.addEventListener('gesturestart', blockBrowserPinch, { passive: false });
        surface.addEventListener('gesturechange', blockBrowserPinch, { passive: false });
        surface.addEventListener('touchmove', (event) => {
            if (this.interactive && event.touches.length >= 2) {
                event.preventDefault();
            }
        }, { passive: false });
        surface.addEventListener('pointerdown', event => this.onPointerDown(event));
        // While something is picked up, a press on the canvas or its zoom controls leaves the focus where the
        // move was started: the click places or zooms, and the arrow keys keep moving afterwards.
        this.el.stage?.addEventListener('mousedown', (event) => {
            if (this.interactive && this.move && !this.onScrollbar(event)) {
                event.preventDefault();
            }
        });
        surface.addEventListener('mousedown', (event) => {
            if (!this.interactive || this.move || this.onScrollbar(event)) {
                return;
            }
            if (event.button === 1) {
                // The middle button scrolls by hand; without this the browser starts its own autoscroll.
                event.preventDefault();
            } else if (event.button === 0 && this.isBackground(event.target)) {
                // Dragging the background scrolls; it does not select the text it passes.
                event.preventDefault();
            }
        });
        // In Arrange mode a press on a thumbnail or a link moves the card, it does not start a native drag.
        surface.addEventListener('dragstart', (event) => {
            if (this.interactive && this.arranging) {
                event.preventDefault();
            }
        });
        surface.addEventListener('pointerover', event => this.onHover(event));
        surface.addEventListener('pointerleave', () => this.setHovered(null));
        surface.addEventListener('scroll', () => this.interactive && this.persistSoon(), { passive: true });
        window.addEventListener('pointermove', event => this.onPointerMove(event));
        window.addEventListener('pointerup', event => this.onPointerUp(event));
        window.addEventListener('pointercancel', event => this.onPointerCancel(event));
        window.addEventListener('beforeunload', () => {
            this.leavingSince = performance.now();
        });
        window.addEventListener('pagehide', () => {
            this.left = true;
            this.persist();
            this.rememberSession();
            this.flushSave({ unloading: true });
        });
        // A document that is taken out of the back/forward cache never saw the answers to what it sent on its way in.
        window.addEventListener('pageshow', (event) => {
            this.left = false;
            this.leavingSince = -Infinity;
            if (event.persisted) {
                this.resendUnconfirmed(SAVE_DELAY);
            }
        });

        let resizeFrame = 0;
        const onResize = () => {
            if (resizeFrame) {
                return;
            }
            resizeFrame = window.requestAnimationFrame(() => {
                resizeFrame = 0;
                if (!this.interactive) {
                    if (this.wide.matches) {
                        this.enhance();
                    }
                    return;
                }
                this.updateContextRow();
                this.updateSurfaceHeight();
                this.measureViewport();
                this.setView(this.zoom, this.el.surface.scrollLeft, this.el.surface.scrollTop);
            });
        };
        window.addEventListener('resize', onResize);
        if (typeof ResizeObserver === 'function') {
            const observer = new ResizeObserver(onResize);
            observer.observe(surface);
            if (this.el.toolbar) {
                observer.observe(this.el.toolbar);
            }
        }
    }

    onWheel(event) {
        if (!this.interactive || !(event.ctrlKey || event.metaKey)) {
            return;
        }
        event.preventDefault();
        const rect = this.el.surface.getBoundingClientRect();
        this.zoomBy(wheelZoomFactor(event.deltaY, event.deltaMode), {
            x: event.clientX - rect.left - this.el.surface.clientLeft,
            y: event.clientY - rect.top - this.el.surface.clientTop,
        });
    }

    onClick(event) {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        const action = target.closest('[data-canvas-action]');
        if (action) {
            this.runAction(action);
            return;
        }
        const stateChip = target.closest('[data-canvas-state]');
        if (stateChip && this.interactive) {
            const state = stateChip.dataset.canvasState;
            if (this.filterStates.has(state)) {
                this.filterStates.delete(state);
            } else {
                this.filterStates.add(state);
            }
            this.applyFilter();
            return;
        }
        if (!this.interactive || !this.el.surface.contains(target)) {
            return;
        }
        // Something was picked up with its Move button: a click on the surface puts it there.
        if (this.move) {
            if (!target.closest('.canvasview-controls')) {
                event.preventDefault();
                this.placeMoveAt(this.toWorld(event.clientX, event.clientY));
            }
            return;
        }
        const card = this.cardOf(target);
        if (card && !card.floating) {
            if (target.closest('[data-canvas-follow]')) {
                this.follow(card);
            } else if (!target.closest(CONTROLS)) {
                this.select(card);
            } else if (target.closest(TITLE_TRIGGER)) {
                // The title opens the editor (core's trigger does that). The record that is edited is the
                // selected card from here on: it is the one to come back to when the editor closes.
                this.select(card, { silent: true });
            }
            return;
        }
        if (!card && !target.closest('.canvasview-zone__header-inner, .canvasview-controls')) {
            this.deselect();
        }
    }

    onDoubleClick(event) {
        const card = this.interactive ? this.cardOf(event.target) : null;
        if (card && !card.floating && !event.target.closest(CONTROLS)) {
            this.edit(card);
        }
    }

    onChange(event) {
        const input = event.target;
        if ((input instanceof HTMLSelectElement && input.name === 'canvasview-relations')
            || (input instanceof HTMLInputElement && input.name === 'canvasview-relations' && input.checked)) {
            this.relationsMode = RELATION_MODES.includes(input.value) ? input.value : 'selected';
            this.relationsChosen = true;
            this.storedRelations = this.relationsMode;
            this.applyDimming();
            this.updateLinks();
            this.persistSoon();
            return;
        }
        if (input instanceof HTMLSelectElement && input.matches('[data-canvas-state-select]') && this.interactive) {
            this.filterStates.clear();
            if (input.value !== '') {
                this.filterStates.add(input.value);
            }
            this.applyFilter();
        }
    }

    onFocusChange(event) {
        if (!this.interactive) {
            return;
        }
        const card = event.type === 'focusin' ? this.cardOf(event.target) : null;
        const focusedId = card && !card.floating ? card.id : null;
        if (focusedId !== this.focusedId) {
            this.focusedId = focusedId;
            this.updateLinksSoon();
        }
        // A browser leaves a card that is partly in view where it is. With the keyboard the focused
        // card is shown in full (not after a click: the card must not move under the pointer).
        if (card && event.target === card.el && this.positions[card.id] && card.el.matches(':focus-visible')) {
            this.reveal(this.boxOf(card));
        }
        // What was picked up is put down when the focus leaves the element the move was started on:
        // from there on the arrow keys, Enter and Escape belong to another control.
        if (event.type === 'focusout' && this.move && event.target === this.moveHolder()) {
            this.endMove(true);
        }
    }

    onHover(event) {
        if (event.pointerType !== 'mouse') {
            return;
        }
        const card = this.cardOf(event.target);
        this.setHovered(card && !card.floating ? card.id : null);
    }

    setHovered(cardId) {
        if (cardId !== this.hoveredId) {
            this.hoveredId = cardId;
            this.updateLinksSoon();
        }
    }

    onKeyDown(event) {
        if (!this.interactive || !this.root.isConnected || event.defaultPrevented || event.isComposing) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        const onCanvasOrBody = this.root.contains(target)
            || target === document.body
            || target === document.documentElement;
        if (!onCanvasOrBody) {
            return;
        }
        if ((target === document.body || target === document.documentElement)
            && document.querySelector('typo3-backend-modal[open], dialog[open], .modal.show')) {
            return;
        }
        if (this.move && target === this.moveHolder() && this.onMoveKey(event)) {
            return;
        }
        if (event.key === 'Escape') {
            // An open "more actions" menu closes itself first.
            if (this.hasOpenMenu()) {
                return;
            }
            if ((target === this.el.filterInput || target === this.el.stateSelect)
                && ((this.el.filterInput?.value ?? '') !== '' || this.filterStates.size > 0)) {
                event.preventDefault();
                this.clearFilter();
            } else if (this.selectedId !== null) {
                event.preventDefault();
                this.deselect({ focusCard: true });
            }
            return;
        }
        if (target === this.el.filterInput) {
            if (event.key === 'Enter') {
                event.preventDefault();
                this.jumpToMatch(event.shiftKey ? -1 : 1);
            }
            return;
        }
        // Keys on a card act only when the card itself has the focus, not a control inside it.
        const card = target.classList.contains('canvasview-card') ? this.cardOf(target) : null;
        if (card && !card.floating && !event.ctrlKey && !event.metaKey && !event.altKey) {
            if (event.key === 'Enter') {
                event.preventDefault();
                this.edit(card);
                return;
            }
            if (event.key === ' ') {
                event.preventDefault();
                this.select(card, { focusActions: true });
                return;
            }
        }
        if (target.matches('[data-canvas-follow][role="button"]') && (event.key === 'Enter' || event.key === ' ')) {
            event.preventDefault();
            const owner = this.cardOf(target);
            if (owner) {
                this.follow(owner);
            }
            return;
        }
        // Single keys. Browser shortcuts (with Ctrl, Cmd or Alt) and typing are left alone.
        if (event.ctrlKey || event.metaKey || event.altKey || target.closest(TEXT_FIELDS)) {
            return;
        }
        switch (event.key) {
            case '+':
            case '=':
                this.zoomBy(ZOOM_STEP);
                break;
            case '-':
            case '_':
                this.zoomBy(1 / ZOOM_STEP);
                break;
            case '0':
                this.zoomTo(1);
                break;
            case 'f':
            case 'F':
                this.fit();
                break;
            case '/':
                this.el.filterInput?.focus();
                break;
            default:
                return;
        }
        event.preventDefault();
    }

    hasOpenMenu() {
        try {
            return this.root.querySelector(':popover-open') !== null;
        } catch {
            return false;
        }
    }

    /**
     * Positions an opened `[popover]` action menu below its button on browsers
     * without CSS Anchor Positioning (`position-area`), where `inset: auto`
     * would otherwise place the popover at the viewport corner.
     */
    onPopoverToggle(event) {
        const menu = event.target;
        if (!(menu instanceof HTMLElement) || !menu.matches('.canvasview-actions .dropdown-menu[popover]')) {
            return;
        }
        const supportsAnchor = typeof window.CSS?.supports === 'function'
            && window.CSS.supports('position-area: block-end span-inline-end');
        if (supportsAnchor) {
            return;
        }
        if (event.newState !== 'open') {
            menu.style.removeProperty('position');
            menu.style.removeProperty('position-area');
            menu.style.removeProperty('inset');
            menu.style.removeProperty('left');
            menu.style.removeProperty('top');
            menu.style.removeProperty('right');
            menu.style.removeProperty('bottom');
            menu.style.removeProperty('margin');
            return;
        }
        const invoker = menu.id
            ? this.root.querySelector(`[popovertarget="${window.CSS.escape(menu.id)}"]`)
            : null;
        if (!(invoker instanceof Element)) {
            return;
        }
        menu.style.positionArea = 'none';
        menu.style.position = 'fixed';
        menu.style.right = 'auto';
        menu.style.bottom = 'auto';
        menu.style.margin = '0';
        const anchor = invoker.getBoundingClientRect();
        const menuRect = menu.getBoundingClientRect();
        const margin = 8;
        let top = anchor.bottom + 2;
        if (top + menuRect.height > window.innerHeight - margin && anchor.top - menuRect.height - 2 >= margin) {
            top = anchor.top - menuRect.height - 2;
        }
        let left = anchor.left;
        if (left + menuRect.width > window.innerWidth - margin) {
            left = Math.max(margin, anchor.right - menuRect.width);
        }
        menu.style.left = `${Math.round(Math.max(margin, left))}px`;
        menu.style.top = `${Math.round(Math.max(margin, top))}px`;
    }

    /**
     * @param {HTMLElement} control Element with `data-canvas-action`.
     */
    runAction(control) {
        if (!this.interactive) {
            return;
        }
        switch (control.dataset.canvasAction) {
            case 'zoom-in':
                this.zoomBy(ZOOM_STEP);
                break;
            case 'zoom-out':
                this.zoomBy(1 / ZOOM_STEP);
                break;
            case 'zoom-reset':
                this.zoomTo(1);
                break;
            case 'zoom-fit':
                this.fit();
                break;
            case 'next-match':
                this.jumpToMatch(1);
                break;
            case 'collapse': {
                const zone = this.zones.find(candidate => candidate.id === control.dataset.zone);
                if (zone) {
                    this.setCollapsed(zone, !zone.collapsed);
                }
                break;
            }
            case 'arrange':
                if (control.getAttribute('aria-disabled') === 'true') {
                    // Not available at this zoom: say why, where the hint is also shown.
                    this.arrangeWanted = true;
                    this.updateArrangeControls();
                    this.announce(this.lang('canvas.arrange.hint', 'Zoom to 75% or more to move cards and tables.'));
                } else {
                    this.setArranging(!this.arranging);
                }
                break;
            case 'reset':
                this.resetArrangement();
                break;
            case 'move':
                if (this.selectedId !== null) {
                    this.startMove({ card: this.cards.get(this.selectedId) });
                }
                break;
            case 'move-zone': {
                const zone = this.zones.find(candidate => candidate.el.contains(control));
                if (zone) {
                    this.startMove({ zone });
                }
                break;
            }
            case 'deselect':
                this.deselect({ focusCard: true });
                break;
            default:
                break;
        }
    }

    // =========================================================================
    // Scrolling by hand, and dragging in Arrange mode
    // =========================================================================

    /** A press on a scrollbar of the surface belongs to the browser. */
    onScrollbar(event) {
        const { surface } = this.el;
        const rect = surface.getBoundingClientRect();
        return event.clientX - rect.left - surface.clientLeft >= surface.clientWidth
            || event.clientY - rect.top - surface.clientTop >= surface.clientHeight;
    }

    /** The empty surface: not a card, not a zone header, not the zoom controls. */
    isBackground(target) {
        return target instanceof Element
            && this.el.surface.contains(target)
            && !target.closest('.canvasview-card, .canvasview-zone__header-inner, .canvasview-controls');
    }

    onPointerDown(event) {
        if (!this.interactive || this.onScrollbar(event)) {
            return;
        }
        if (event.pointerType === 'touch') {
            this.touches.set(event.pointerId, { x: event.clientX, y: event.clientY });
            if (this.touches.size === 2) {
                this.cancelPress();
                const points = Array.from(this.touches.values());
                this.pinch = {
                    distance: Math.hypot(points[1].x - points[0].x, points[1].y - points[0].y),
                };
                return;
            }
            if (this.touches.size > 2) {
                this.pinch = null;
                return;
            }
        }
        // A press whose end never arrived (the pointer was released outside the window) is over now.
        this.cancelPress();
        const target = event.target instanceof Element ? event.target : null;
        if (!target || target.closest('.canvasview-controls')) {
            return;
        }
        const press = {
            pointerId: event.pointerId,
            pointerType: event.pointerType,
            x: event.clientX,
            y: event.clientY,
            lastX: event.clientX,
            lastY: event.clientY,
            active: false,
            kind: null,
        };
        const card = this.cardOf(target);
        const header = target.closest('.canvasview-zone__header-inner');
        const canArrange = this.arranging && !this.resetting && this.zoom >= ARRANGE_MIN_ZOOM && this.move === null && event.button === 0;

        if (event.button === 1) {
            // The middle button scrolls from anywhere.
            press.kind = 'pan';
        } else if (event.button !== 0) {
            return;
        } else if (canArrange && card && !card.floating) {
            press.kind = 'card';
            press.card = card;
            press.origin = { ...this.positions[card.id] };
        } else if (canArrange && header && !target.closest('.canvasview-zone__actions')) {
            // The whole header is the handle, its title too; only its buttons are not.
            press.kind = 'zone';
            press.zone = this.zones.find(zone => zone.header.contains(header));
            press.base = { ...this.positions };
        } else if (this.isBackground(target) && event.pointerType === 'mouse') {
            // The background. Touch scrolls the surface natively.
            press.kind = 'pan';
            if (this.move === null) {
                this.el.surface.focus({ preventScroll: true });
            }
        } else {
            return;
        }
        press.scrollLeft = this.el.surface.scrollLeft;
        press.scrollTop = this.el.surface.scrollTop;
        this.press = press;
    }

    onPointerMove(event) {
        if (event.pointerType === 'touch' && this.touches.has(event.pointerId)) {
            this.touches.set(event.pointerId, { x: event.clientX, y: event.clientY });
            if (this.pinch && this.touches.size === 2) {
                const [first, second] = Array.from(this.touches.values());
                const distance = Math.hypot(second.x - first.x, second.y - first.y);
                if (this.pinch.distance > 0 && distance > 0) {
                    const rect = this.el.surface.getBoundingClientRect();
                    this.zoomBy(distance / this.pinch.distance, {
                        x: (first.x + second.x) / 2 - rect.left - this.el.surface.clientLeft,
                        y: (first.y + second.y) / 2 - rect.top - this.el.surface.clientTop,
                    });
                }
                this.pinch.distance = distance;
                return;
            }
        }
        const press = this.press;
        if (!press || event.pointerId !== press.pointerId) {
            return;
        }
        if (event.pointerType === 'mouse' && event.buttons === 0) {
            // The button is up although no "up" arrived.
            this.endPress(press.active && press.kind !== 'pan');
            return;
        }
        press.lastX = event.clientX;
        press.lastY = event.clientY;
        if (!press.active) {
            const threshold = press.pointerType === 'touch' ? TOUCH_DRAG_THRESHOLD : DRAG_THRESHOLD;
            if (Math.hypot(event.clientX - press.x, event.clientY - press.y) < threshold) {
                return;
            }
            this.activatePress(press);
        }
        if (press.kind === 'pan') {
            this.el.surface.scrollLeft = press.scrollLeft - (event.clientX - press.x);
            this.el.surface.scrollTop = press.scrollTop - (event.clientY - press.y);
        }
    }

    activatePress(press) {
        press.active = true;
        this.stopAnimation();
        try {
            this.el.surface.setPointerCapture(press.pointerId);
        } catch {
            // The pointer is gone already; the window listeners still end the press.
        }
        if (press.kind === 'pan') {
            this.root.classList.add('canvasview--panning');
            return;
        }
        this.root.classList.add('canvasview--dragging');
        press.card?.el.classList.add('canvasview-card--dragging');
        press.zone?.el.classList.add('canvasview-zone--dragging');
        press.startWorld = this.toWorld(press.x, press.y);
        const frame = () => {
            if (this.press !== press) {
                return;
            }
            this.dragStep(press);
            press.frame = window.requestAnimationFrame(frame);
        };
        press.frame = window.requestAnimationFrame(frame);
    }

    /**
     * One animation frame of a drag: scroll when the pointer is at an edge of
     * the surface, then put the card or zone where the pointer is, as far as
     * the layout model allows.
     */
    dragStep(press) {
        const rect = this.el.surface.getBoundingClientRect();
        const pull = (position, start, end) => {
            if (position < start + EDGE_ZONE) {
                return -Math.min(24, (start + EDGE_ZONE - position) * 0.4);
            }
            return position > end - EDGE_ZONE ? Math.min(24, (position - (end - EDGE_ZONE)) * 0.4) : 0;
        };
        const scrollX = pull(press.lastX, rect.left, rect.right);
        const scrollY = pull(press.lastY, rect.top, rect.bottom);
        if (scrollX !== 0 || scrollY !== 0) {
            this.el.surface.scrollLeft += scrollX;
            this.el.surface.scrollTop += scrollY;
        }
        const point = this.toWorld(press.lastX, press.lastY);
        const delta = { dx: point.x - press.startWorld.x, dy: point.y - press.startWorld.y };
        if (press.kind === 'card') {
            this.moveCard(press.card, { x: press.origin.x + delta.dx, y: press.origin.y + delta.dy });
        } else if (press.zone) {
            this.moveZone(press.zone, press.base, delta, { carried: true });
        }
        this.growWorld();
    }

    onPointerUp(event) {
        if (event.pointerType === 'touch') {
            this.touches.delete(event.pointerId);
            if (this.touches.size < 2) {
                this.pinch = null;
            }
        }
        const press = this.press;
        if (!press || event.pointerId !== press.pointerId) {
            return;
        }
        if (press.active && press.kind !== 'pan') {
            this.dragStep(press);
        }
        this.endPress(true);
    }

    onPointerCancel(event) {
        if (event?.pointerType === 'touch') {
            this.touches.delete(event.pointerId);
            if (this.touches.size < 2) {
                this.pinch = null;
            }
        }
        this.cancelPress();
    }

    /** A press that was interrupted (pointer cancelled, mode left): a drag goes back to where it started. */
    cancelPress() {
        this.endPress(false);
    }

    endPress(commit) {
        const press = this.press;
        if (!press) {
            return;
        }
        this.press = null;
        window.cancelAnimationFrame(press.frame ?? 0);
        this.root.classList.remove('canvasview--panning', 'canvasview--dragging');
        press.card?.el.classList.remove('canvasview-card--dragging');
        if (!press.active) {
            return;
        }
        try {
            this.el.surface.releasePointerCapture(press.pointerId);
        } catch {
            // Already released.
        }
        // The click that ends a drag is not a click on what lies under the pointer (see bind()).
        this.suppressClick = true;
        window.setTimeout(() => {
            this.suppressClick = false;
        }, 0);
        if (press.kind === 'card') {
            const position = this.positions[press.card.id];
            if (!commit) {
                this.positions[press.card.id] = press.origin;
                this.afterMove([press.card]);
            } else if (position.x !== press.origin.x || position.y !== press.origin.y) {
                this.commitArrangement();
            }
            this.reframe();
        } else if (press.kind === 'zone') {
            const first = press.zone.cards[0];
            const moved = this.positions[first.id].x !== press.base[first.id].x || this.positions[first.id].y !== press.base[first.id].y;
            if (!commit) {
                Object.assign(this.positions, this.pick(press.base, press.zone.cards));
            }
            this.settleZone(press.zone);
            if (commit && moved) {
                this.commitArrangement();
            }
            this.reframe();
        }
    }

    // =========================================================================
    // Selection
    // =========================================================================

    /**
     * Selects a card: it is highlighted, its relations are drawn, unrelated
     * cards are dimmed, and its own, server-rendered action element moves
     * into the selection bar of the toolbar.
     */
    select(card, { focusActions = false, silent = false } = {}) {
        if (card.floating) {
            return;
        }
        if (card.zone.collapsed) {
            this.setCollapsed(card.zone, false);
        }
        if (this.selectedId !== card.id) {
            this.deselect({ silent: true });
            this.selectedId = card.id;
            card.el.setAttribute('aria-current', 'true');
            if (card.actions) {
                this.el.selectionActions?.append(card.actions);
            }
            if (this.el.selectionTitle) {
                this.el.selectionTitle.textContent = card.title;
            }
            this.el.selectionActions?.setAttribute(
                'aria-label',
                this.lang('canvas.selection.actionsFor', 'Actions for {title}', { title: card.title }),
            );
            this.syncSelectionBadges(card);
            if (this.el.selectionCard) {
                this.el.selectionCard.hidden = false;
            }
            this.syncTabStops([card]);
            this.updateArrangeControls();
            this.applyDimming();
            this.updateLinks();
            if (!silent) {
                this.announce(this.lang('canvas.selection.selected', '{title} selected. Its actions are in the selection bar.', { title: card.title }));
            }
        }
        if (focusActions) {
            const first = this.el.selectionCard?.querySelector('button:not([hidden]), a[href], typo3-backend-contextual-record-edit-trigger');
            first?.focus();
        }
    }

    deselect({ focusCard = false, silent = false } = {}) {
        const card = this.selectedId !== null ? this.cards.get(this.selectedId) : null;
        if (!card) {
            return;
        }
        if (this.move?.card === card) {
            this.endMove(false);
        }
        if (focusCard || this.el.selectionCard?.contains(document.activeElement)) {
            // Before its actions leave the bar, so the focus is never lost to the document.
            card.el.focus();
        }
        this.selectedId = null;
        card.el.removeAttribute('aria-current');
        if (card.actions && card.actionsHome) {
            card.actionsHome.append(card.actions);
        }
        if (this.el.selectionCard) {
            this.el.selectionCard.hidden = true;
        }
        this.el.selectionBadges?.replaceChildren();
        this.syncTabStops([card]);
        this.updateArrangeControls();
        this.applyDimming();
        this.updateLinks();
        if (!silent) {
            this.announce(this.lang('canvas.selection.cleared', 'Selection cleared'));
        }
    }

    /** The state of the selected card in the selection bar: a copy of the badges on the card. */
    syncSelectionBadges(card) {
        const badges = Array.from(card.el.querySelectorAll('[data-canvas-badges] > *')).map(badge => badge.cloneNode(true));
        this.el.selectionBadges?.replaceChildren(...badges);
    }

    /**
     * Opens the record in the contextual editor, like a click on its title,
     * and selects its card: after saving, the module reloads and comes back
     * with the selected card (see `restoreSession()`).
     */
    edit(card) {
        const trigger = card.el.querySelector(TITLE_TRIGGER);
        if (!trigger) {
            return;
        }
        this.select(card, { silent: true });
        trigger.click();
    }

    /** Selects a card and fits the view to it and the cards it is related to. */
    follow(card) {
        this.select(card);
        const related = Array.from(neighbours(this.linkIndex, card.id))
            .map(cardId => this.cards.get(cardId))
            .filter(other => other && !other.zone.collapsed);
        const box = bounds([card, ...related].map(each => this.boxOf(each)));
        this.fit({ box: { x: box.x - 48, y: box.y - 48, w: box.w + 96, h: box.h + 96 } });
    }

    /**
     * A card steps back when it does not match the quick filter or, without a
     * filter, when it is not related to the selected card. The second only
     * while relations are shown and the selected card has any: selecting a
     * card to hide or edit it must not fade the whole canvas for nothing.
     */
    applyDimming() {
        const filtering = isFilterActive(this.filter);
        let related = null;
        if (!filtering && this.selectedId !== null && this.relationsMode !== 'off') {
            const found = neighbours(this.linkIndex, this.selectedId);
            related = found.size > 0 ? found : null;
        }
        for (const card of this.cards.values()) {
            let dimmed = false;
            if (!card.floating) {
                if (filtering) {
                    dimmed = !card.matches;
                } else if (related) {
                    dimmed = card.id !== this.selectedId && !related.has(card.id);
                }
            }
            card.el.classList.toggle('canvasview-card--dimmed', dimmed);
        }
    }

    // =========================================================================
    // Record state (a record was hidden or shown through its action)
    // =========================================================================

    onVisibilityChanged(event) {
        const card = this.cardOf(event.target);
        if (!card || card.floating) {
            return;
        }
        const previous = card.state;
        const wasWorkspace = card.workspace;
        card.state = stateAfterToggle(Boolean(event.detail?.hidden), card.stateWhenShown);
        card.el.dataset.state = card.state;
        card.el.classList.toggle('canvasview-card--hidden', card.state === 'hidden');

        const holder = card.el.querySelector('[data-canvas-badges]');
        let badge = holder?.querySelector('[data-canvas-state-badge]') ?? null;
        if (card.state === 'visible') {
            badge?.remove();
        } else if (holder) {
            if (!badge) {
                badge = document.createElement('span');
                badge.dataset.canvasStateBadge = '';
                holder.prepend(badge);
            }
            badge.className = `canvasview-badge canvasview-badge--${card.state}`;
            badge.textContent = this.stateLabel(card.state);
        }

        const becomesWorkspace = !wasWorkspace
            && Boolean(this.config.inWorkspace)
            && Array.isArray(this.config.versionedTables)
            && this.config.versionedTables.includes(card.table);
        if (becomesWorkspace) {
            card.workspace = true;
            card.el.dataset.workspace = 'changed';
            if (holder && !holder.querySelector('.canvasview-badge--workspace')) {
                const wsBadge = document.createElement('span');
                const wsLabel = this.lang('workspace.state.changed', 'Changed');
                const wsPrefix = this.lang('workspace.state.title', 'Workspace state');
                wsBadge.className = 'canvasview-badge canvasview-badge--workspace';
                wsBadge.title = `${wsPrefix}: ${wsLabel}`;
                wsBadge.textContent = wsLabel;
                const stateBadge = holder.querySelector('[data-canvas-state-badge]');
                if (stateBadge) {
                    stateBadge.after(wsBadge);
                } else {
                    holder.prepend(wsBadge);
                }
            }
        }
        if (card.id === this.selectedId) {
            this.syncSelectionBadges(card);
        }

        // The summary of the table: one record leaves a state, one joins another
        // (and in a workspace, a newly versioned record joins the workspace count).
        if (card.zone.summary && (previous !== card.state || becomesWorkspace)) {
            let any = false;
            for (const item of card.zone.summary.querySelectorAll('[data-canvas-summary-state]')) {
                const counter = item.querySelector('[data-canvas-summary-count]');
                let count = Number.parseInt(counter?.textContent ?? '0', 10) || 0;
                const summaryState = item.dataset.canvasSummaryState;
                if (previous !== card.state) {
                    if (summaryState === previous) {
                        count = Math.max(0, count - 1);
                    } else if (summaryState === card.state) {
                        count += 1;
                    }
                }
                if (becomesWorkspace && summaryState === 'workspace') {
                    count += 1;
                }
                if (counter) {
                    counter.textContent = String(count);
                }
                item.hidden = count === 0;
                any = any || count > 0;
            }
            card.zone.summary.hidden = !any;
        }
        if (this.interactive) {
            this.updateStateCounts();
            this.applyFilter({ silent: true });
        }
    }

    stateLabel(state) {
        switch (state) {
            case 'hidden':
                return this.lang('state.hidden', 'Hidden');
            case 'scheduled':
                return this.lang('canvas.state.scheduled', 'Scheduled');
            case 'expired':
                return this.lang('canvas.state.expired', 'Expired');
            default:
                return '';
        }
    }

    // =========================================================================
    // Quick filter
    // =========================================================================

    /**
     * The number of loaded cards per state option/chip; states without cards are
     * removed from `<select>` (Safari/WebKit ignores `hidden` on `<option>`).
     */
    updateStateCounts() {
        const counts = countStates(this.records());
        if (this.el.stateSelect) {
            const selectedValue = this.el.stateSelect.value;
            const visibleOptions = [];
            for (const option of this.stateOptions) {
                const state = option.dataset.canvasStateOption;
                const count = counts[state] ?? 0;
                const base = option.dataset.label || option.textContent.trim();
                option.dataset.label = base;
                option.textContent = count > 0 ? `${base} (${count})` : base;
                const hide = count === 0 && !this.filterStates.has(state);
                option.hidden = hide;
                option.disabled = hide;
                if (!hide) {
                    visibleOptions.push(option);
                }
            }
            const allOption = this.el.stateSelect.querySelector('option[value=""]');
            this.el.stateSelect.replaceChildren(...(allOption ? [allOption] : []), ...visibleOptions);
            this.el.stateSelect.value = visibleOptions.some(option => option.value === selectedValue) ? selectedValue : '';
        }
        for (const chip of this.root.querySelectorAll('[data-canvas-state]')) {
            const state = chip.dataset.canvasState;
            const count = counts[state] ?? 0;
            const counter = chip.querySelector('[data-canvas-state-count]');
            if (counter) {
                counter.textContent = String(count);
            }
            chip.hidden = count === 0 && !this.filterStates.has(state);
        }
    }

    /**
     * Dims every card that does not contain the text or is not in one of the
     * selected states. Nothing is removed and nothing moves.
     */
    applyFilter({ silent = false } = {}) {
        this.filter = createFilter(this.el.filterInput?.value ?? '', this.filterStates);
        const active = isFilterActive(this.filter);
        this.root.classList.toggle('canvasview--filtering', active);
        if (this.el.stateSelect) {
            const activeState = this.filterStates.size === 1 ? Array.from(this.filterStates)[0] : '';
            if (this.el.stateSelect.value !== activeState) {
                this.el.stateSelect.value = activeState;
            }
        }
        for (const chip of this.root.querySelectorAll('[data-canvas-state]')) {
            chip.setAttribute('aria-pressed', String(this.filterStates.has(chip.dataset.canvasState)));
        }

        this.matchIds = [];
        let total = 0;
        for (const zone of this.zones) {
            const records = zone.cards.filter(card => !card.floating);
            let matches = 0;
            for (const card of records) {
                card.matches = !active || matchesFilter(card, this.filter);
                if (card.matches) {
                    matches++;
                    this.matchIds.push(card.id);
                }
            }
            total += records.length;
            if (zone.match) {
                zone.match.hidden = !active;
                zone.match.textContent = active
                    ? this.lang('canvas.filter.match', '{matches} of {total} match', { matches, total: records.length })
                    : '';
            }
        }
        const summary = this.lang('canvas.filter.match', '{matches} of {total} match', { matches: this.matchIds.length, total });
        // Match count lives inside the field; the jump button appears only while filtering with matches.
        if (this.el.filterCount) {
            this.el.filterCount.textContent = active ? summary : '';
        }
        if (this.el.nextMatch) {
            const canJump = active && this.matchIds.length > 0;
            this.el.nextMatch.disabled = !canJump;
            this.el.nextMatch.hidden = !canJump;
        }
        this.applyDimming();
        if (active && !silent) {
            window.clearTimeout(this.announceTimer);
            this.announceTimer = window.setTimeout(() => this.announce(summary), 600);
        }
    }

    clearFilter() {
        if (this.el.filterInput) {
            this.el.filterInput.value = '';
        }
        if (this.el.stateSelect) {
            this.el.stateSelect.value = '';
        }
        this.filterStates.clear();
        this.updateStateCounts();
        this.applyFilter({ silent: true });
    }

    /** Selects the next (or previous) matching card and scrolls it into view. */
    jumpToMatch(step) {
        if (!isFilterActive(this.filter) || this.matchIds.length === 0) {
            return;
        }
        const cardId = cycle(this.matchIds, this.selectedId, step);
        const card = this.cards.get(cardId);
        this.select(card, { silent: true });
        this.showCard(card);
        this.announce(this.lang('canvas.filter.current', '{title}, match {position} of {total}', {
            title: card.title,
            position: this.matchIds.indexOf(cardId) + 1,
            total: this.matchIds.length,
        }));
    }

    // =========================================================================
    // Zones
    // =========================================================================

    /** Collapses a zone to its header, or shows its cards again. Nothing else moves. */
    setCollapsed(zone, collapsed, { silent = false } = {}) {
        if (zone.collapsed === collapsed && !silent) {
            return;
        }
        if (collapsed && this.selectedId !== null && this.cards.get(this.selectedId)?.zone === zone) {
            this.deselect({ silent: true });
        }
        zone.collapsed = collapsed;
        zone.el.classList.toggle('canvasview-zone--collapsed', collapsed);
        zone.cardsEl.hidden = collapsed;
        zone.toggles.forEach(button => button.setAttribute('aria-expanded', String(!collapsed)));
        if (silent) {
            return;
        }
        this.applyZone(zone);
        this.reframe();
        this.updateLinks();
        this.persistSoon();
    }

    // =========================================================================
    // Relations
    // =========================================================================

    updateLinksSoon() {
        if (!this.linksFrame) {
            this.linksFrame = window.requestAnimationFrame(() => {
                this.linksFrame = 0;
                this.updateLinks();
            });
        }
    }

    /**
     * Draws the lines of the current mode. A line that is already there is
     * kept as it is; `redrawLinks()` renews the ones whose card moved.
     */
    updateLinks() {
        if (!this.interactive || !this.el.linkLayer) {
            return;
        }
        const active = [this.selectedId, this.hoveredId, this.focusedId].filter(cardId => cardId !== null);
        const wanted = linksToDraw(
            this.linkIndex,
            this.relationsMode,
            active,
            cardId => !this.cards.get(cardId).zone.collapsed,
        );
        this.el.links.classList.toggle('canvasview-links--all', this.relationsMode === 'all');
        const keep = new Set(wanted.map(link => link.index));
        for (const [index, path] of this.linkPaths) {
            if (!keep.has(index)) {
                path.remove();
                this.linkPaths.delete(index);
            }
        }
        for (const { index, active: isActive } of wanted) {
            let path = this.linkPaths.get(index);
            if (!path) {
                path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
                path.setAttribute('marker-end', `url(#canvasview-link-end-${this.instance})`);
                path.setAttribute('d', this.linkShape(index));
                this.linkPaths.set(index, path);
            }
            path.setAttribute('class', isActive ? 'canvasview-link canvasview-link--active' : 'canvasview-link');
            if (isActive || !path.isConnected) {
                // Lines of the active cards lie on top.
                this.el.linkLayer.append(path);
            }
        }
    }

    linkShape(index) {
        const link = this.linkIndex.links[index];
        return linkPath(this.boxOf(this.cards.get(link.from)), this.boxOf(this.cards.get(link.to))).d;
    }

    /** Renews the drawn lines of the cards that moved. */
    redrawLinks(cards) {
        const seen = new Set();
        for (const card of cards) {
            for (const index of this.linkIndex.byCard.get(card.id) ?? []) {
                const path = this.linkPaths.get(index);
                if (path && !seen.has(index)) {
                    seen.add(index);
                    path.setAttribute('d', this.linkShape(index));
                }
            }
        }
    }

    // =========================================================================
    // Arrange mode
    // =========================================================================

    setArranging(arranging, { silent = false } = {}) {
        if (this.arranging === arranging) {
            return;
        }
        if (!arranging) {
            this.endMove(true);
            if (this.press && this.press.kind !== 'pan') {
                this.cancelPress();
            }
        }
        this.arranging = arranging;
        this.root.classList.toggle('canvasview--arranging', arranging);
        this.updateArrangeControls();
        this.fitHeaders();
        if (!arranging) {
            // Leaving the mode saves at once instead of waiting for the timer.
            this.flushSave();
        }
        if (!silent) {
            this.announce(arranging
                ? this.lang('canvas.arrange.on', 'Arrange mode on. Drag cards and tables, or select one and use Move.')
                : this.lang('canvas.arrange.off', 'Arrange mode off'));
        }
    }

    /**
     * Arranging needs 75 % zoom or more. Below that the mode stays on but is
     * paused: nothing can be picked up until the user zooms in again.
     */
    updateArrangeControls() {
        const tooSmall = this.zoom < ARRANGE_MIN_ZOOM;
        if (!tooSmall) {
            this.arrangeWanted = false;
        }
        const paused = this.arranging && tooSmall;
        const usable = this.arranging && !tooSmall && !this.resetting;
        this.root.classList.toggle('canvasview--arrange-paused', this.arranging && !usable);
        if (paused) {
            this.endMove(true);
        }
        if (this.el.arrange) {
            this.el.arrange.setAttribute('aria-pressed', String(this.arranging));
            if (tooSmall) {
                this.el.arrange.setAttribute('aria-describedby', 'canvasview-arrange-hint');
            } else {
                this.el.arrange.removeAttribute('aria-describedby');
            }
            if (!this.arranging && tooSmall) {
                this.el.arrange.setAttribute('aria-disabled', 'true');
                this.el.arrange.title = this.lang('canvas.arrange.hint', 'Zoom to 75% or more to move cards and tables.');
            } else {
                this.el.arrange.removeAttribute('aria-disabled');
                this.el.arrange.removeAttribute('title');
            }
        }
        // While paused, or asked for in vain, the hint is shown where the selection bar would be.
        const hinting = (paused || this.arrangeWanted) && this.selectedId === null;
        if (this.el.arrangeHint) {
            this.el.arrangeHint.hidden = !hinting;
        }
        if (this.el.reset) {
            this.el.reset.hidden = !this.arranging || !this.hasSavedLayout;
            this.el.reset.disabled = this.resetting;
        }
        if (this.el.move) {
            this.el.move.hidden = !usable || this.selectedId === null;
        }
        for (const zone of this.zones) {
            if (zone.moveButton) {
                zone.moveButton.hidden = !usable;
            }
        }
        this.updateContextRow();
    }

    /**
     * The selection bar (and the hint of Arrange mode) lies over the end of
     * the row with the table chips and the pagination. Whatever it would
     * cover steps aside while it is shown; what has room beside it stays.
     */
    updateContextRow() {
        const { context, selection } = this.el;
        if (!context || !selection || !context.contains(selection)) {
            return;
        }
        const items = Array.from(context.querySelectorAll('[data-canvas-context-item], .recordlist-pagination, recordlist-filter-editor'));
        for (const item of items) {
            item.style.visibility = '';
        }
        const bar = Array.from(selection.children).find(child => !child.hidden);
        if (!this.interactive || !bar) {
            return;
        }
        const box = bar.getBoundingClientRect();
        const covered = items.filter((item) => {
            const rect = item.getBoundingClientRect();
            return rect.width > 0 && rect.right > box.left - 12 && rect.left < box.right && rect.bottom > box.top && rect.top < box.bottom;
        });
        for (const item of covered) {
            item.style.visibility = 'hidden';
        }
    }

    /**
     * EXT:recordlist_filter renders its filter editor (a button that opens
     * its sheet) above the view. In the single-table canvas it joins the row
     * of the pagination, so there is one toolbar instead of a stray button
     * above it. Without the canvas script it stays where its extension put it.
     *
     * The editor is found by its table, not by its place: the search box, a
     * notice or the content of another extension can sit between it and the
     * view. The compact editors above the view of all tables are not meant.
     */
    adoptFilterEditor() {
        if (!this.el.context || !this.config.isSingleTable) {
            return;
        }
        const container = this.root.closest('.module-body') ?? document.body;
        const editor = Array.from(container.querySelectorAll('recordlist-filter-editor')).find(element => (
            !element.hasAttribute('compact')
            && element.getAttribute('table') === this.config.scope
            && !this.root.contains(element)
        ));
        if (editor) {
            this.el.context.prepend(editor);
        }
    }

    /**
     * Puts a card where the user wants it, as far as the rules allow: it keeps
     * its distance to other cards and its zone keeps clear of the others.
     * @returns {boolean} Whether the card moved.
     */
    moveCard(card, wanted) {
        const spot = placeCard(card.id, wanted, this.zones, this.positions);
        const current = this.positions[card.id];
        if (spot === null || (spot.x === current.x && spot.y === current.y)) {
            return false;
        }
        this.positions[card.id] = spot;
        this.afterMove([card]);
        return true;
    }

    /**
     * Moves a whole zone by `delta`, measured from the positions in `base`.
     *
     * While a zone is dragged (`carried`), its cards are not repositioned one
     * by one: their container, the frame and the header are shifted together
     * by one transform, which is a single layer for the compositor however
     * many cards the zone has. `settleZone()` writes the positions afterwards.
     *
     * @returns {boolean} Whether the zone moved.
     */
    moveZone(zone, base, delta, { carried = false } = {}) {
        const allowed = placeZone(zone.id, delta, this.zones, { ...this.positions, ...this.pick(base, zone.cards) });
        if (allowed === null) {
            return false;
        }
        let moved = false;
        for (const card of zone.cards) {
            const next = { x: base[card.id].x + allowed.dx, y: base[card.id].y + allowed.dy };
            moved = moved || next.x !== this.positions[card.id].x || next.y !== this.positions[card.id].y;
            this.positions[card.id] = next;
        }
        if (!moved) {
            return false;
        }
        if (carried) {
            this.frames = zoneFrames(this.zones, this.positions);
            const shift = `translate(${allowed.dx}px, ${allowed.dy}px)`;
            for (const element of [zone.frame, zone.header, zone.cardsEl]) {
                element.style.transform = shift;
            }
            this.redrawLinks(zone.cards);
        } else {
            this.afterMove(zone.cards);
        }
        return true;
    }

    /** A zone that was carried by a transform gets its positions written; the transform goes. */
    settleZone(zone) {
        for (const element of [zone.frame, zone.header, zone.cardsEl]) {
            element.style.transform = '';
        }
        zone.el.classList.remove('canvasview-zone--dragging');
        this.afterMove(zone.cards);
    }

    pick(positions, cards) {
        return Object.fromEntries(cards.map(card => [card.id, positions[card.id]]));
    }

    /** Writes moved cards to the DOM: their boxes, the frames of their zones and their lines. */
    afterMove(cards) {
        this.frames = zoneFrames(this.zones, this.positions);
        const zones = new Set();
        for (const card of cards) {
            this.applyCard(card);
            zones.add(card.zone);
        }
        zones.forEach(zone => this.applyZone(zone));
        this.redrawLinks(cards);
    }

    /**
     * Picks up a card or a zone with its Move button: the way to arrange
     * without dragging. Arrow keys move it, Enter drops it, Escape puts it
     * back; a click on the surface puts it there.
     */
    startMove({ card = null, zone = null }) {
        if (!this.arranging || this.resetting || this.zoom < ARRANGE_MIN_ZOOM || (card === null && zone === null) || card?.floating) {
            return;
        }
        this.endMove(true);
        if (zone?.collapsed) {
            this.setCollapsed(zone, false);
        }
        this.move = { card, zone, base: { ...this.positions }, moved: false };
        this.root.classList.add('canvasview--placing');
        if (card) {
            card.el.classList.add('canvasview-card--moving');
        } else {
            zone.el.classList.add('canvasview-zone--moving');
        }
        // The keys of the move act only while this element has the focus (a browser does not always focus a clicked button).
        this.moveHolder()?.focus();
        this.announce(this.lang(
            'canvas.move.start',
            'Moving {title}. Use the arrow keys, or click a place on the canvas. Press Enter to drop, Escape to cancel.',
            { title: card ? card.title : zone.title },
        ));
    }

    /** The element that has the focus while something is picked up: the card, or the Move button of the zone. */
    moveHolder() {
        if (this.move === null) {
            return null;
        }
        return this.move.card ? this.move.card.el : this.move.zone.moveButton;
    }

    /**
     * @returns {boolean} Whether the key belonged to the move.
     */
    onMoveKey(event) {
        const move = this.move;
        const step = nudge(event.key, event.shiftKey);
        if (step) {
            event.preventDefault();
            let moved = false;
            if (move.card) {
                const spot = stepCard(move.card.id, step, this.zones, this.positions);
                if (spot) {
                    this.positions[move.card.id] = spot;
                    this.afterMove([move.card]);
                    moved = true;
                }
            } else {
                const allowed = stepZone(move.zone.id, step, this.zones, this.positions);
                if (allowed) {
                    for (const card of move.zone.cards) {
                        this.positions[card.id] = { x: this.positions[card.id].x + allowed.dx, y: this.positions[card.id].y + allowed.dy };
                    }
                    this.afterMove(move.zone.cards);
                    moved = true;
                }
            }
            if (moved) {
                move.moved = true;
                this.growWorld();
                this.keepInView(move);
            } else {
                this.announce(this.lang('canvas.move.blocked', 'No free place there'));
            }
            return true;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            this.endMove(true);
            return true;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            this.endMove(false);
            return true;
        }
        return false;
    }

    /** Scrolls the surface so that what is being moved stays in view. */
    keepInView(move) {
        this.reveal(move.card ? this.boxOf(move.card) : this.displayFrame(move.zone));
    }

    /**
     * Scrolls the surface as little as needed to show a box of the world in
     * full, clear of the edges and of the zoom controls. Of a box that is
     * larger than the surface its top left corner is shown.
     */
    reveal(box) {
        const left = (box.x - this.world.x) * this.zoom + this.pad.x;
        const top = (box.y - this.world.y) * this.zoom + this.pad.y;
        const right = left + Math.min(box.w * this.zoom, this.viewport.width - 96);
        const bottom = top + Math.min(box.h * this.zoom, this.viewport.height - 144);
        const { surface } = this.el;
        if (left - 24 < surface.scrollLeft) {
            surface.scrollLeft = left - 24;
        } else if (right + 24 > surface.scrollLeft + this.viewport.width) {
            surface.scrollLeft = right + 24 - this.viewport.width;
        }
        if (top - 24 < surface.scrollTop) {
            surface.scrollTop = top - 24;
        } else if (bottom + 72 > surface.scrollTop + this.viewport.height) {
            surface.scrollTop = bottom + 72 - this.viewport.height;
        }
    }

    /** A click on the surface while something is picked up: it goes there, as near as the rules allow. */
    placeMoveAt(point) {
        const move = this.move;
        if (move.card) {
            move.moved = this.moveCard(move.card, { x: point.x - CARD_WIDTH / 2, y: point.y - move.card.h / 2 }) || move.moved;
        } else {
            const frame = this.frames[move.zone.id];
            const delta = { dx: point.x - (frame.x + frame.w / 2), dy: point.y - (frame.y + HEADER_BAND / 2) };
            move.moved = this.moveZone(move.zone, { ...this.positions }, delta) || move.moved;
        }
        this.endMove(true);
    }

    /**
     * @param {boolean} commit Drop it where it is, or put it back where it was picked up.
     */
    endMove(commit) {
        const move = this.move;
        if (!move) {
            return;
        }
        this.move = null;
        this.root.classList.remove('canvasview--placing');
        move.card?.el.classList.remove('canvasview-card--moving');
        move.zone?.el.classList.remove('canvasview-zone--moving');
        const title = move.card ? move.card.title : move.zone.title;
        if (commit && move.moved) {
            this.commitArrangement();
            this.announce(this.lang('canvas.move.dropped', '{title} moved', { title }));
        } else {
            if (!commit) {
                const cards = move.card ? [move.card] : move.zone.cards;
                Object.assign(this.positions, this.pick(move.base, cards));
                this.afterMove(cards);
            }
            // Put down where it was picked up, or put back: either way it is in its old place.
            this.announce(this.lang('canvas.move.cancelled', 'Move cancelled. {title} is back in its place.', { title }));
        }
        this.reframe();
    }

    // =========================================================================
    // Saving the arrangement
    // =========================================================================

    /**
     * Something was moved. From now on every record card on the canvas has a
     * saved position, not only the moved one: the layout model places cards
     * without a saved position next to the saved ones of their zone, so saving
     * a single card would rearrange all the others on the next visit.
     */
    commitArrangement() {
        for (const card of this.records()) {
            const position = this.positions[card.id];
            const clamped = clampPoint([position.x, position.y]);
            const saved = this.saved[card.id];
            if (!saved || saved[0] !== clamped[0] || saved[1] !== clamped[1]) {
                journalCommit(this.journal, card.id, clamped, saved);
                this.saved[card.id] = clamped;
                this.unsaved.add(card.id);
            }
        }
        this.writeJournal();
        this.hasSavedLayout = true;
        this.updateArrangeControls();
        window.clearTimeout(this.saveTimer);
        this.saveTimer = window.setTimeout(() => this.flushSave(), SAVE_DELAY);
    }

    journalKey() {
        return `recordsListTypes.canvas.journal.${this.config.userId ?? 0}.${this.config.pageId ?? 0}.${this.config.scope ?? '*'}`;
    }

    writeJournal(journal = this.journal) {
        try {
            if (Object.keys(journal).length > 0) {
                window.sessionStorage.setItem(this.journalKey(), serializeJournal(journal));
            } else {
                window.sessionStorage.removeItem(this.journalKey());
            }
        } catch {
            // No session storage: a move that is on its way when the page goes away is then in the hands of its request alone.
        }
    }

    /**
     * A former document of this canvas may have gone away while positions were
     * on their way to the server: the module reloads itself after saving in
     * the contextual editor, for example. What that document had committed is
     * in the journal. It is shown instead of what the server sent with the
     * page, and it is sent again, so the last move has the last word whatever
     * became of the requests of the former document.
     */
    replayJournal() {
        if (!this.config.saveUrl) {
            return;
        }
        let raw = null;
        try {
            raw = window.sessionStorage.getItem(this.journalKey());
        } catch {
            return;
        }
        const replay = journalReplay(
            parseJournal(raw),
            this.saved,
            cardId => this.cards.has(cardId) && !this.cards.get(cardId).floating,
        );
        this.journal = replay.journal;
        Object.assign(this.saved, replay.positions);
        this.writeJournal();
        this.resendUnconfirmed(REPLAY_DELAY);
    }

    /** What the server has not confirmed is owed (again): the positions of the journal whose cards are on the canvas. */
    oweUnconfirmed() {
        for (const cardId of Object.keys(this.journal)) {
            if (this.saved[cardId] && this.cards.has(cardId)) {
                this.unsaved.add(cardId);
            }
        }
    }

    /** Sends the positions of the journal (again) after `delay`. */
    resendUnconfirmed(delay) {
        this.oweUnconfirmed();
        if (this.unsaved.size > 0) {
            this.hasSavedLayout = true;
            window.clearTimeout(this.saveTimer);
            this.saveTimer = window.setTimeout(() => this.flushSave(), delay);
        }
    }

    /**
     * A request to one of the two arrangement routes. It is sent "keepalive":
     * the browser completes it also when the document goes away meanwhile.
     */
    post(url, body) {
        return new AjaxRequest(url).post(body, {
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            keepalive: true,
        });
    }

    /**
     * Sends the positions that changed. What goes out is the committed
     * arrangement (`saved`), not what is on screen: a card that is being moved
     * right now may still go back to where it was. Requests are serialised:
     * while one is on its way the next waits and then sends the latest state,
     * so an older answer can never overwrite a newer arrangement on the server.
     *
     * `unloading`: the document goes away. Nobody will be here to send a next
     * portion or to read an answer, and a request that is on its way cannot
     * be waited for: the browser may cut it off with the document, and tells
     * the script so only afterwards. So everything the server has not
     * confirmed leaves at once, what is on its way included. The order in
     * which the server gets the requests is then no longer certain; the
     * journal knows what was sent, and the next load of this canvas puts it
     * right (see `replayJournal()`).
     */
    flushSave({ unloading = false } = {}) {
        window.clearTimeout(this.saveTimer);
        this.saveTimer = 0;
        if (this.resetting) {
            // What is pending goes out when the reset failed or was called off, and is void when it succeeded.
            return Promise.resolve();
        }
        if (this.saveRequest && !unloading) {
            this.saveQueued = true;
            return this.saveRequest;
        }
        if (unloading) {
            this.oweUnconfirmed();
        }
        if (this.unsaved.size === 0 || !this.config.saveUrl) {
            return Promise.resolve();
        }
        const cardIds = Array.from(this.unsaved);
        this.unsaved.clear();
        const payloads = savePayloads(this.saved, cardIds);
        const send = (positions) => {
            journalSent(this.journal, positions);
            this.writeJournal();
            return this.post(this.config.saveUrl, { pageId: this.config.pageId, scope: this.config.scope, positions });
        };
        if (unloading) {
            for (const positions of payloads) {
                send(positions).catch(() => {});
            }
            return Promise.resolve();
        }
        this.saveRequest = (async () => {
            try {
                for (const positions of payloads) {
                    const response = await send(positions);
                    const answer = await response.resolve();
                    if (answer?.success !== true) {
                        throw new Error(answer?.message || '');
                    }
                    journalConfirm(this.journal, positions);
                    this.writeJournal();
                }
            } catch (error) {
                // The arrangement stays as it is on screen and goes out again with the next move,
                // or with the document when that is what cut the request off.
                cardIds.forEach(cardId => this.unsaved.add(cardId));
                this.saveQueued = false;
                if (!(await this.cutOff(error))) {
                    Notification.error(
                        this.lang('canvas.save.failed', 'The arrangement was not saved'),
                        await this.errorMessage(error)
                            || this.lang('canvas.save.failed.message', 'It stays on screen as it is and is saved with your next move.'),
                    );
                }
            } finally {
                this.saveRequest = null;
            }
            if (this.saveQueued) {
                this.saveQueued = false;
                await this.flushSave();
            }
        })();
        return this.saveRequest;
    }

    /** The message of a failed request: the server answers `{success: false, message}`. */
    async errorMessage(error) {
        if (error && typeof error.resolve === 'function') {
            try {
                const answer = await error.resolve();
                return typeof answer?.message === 'string' ? answer.message : '';
            } catch {
                return '';
            }
        }
        return error instanceof Error ? error.message : '';
    }

    /**
     * Whether a request failed because this document is going away. A browser
     * cuts the requests of a frame off when the frame reloads or leaves for
     * another page, and the script hears of that before `pagehide`. So the
     * answer is given a moment later: in a document that is gone that moment
     * never comes, and in one that is leaving the signs of it are there by then.
     *
     * Only a request that got no answer at all can have been cut off. When the
     * server answered and said no, that is a failure like any other.
     */
    async cutOff(error) {
        if (!(error instanceof TypeError)) {
            return false;
        }
        await new Promise((resolve) => {
            window.setTimeout(resolve, CUT_OFF_GRACE);
        });
        return this.left || performance.now() - this.leavingSince < LEAVING_WINDOW;
    }

    /**
     * Discards the saved arrangement after a confirmation.
     *
     * From the click until the server has answered nothing can be moved and
     * nothing is saved, so the reset is the last word and no move slips in
     * behind it. A save that is on its way ends first. Positions that have not
     * reached the server yet stay pending: when the reset is called off or
     * fails they are sent after all, when it succeeds they are void.
     */
    async resetArrangement() {
        if (!this.config.resetUrl || this.resetting) {
            return;
        }
        this.endMove(false);
        this.cancelPress();
        this.resetting = true;
        this.updateArrangeControls();
        try {
            if (!(await this.confirmReset())) {
                return;
            }
            window.clearTimeout(this.saveTimer);
            this.saveTimer = 0;
            await this.saveRequest;
            // While the reset is on its way the journal is out of storage: should the document go away now,
            // the next one must not bring back what the reset was meant to discard.
            this.writeJournal({});
            try {
                const response = await this.post(this.config.resetUrl, { pageId: this.config.pageId, scope: this.config.scope });
                const answer = await response.resolve();
                if (answer?.success !== true) {
                    throw new Error(answer?.message || '');
                }
            } catch (error) {
                if (await this.cutOff(error)) {
                    // Whether the reset arrived is not known. What was pending is void all the same: the reset was asked for.
                    this.unsaved.clear();
                    this.journal = {};
                    return;
                }
                this.writeJournal();
                Notification.error(
                    this.lang('canvas.reset.failed', 'The arrangement was not reset'),
                    await this.errorMessage(error) || this.lang('notification.requestFailed', 'Request failed'),
                );
                return;
            }
            this.saved = {};
            this.unsaved.clear();
            this.journal = {};
            this.saveQueued = false;
            this.hasSavedLayout = false;
            if (this.interactive) {
                this.positions = layout(this.zones, {}, { aspect: this.viewport.width / Math.max(1, this.viewport.height) }).positions;
                this.applyGeometry();
                for (const [index, path] of this.linkPaths) {
                    path.setAttribute('d', this.linkShape(index));
                }
                this.fit({ minZoom: READABLE_ZOOM });
            }
            Notification.success(this.lang('canvas.reset.done', 'Arrangement reset'));
        } finally {
            this.resetting = false;
            this.updateArrangeControls();
            if (this.unsaved.size > 0) {
                this.flushSave();
            }
        }
    }

    /** Asks with the modal of the backend; the reset cannot be undone. */
    async confirmReset() {
        const title = this.lang('canvas.arrange.reset', 'Reset arrangement');
        const message = this.lang('canvas.reset.confirm', 'All cards and tables return to the automatic layout. This cannot be undone.');
        let Modal;
        let severity;
        try {
            Modal = (await import('@typo3/backend/modal.js')).default;
            severity = (await import('@typo3/backend/enum/severity.js')).SeverityEnum.warning;
        } catch {
            return window.confirm(message);
        }
        return new Promise((resolve) => {
            let confirmed = false;
            const modal = Modal.confirm(title, message, severity, [
                {
                    text: this.lang('action.cancel', 'Cancel'),
                    btnClass: 'btn-default',
                    name: 'cancel',
                    active: true,
                    trigger: (event, instance) => instance.hideModal(),
                },
                {
                    text: title,
                    btnClass: 'btn-warning',
                    name: 'ok',
                    trigger: (event, instance) => {
                        confirmed = true;
                        instance.hideModal();
                    },
                },
            ]);
            modal.addEventListener('typo3-modal-hidden', () => resolve(confirmed));
        });
    }
}

function initialize() {
    document.querySelectorAll('[data-canvas]').forEach((root) => {
        if (!root.canvasView) {
            root.canvasView = new CanvasView(root);
        }
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initialize, { once: true });
} else {
    initialize();
}

export default CanvasView;
