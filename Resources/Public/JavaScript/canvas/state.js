/**
 * Canvas view: everything that is not geometry.
 *
 * Quick filter, relations, view state and the bookkeeping for saving an
 * arrangement. Like layout.js these are pure functions without imports and
 * without DOM access, so they run in the backend and under `node --test`.
 */

/** The states a card can be in; a record is "visible" when it is none of the others. */
export const CARD_STATES = ['visible', 'hidden', 'scheduled', 'expired'];
/** The state chips of the quick filter. `workspace` matches every card that differs in the workspace. */
export const FILTER_STATES = [...CARD_STATES, 'workspace'];
export const RELATION_MODES = ['off', 'selected', 'all'];

/** The server accepts this many positions in one request. */
export const SAVE_CHUNK = 500;
/**
 * Maximum UTF-8 JSON byte length of the `positions` map in one save request.
 * Leaves comfortable headroom under the 64 KiB `fetch(..., { keepalive: true })`
 * body limit for the surrounding request envelope (`pageId`, `scope`, etc.).
 */
export const SAVE_MAX_BYTES = 48 * 1024;
/** Coordinates outside this range are not accepted by the server. */
export const COORDINATE_LIMIT = 100000;

const utf8Encoder = typeof TextEncoder === 'function' ? new TextEncoder() : null;
const utf8Bytes = text => (utf8Encoder ? utf8Encoder.encode(text).length : text.length);

/** Rounds and clamps one coordinate into the integer range the server accepts. */
export function clampCoordinate(value) {
    return Math.min(COORDINATE_LIMIT, Math.max(-COORDINATE_LIMIT, Math.round(value))) + 0;
}

/** Rounds and clamps a `[x, y]` coordinate pair into the accepted server range. */
export function clampPoint(point) {
    return [clampCoordinate(point[0]), clampCoordinate(point[1])];
}

// ---------------------------------------------------------------------------
// Quick filter
// ---------------------------------------------------------------------------

/** Lower case, without diacritics and with single spaces, so "arger" finds "Ärger". */
export function normalizeText(text) {
    return String(text ?? '')
        .normalize('NFKD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
}

/**
 * @param {string} term What the user typed. Words are combined with AND.
 * @param {Iterable<string>} states The pressed state chips. They are combined with OR.
 */
export function createFilter(term = '', states = []) {
    const normalized = normalizeText(term);
    return {
        words: normalized === '' ? [] : normalized.split(' '),
        states: new Set([...states].filter(state => FILTER_STATES.includes(state))),
    };
}

export const isFilterActive = filter => filter.words.length > 0 || filter.states.size > 0;

/**
 * @param {{search: string, state: string, workspace: boolean}} card `search` is already normalised.
 */
export function matchesFilter(card, filter) {
    if (!filter.words.every(word => card.search.includes(word))) {
        return false;
    }
    if (filter.states.size === 0) {
        return true;
    }
    return filter.states.has(card.state) || (card.workspace && filter.states.has('workspace'));
}

/** How many cards are in each state; the keys are FILTER_STATES. */
export function countStates(cards) {
    const counts = Object.fromEntries(FILTER_STATES.map(state => [state, 0]));
    for (const card of cards) {
        if (CARD_STATES.includes(card.state)) {
            counts[card.state]++;
        }
        if (card.workspace) {
            counts.workspace++;
        }
    }
    return counts;
}

/**
 * The state of a card after its record was hidden or shown.
 *
 * @param {boolean} hidden Whether the record is hidden now.
 * @param {string} whenShown The state the server announced for the record once it is not hidden:
 *        a record can still be scheduled or expired then.
 */
export function stateAfterToggle(hidden, whenShown) {
    if (hidden) {
        return 'hidden';
    }
    return CARD_STATES.includes(whenShown) && whenShown !== 'hidden' ? whenShown : 'visible';
}

/**
 * The entry `step` places after `current` in `ids`, wrapping around.
 * Without a current entry: the first one going forward, the last one going back.
 */
export function cycle(ids, current, step = 1) {
    if (ids.length === 0) {
        return null;
    }
    const index = ids.indexOf(current);
    if (index === -1) {
        return step < 0 ? ids[ids.length - 1] : ids[0];
    }
    return ids[(index + step + ids.length) % ids.length];
}

// ---------------------------------------------------------------------------
// Relations
// ---------------------------------------------------------------------------

/**
 * @param {Array<[string, string, string]>} links `[from, to, label]`: "from" uses "to".
 * @param {(cardId: string) => boolean} has Whether a card is on the canvas.
 * @returns {{links: {index: number, from: string, to: string, label: string}[], byCard: Map<string, number[]>}}
 */
export function indexLinks(links, has) {
    const index = { links: [], byCard: new Map() };
    const seen = new Set();
    for (const entry of Array.isArray(links) ? links : []) {
        if (!Array.isArray(entry) || typeof entry[0] !== 'string' || typeof entry[1] !== 'string') {
            continue;
        }
        const [from, to] = entry;
        const label = typeof entry[2] === 'string' ? entry[2] : '';
        const key = `${from}\u0000${to}\u0000${label}`;
        if (from === to || !has(from) || !has(to) || seen.has(key)) {
            continue;
        }
        seen.add(key);
        const link = { index: index.links.length, from, to, label };
        index.links.push(link);
        for (const cardId of [from, to]) {
            if (!index.byCard.has(cardId)) {
                index.byCard.set(cardId, []);
            }
            index.byCard.get(cardId).push(link.index);
        }
    }
    return index;
}

/** The cards that share a link with `cardId`. */
export function neighbours(index, cardId) {
    const result = new Set();
    for (const linkIndex of index.byCard.get(cardId) ?? []) {
        const link = index.links[linkIndex];
        result.add(link.from === cardId ? link.to : link.from);
    }
    return result;
}

/**
 * The links to draw.
 *
 * @param {'off'|'selected'|'all'} mode
 * @param {Iterable<string>} activeCards The selected, hovered and focused cards.
 * @param {(cardId: string) => boolean} isDrawable False for cards of a collapsed zone.
 * @returns {{index: number, active: boolean}[]} `active` links belong to an active card.
 */
export function linksToDraw(index, mode, activeCards, isDrawable = () => true) {
    if (mode === 'off') {
        return [];
    }
    const active = new Set();
    for (const cardId of activeCards) {
        for (const linkIndex of index.byCard.get(cardId) ?? []) {
            active.add(linkIndex);
        }
    }
    const candidates = mode === 'all' ? index.links.map(link => link.index) : [...active].sort((a, b) => a - b);
    return candidates
        .filter(linkIndex => isDrawable(index.links[linkIndex].from) && isDrawable(index.links[linkIndex].to))
        .map(linkIndex => ({ index: linkIndex, active: active.has(linkIndex) }));
}

/**
 * The relations mode a canvas starts with.
 *
 * The configured mode is the default and the user's stored choice wins over
 * it, with one exception: `off` is not a default but a switch. The server
 * sends no relations then, so the control is not offered and a stored choice
 * does not apply (it is kept for the day relations are switched on again).
 *
 * @param {string} configured `mod.web_list.canvasView.relations` as the server resolved it.
 * @param {string|null} stored The mode the user picked on an earlier visit.
 * @returns {{mode: string, available: boolean, chosen: boolean}} `chosen`: the mode is the user's, not the default.
 */
export function resolveRelationsMode(configured, stored) {
    const fallback = RELATION_MODES.includes(configured) ? configured : 'selected';
    if (fallback === 'off') {
        return { mode: 'off', available: false, chosen: false };
    }
    return RELATION_MODES.includes(stored)
        ? { mode: stored, available: true, chosen: true }
        : { mode: fallback, available: true, chosen: false };
}

// ---------------------------------------------------------------------------
// View state (zoom, scroll position, collapsed zones, relations mode)
// ---------------------------------------------------------------------------

const isNumber = value => typeof value === 'number' && Number.isFinite(value);

/** How many cards stand for the content of a canvas in its fingerprint. */
export const CONTENT_SAMPLE = 32;

/** FNV-1a, 32 bit: a small, even hash for card ids. */
function hashText(text) {
    let hash = 0x811c9dc5;
    for (let index = 0; index < text.length; index++) {
        hash ^= text.charCodeAt(index);
        hash = Math.imul(hash, 0x01000193);
    }
    return hash >>> 0;
}

/**
 * A fingerprint of what a canvas holds: the number of its cards and a sample
 * of them, namely the smallest hashes of their ids. The same cards always
 * give the same sample, in any order, and two samples tell how much two sets
 * of cards have in common without keeping every id (see `sameContent()`).
 *
 * @param {Iterable<string>} cardIds The record cards on the canvas.
 * @returns {{count: number, sample: number[]}} The sample is sorted.
 */
export function contentFingerprint(cardIds, size = CONTENT_SAMPLE) {
    const hashes = [...new Set([...cardIds].map(cardId => hashText(String(cardId))))].sort((a, b) => a - b);
    return { count: hashes.length, sample: hashes.slice(0, size) };
}

/**
 * Whether two fingerprints stand for the same content, give or take a few
 * cards: at least half of the cards of both together are in both. A record
 * that was added, deleted or filtered away leaves the content the same;
 * another page of a table, a search or a filter that keeps little does not.
 *
 * With every card in the sample this is exact. Larger sets are compared by
 * the smallest hashes of both samples together, which is the usual estimate
 * of the overlap of two sets from such samples.
 *
 * @param {{count: number, sample: number[]}|null} a
 * @param {{count: number, sample: number[]}|null} b
 */
export function sameContent(a, b, size = CONTENT_SAMPLE) {
    if (!a || !b) {
        return false;
    }
    if (a.count === 0 || b.count === 0) {
        return a.count === b.count;
    }
    const complete = a.count === a.sample.length && b.count === b.sample.length;
    const union = [...new Set([...a.sample, ...b.sample])].sort((x, y) => x - y);
    const compared = complete ? union : union.slice(0, size);
    const inA = new Set(a.sample);
    const inB = new Set(b.sample);
    const shared = compared.filter(hash => inA.has(hash) && inB.has(hash)).length;
    return shared * 2 >= compared.length;
}

/**
 * Reads the view state from storage. Anything unexpected is dropped, so a
 * value written by another version never breaks the canvas.
 *
 * @param {string|null|undefined} raw
 * @param {{minZoom: number, maxZoom: number}} limits
 * @returns {{view: {zoom: number, x: number, y: number}|null, content: {count: number, sample: number[]}|null, collapsed: string[], relations: string|null}}
 *          `content` is the fingerprint of the cards the view was stored for.
 */
export function parseViewState(raw, limits) {
    const state = { view: null, content: null, collapsed: [], relations: null };
    let data;
    try {
        data = JSON.parse(raw ?? '');
    } catch {
        return state;
    }
    if (data === null || typeof data !== 'object') {
        return state;
    }
    if (isNumber(data.zoom) && isNumber(data.x) && isNumber(data.y)) {
        state.view = {
            zoom: Math.min(limits.maxZoom, Math.max(limits.minZoom, data.zoom)),
            x: data.x,
            y: data.y,
        };
    }
    if (Number.isInteger(data.cards) && data.cards >= 0 && typeof data.sample === 'string') {
        const sample = data.sample === '' ? [] : data.sample.split('.').map(part => Number.parseInt(part, 36));
        if (sample.every(hash => Number.isInteger(hash) && hash >= 0) && sample.length <= data.cards) {
            state.content = { count: data.cards, sample: sample.sort((a, b) => a - b) };
        }
    }
    if (Array.isArray(data.collapsed)) {
        state.collapsed = [...new Set(data.collapsed.filter(zoneId => typeof zoneId === 'string'))];
    }
    if (RELATION_MODES.includes(data.relations)) {
        state.relations = data.relations;
    }
    return state;
}

/**
 * @param {{view: {zoom: number, x: number, y: number}|null, content?: {count: number, sample: number[]}|null, collapsed: Iterable<string>, relations: string|null}} state
 */
export function serializeViewState(state) {
    const data = { collapsed: [...state.collapsed] };
    if (state.view) {
        data.zoom = Math.round(state.view.zoom * 1000) / 1000;
        data.x = Math.round(state.view.x);
        data.y = Math.round(state.view.y);
    }
    if (state.content) {
        data.cards = state.content.count;
        data.sample = state.content.sample.map(hash => hash.toString(36)).join('.');
    }
    if (RELATION_MODES.includes(state.relations)) {
        data.relations = state.relations;
    }
    return JSON.stringify(data);
}

/**
 * What a canvas keeps while the module reloads itself after an action on a
 * record: the selected card and whether Arrange mode was on.
 *
 * @param {{selected: string|null, arranging: boolean}} session
 */
export function serializeSession(session) {
    return JSON.stringify({
        selected: typeof session.selected === 'string' ? session.selected : null,
        arranging: session.arranging === true,
    });
}

/**
 * @param {string|null|undefined} raw
 * @returns {{selected: string|null, arranging: boolean}}
 */
export function parseSession(raw) {
    const session = { selected: null, arranging: false };
    let data;
    try {
        data = JSON.parse(raw ?? '');
    } catch {
        return session;
    }
    if (data === null || typeof data !== 'object') {
        return session;
    }
    if (typeof data.selected === 'string' && data.selected !== '') {
        session.selected = data.selected;
    }
    session.arranging = data.arranging === true;
    return session;
}

// ---------------------------------------------------------------------------
// Arrangement
// ---------------------------------------------------------------------------

/**
 * The saved positions as the server sent them: `{ "<table>:<uid>": [x, y] }`.
 * An empty PHP array arrives as `[]`; malformed entries are dropped.
 */
export function parsePositions(raw) {
    const positions = {};
    if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) {
        return positions;
    }
    for (const [cardId, point] of Object.entries(raw)) {
        if (Array.isArray(point) && point.length === 2 && isNumber(point[0]) && isNumber(point[1])) {
            positions[cardId] = clampPoint(point);
        }
    }
    return positions;
}

/**
 * The positions to send to the server: integers inside the accepted range,
 * split by both entry count and UTF-8 JSON byte budget so even keepalive
 * unload requests with long table names stay safely below browsers' 64 KiB cap.
 *
 * They are taken from the committed arrangement, never from what is on
 * screen: a card that is being moved right now may still go back to where it
 * was.
 *
 * @param {Object<string, [number, number]>} saved The committed arrangement.
 * @param {Iterable<string>} cardIds The cards to save.
 * @param {number} [size=SAVE_CHUNK]
 * @param {number} [maxBytes=SAVE_MAX_BYTES]
 * @returns {Object<string, [number, number]>[]}
 */
export function savePayloads(saved, cardIds, size = SAVE_CHUNK, maxBytes = SAVE_MAX_BYTES) {
    const entries = [];
    for (const cardId of new Set(cardIds)) {
        const point = saved[cardId];
        if (Array.isArray(point) && point.length === 2 && isNumber(point[0]) && isNumber(point[1])) {
            entries.push([cardId, clampPoint(point)]);
        }
    }
    const payloads = [];
    let chunk = [];
    let chunkBytes = 2; // "{}"
    for (const [cardId, point] of entries) {
        const entryBytes = utf8Bytes(`${JSON.stringify(cardId)}:${JSON.stringify(point)}`);
        const commaBytes = chunk.length > 0 ? 1 : 0;
        if (chunk.length > 0 && (chunk.length >= size || (maxBytes > 0 && chunkBytes + commaBytes + entryBytes > maxBytes))) {
            payloads.push(Object.fromEntries(chunk));
            chunk = [];
            chunkBytes = 2;
        }
        chunk.push([cardId, point]);
        chunkBytes += (chunk.length > 1 ? 1 : 0) + entryBytes;
    }
    if (chunk.length > 0) {
        payloads.push(Object.fromEntries(chunk));
    }
    return payloads;
}

// ---------------------------------------------------------------------------
// Journal of unconfirmed positions
// ---------------------------------------------------------------------------
//
// The committed positions that the server has not confirmed yet, as
// `{ "<cardId>": { at, held } }`:
//
// - `at`    the committed position `[x, y]`
// - `held`  what the server may hold for the card as long as `at` is not
//           confirmed: the position it had before the card was moved (null:
//           none), followed by every position that was sent since
//
// The canvas keeps it in session storage, so it outlasts the document. When
// the module reloads while a save is on its way (after saving in the
// contextual editor, for example), the next load finds in it what was
// committed last and makes sure that this, and not an earlier position that
// happened to arrive later, is what is shown and stored.

const isPoint = value => Array.isArray(value) && value.length === 2 && isNumber(value[0]) && isNumber(value[1]);
const samePoint = (a, b) => (a === null || b === null ? a === b : a[0] === b[0] && a[1] === b[1]);

/**
 * A card was moved and the move was committed.
 *
 * @param {Object<string, {at: [number, number], held: Array<[number, number]|null>}>} journal Changed in place.
 * @param {[number, number]} at The committed position.
 * @param {[number, number]|null|undefined} before The position the server holds for the card, when it is not in the journal yet.
 */
export function journalCommit(journal, cardId, at, before) {
    const clampedAt = clampPoint(at);
    const entry = journal[cardId];
    if (entry) {
        entry.at = clampedAt;
    } else {
        journal[cardId] = { at: clampedAt, held: [isPoint(before) ? clampPoint(before) : null] };
    }
    return journal;
}

/**
 * A request with these positions has left.
 *
 * @param {Object<string, [number, number]>} positions One payload of `savePayloads()`.
 */
export function journalSent(journal, positions) {
    for (const [cardId, point] of Object.entries(positions)) {
        const entry = journal[cardId];
        if (entry && !samePoint(entry.held.at(-1) ?? null, point)) {
            entry.held.push([point[0], point[1]]);
        }
    }
    return journal;
}

/**
 * The server has stored these positions. A card whose committed position is
 * among them is settled; of a card that was moved again in the meantime the
 * server now holds the confirmed position, and the later one is still owed.
 *
 * @param {Object<string, [number, number]>} positions The payload of the request that was answered.
 */
export function journalConfirm(journal, positions) {
    for (const [cardId, point] of Object.entries(positions)) {
        const entry = journal[cardId];
        if (!entry) {
            continue;
        }
        if (samePoint(entry.at, point)) {
            delete journal[cardId];
            continue;
        }
        const index = entry.held.findLastIndex(held => samePoint(held, point));
        entry.held = [[point[0], point[1]], ...(index === -1 ? [] : entry.held.slice(index + 1))];
    }
    return journal;
}

/**
 * What a journal that a former document left behind means for the canvas
 * that loads now.
 *
 * For every card of the journal that is on the canvas, the position the
 * server sent is compared with what the journal knows:
 *
 * - It is the committed position, or one the server may hold instead (the
 *   one from before the move, or an earlier one that was sent): the card
 *   belongs to this journal. Its committed position is shown and sent again,
 *   also when it has arrived already, because an older request may still be
 *   on its way and would otherwise have the last word.
 * - It is anything else: the card was arranged somewhere else in the
 *   meantime (another window, a reset). That position stands.
 *
 * @param {Object<string, {at: [number, number], held: Array<[number, number]|null>}>} journal
 * @param {Object<string, [number, number]>} server The positions the server sent with the page.
 * @param {(cardId: string) => boolean} has Whether a card is on the canvas.
 * @returns {{positions: Object<string, [number, number]>, journal: Object}} The positions to show and send,
 *          and the journal that remains (entries of cards that are not on the canvas wait for their visit).
 */
export function journalReplay(journal, server, has) {
    const positions = {};
    const remaining = {};
    for (const [cardId, entry] of Object.entries(journal)) {
        if (!has(cardId)) {
            remaining[cardId] = entry;
            continue;
        }
        const current = isPoint(server[cardId]) ? server[cardId] : null;
        if (samePoint(current, entry.at) || entry.held.some(held => samePoint(held, current))) {
            positions[cardId] = [entry.at[0], entry.at[1]];
            remaining[cardId] = entry;
        }
    }
    return { positions, journal: remaining };
}

/**
 * Reads a journal from storage. Whatever is not a journal entry is dropped.
 *
 * @param {string|null|undefined} raw
 */
export function parseJournal(raw) {
    const journal = {};
    let data;
    try {
        data = JSON.parse(raw ?? '');
    } catch {
        return journal;
    }
    if (data === null || typeof data !== 'object' || Array.isArray(data)) {
        return journal;
    }
    for (const [cardId, entry] of Object.entries(data)) {
        if (entry === null || typeof entry !== 'object' || !isPoint(entry.at) || !Array.isArray(entry.held)) {
            continue;
        }
        journal[cardId] = {
            at: clampPoint(entry.at),
            held: entry.held
                .filter(point => point === null || isPoint(point))
                .map(point => (point === null ? null : clampPoint(point))),
        };
    }
    return journal;
}

export function serializeJournal(journal) {
    return JSON.stringify(journal);
}

/**
 * How far an arrow key moves a card or zone in move mode.
 *
 * @returns {{dx: number, dy: number}|null} null for any other key.
 */
export function nudge(key, large = false) {
    const step = large ? 64 : 16;
    switch (key) {
        case 'ArrowLeft':
            return { dx: -step, dy: 0 };
        case 'ArrowRight':
            return { dx: step, dy: 0 };
        case 'ArrowUp':
            return { dx: 0, dy: -step };
        case 'ArrowDown':
            return { dx: 0, dy: step };
        default:
            return null;
    }
}

// ---------------------------------------------------------------------------
// Zoom gesture
// ---------------------------------------------------------------------------

/**
 * The factor one wheel event changes the zoom by. A trackpad pinch sends many
 * small deltas, a mouse wheel few large ones; large ones are limited so one
 * notch is a step and not a jump.
 */
export function wheelZoomFactor(deltaY, deltaMode = 0) {
    let pixels = deltaY;
    if (deltaMode === 1) {
        pixels = deltaY * 16;
    } else if (deltaMode === 2) {
        pixels = deltaY * 24;
    }
    const limited = Math.max(-24, Math.min(24, pixels));
    return Math.exp(-limited * 0.01);
}

/**
 * Whether the world may get a compositor layer of its own while it is zoomed.
 * The layer is as large as the scaled world in device pixels; beyond the
 * budget the texture costs more than re-rastering does.
 */
export function fitsLayerBudget(world, zoom, devicePixelRatio = 1, budget = 16_000_000) {
    const ratio = devicePixelRatio > 0 ? devicePixelRatio : 1;
    return world.w * zoom * ratio * world.h * zoom * ratio <= budget;
}
