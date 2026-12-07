/**
 * Canvas view: geometry and layout.
 *
 * Pure functions without imports and without DOM access, so they run in the
 * backend and under `node --test` alike. All values are world pixels at 100 %
 * zoom; a box is `{ x, y, w, h }`.
 *
 * The rules implemented here are the ones the documentation promises:
 * saved positions are never changed, cards without a saved position get a
 * predictable slot below the saved cards of their zone, zones are the
 * bounding boxes of their cards, and nothing is dropped on top of something
 * else.
 */

export const CARD_WIDTH = 280;
/** Minimum distance between two cards. */
export const CARD_GAP = 16;
/** Space between a zone frame and its cards (left, right, bottom). */
export const ZONE_PADDING = 24;
/** Height of the zone header above the cards. */
export const ZONE_HEADER = 48;
/** Minimum distance between two zone frames. */
export const ZONE_GAP = 48;
/** Positions snap to this grid. Card width and gaps are multiples of it. */
export const GRID = 8;
/** Free space kept around the content inside the scrollable surface. */
export const WORLD_MARGIN = 160;

export const MIN_ZOOM = 0.25;
export const MAX_ZOOM = 1.5;
/** The first view of a canvas never zooms out further than this. */
export const READABLE_ZOOM = 0.6;
/** At and above: full cards. */
export const DETAIL_FULL = 0.75;
/** At and above: compact cards. Below: overview blocks. */
export const DETAIL_COMPACT = 0.45;

/** A compact block of cards is as wide as it is high, but not wider than this. */
const COMPACT_COLUMNS = 4;

// ---------------------------------------------------------------------------
// Boxes
// ---------------------------------------------------------------------------

export const snap = (value, grid = GRID) => Math.round(value / grid) * grid;

/** The next grid line at or after `value`. */
export const snapUp = (value, grid = GRID) => Math.ceil(value / grid) * grid;

/** The last grid line at or before `value`. */
export const snapDown = (value, grid = GRID) => Math.floor(value / grid) * grid;

/** True when the two boxes keep at least `gap` between them. */
export function apart(a, b, gap = 0) {
    return a.x >= b.x + b.w + gap
        || a.x + a.w + gap <= b.x
        || a.y >= b.y + b.h + gap
        || a.y + a.h + gap <= b.y;
}

/** Bounding box of the given boxes, or null without boxes. */
export function bounds(boxes) {
    if (boxes.length === 0) {
        return null;
    }
    const x = Math.min(...boxes.map(box => box.x));
    const y = Math.min(...boxes.map(box => box.y));
    return {
        x,
        y,
        w: Math.max(...boxes.map(box => box.x + box.w)) - x,
        h: Math.max(...boxes.map(box => box.y + box.h)) - y,
    };
}

/** The frame of a zone around the bounding box of its cards. */
export function frameAround(box) {
    return {
        x: box.x - ZONE_PADDING,
        y: box.y - ZONE_HEADER - ZONE_PADDING,
        w: box.w + ZONE_PADDING * 2,
        h: box.h + ZONE_HEADER + ZONE_PADDING * 2,
    };
}

/** Area of `b` that lies closer to `a` than `gap`. 0 when they are apart. */
function crowding(a, b, gap) {
    const width = Math.min(a.x + a.w + gap, b.x + b.w) - Math.max(a.x - gap, b.x);
    const height = Math.min(a.y + a.h + gap, b.y + b.h) - Math.max(a.y - gap, b.y);
    return width > 0 && height > 0 ? width * height : 0;
}

/**
 * The position nearest to `box` that keeps `gap` to every box in `others`
 * and satisfies `fits`. Candidates are the box itself and the box pushed
 * against an edge of each obstacle, snapped away from the obstacle.
 * Returns null when no candidate is free.
 */
export function freeSpot(box, others, gap = CARD_GAP, fits = () => true) {
    const isFree = candidate => others.every(other => apart(candidate, other, gap)) && fits(candidate);
    if (isFree(box)) {
        return box;
    }
    // Nearest first, so the search can stop as soon as nothing nearer is left. With a few
    // hundred cards on the canvas this runs on every pointer move of a drag.
    const nearestFirst = (values, origin) => [...new Set(values)].sort((a, b) => Math.abs(a - origin) - Math.abs(b - origin));
    const xs = nearestFirst(
        [box.x, ...others.flatMap(other => [snapDown(other.x - box.w - gap), snapUp(other.x + other.w + gap)])],
        box.x,
    );
    const ys = nearestFirst(
        [box.y, ...others.flatMap(other => [snapDown(other.y - box.h - gap), snapUp(other.y + other.h + gap)])],
        box.y,
    );
    let best = null;
    let bestDistance = Infinity;
    for (const x of xs) {
        if (Math.abs(x - box.x) >= bestDistance) {
            break;
        }
        for (const y of ys) {
            const distance = Math.hypot(x - box.x, y - box.y);
            if (distance >= bestDistance) {
                break;
            }
            const candidate = { ...box, x, y };
            if (isFree(candidate)) {
                best = candidate;
                bestDistance = distance;
            }
        }
    }
    return best;
}

// ---------------------------------------------------------------------------
// Layout
// ---------------------------------------------------------------------------

const isPoint = value => Array.isArray(value)
    && value.length === 2
    && Number.isFinite(value[0])
    && Number.isFinite(value[1]);

/**
 * Columns of a compact block of `count` cards: as many columns as rows, four
 * at most. A block of new cards that joins an arranged zone has this shape,
 * and no zone is laid out narrower than this.
 */
const compactColumns = count => Math.min(COMPACT_COLUMNS, Math.max(1, Math.ceil(Math.sqrt(count))));

/**
 * How high a view of the given aspect ratio (width / height) must be to hold
 * a box. The smaller, the larger the zoom at which the box fits the view.
 */
const fitHeight = (size, aspect) => Math.max(size.w / aspect, size.h);

/**
 * Places cards in rows of `columns` below (left, top), in the given order.
 * A row is as high as its highest card. Returns the size of the block.
 */
function placeGrid(cards, left, top, columns, positions) {
    let y = top;
    let width = 0;
    for (let start = 0; start < cards.length; start += columns) {
        const row = cards.slice(start, start + columns);
        row.forEach((card, column) => {
            positions[card.id] = { x: left + column * (CARD_WIDTH + CARD_GAP), y };
        });
        width = Math.max(width, row.length * CARD_WIDTH + (row.length - 1) * CARD_GAP);
        y += Math.max(...row.map(card => card.h)) + CARD_GAP;
    }
    return { w: width, h: cards.length > 0 ? y - CARD_GAP - top : 0 };
}

/**
 * Places the cards of a zone below (left, top): the records as a grid of
 * `columns` in list order, the placeholders ("more", "empty") in a row of
 * their own below them. A placeholder therefore sits at the same place
 * whether the records above it were placed automatically or by hand.
 * Returns the size of the block.
 */
function placeCards(cards, left, top, columns, positions) {
    const records = cards.filter(card => !card.floating);
    const placeholders = cards.filter(card => card.floating);
    const grid = placeGrid(records, left, top, Math.max(1, columns), positions);
    if (placeholders.length === 0) {
        return grid;
    }
    const offset = records.length > 0 ? grid.h + CARD_GAP : 0;
    const row = placeGrid(placeholders, left, top + offset, placeholders.length, positions);
    return { w: Math.max(grid.w, row.w), h: offset + row.h };
}

/** Size of the frame of a zone whose records are laid out automatically in `columns`. */
function automaticFrameSize(zone, columns) {
    const inner = placeCards(zone.cards, 0, 0, columns, {});
    return {
        w: Math.max(inner.w, CARD_WIDTH) + ZONE_PADDING * 2,
        h: inner.h + ZONE_HEADER + ZONE_PADDING * 2,
    };
}

/**
 * Packs frames into rows from left to right, `perRow` frames per row at most.
 * Returns the frames' top-left corners and the size of the whole block.
 */
function packRows(sizes, perRow) {
    const places = [];
    let x = 0;
    let y = 0;
    let rowHeight = 0;
    let width = 0;
    sizes.forEach((size, index) => {
        if (index > 0 && index % perRow === 0) {
            x = 0;
            y += rowHeight + ZONE_GAP;
            rowHeight = 0;
        }
        places.push({ x, y });
        x += size.w + ZONE_GAP;
        width = Math.max(width, x - ZONE_GAP);
        rowHeight = Math.max(rowHeight, size.h);
    });
    return { places, w: width, h: y + rowHeight };
}

/**
 * The automatic arrangement of zones that have no saved card: how many
 * columns each zone gets and how many zones share a row.
 *
 * The aim is the arrangement that shows everything at the largest zoom in a
 * view of the given aspect ratio, so the canvas uses the width it has: a
 * table with a hundred cards becomes a block shaped like the view, not a
 * strip four cards wide. A zone is never narrower than a compact block, so
 * small tables stay blocks with a header that has room for its title.
 *
 * Every column count from the compact one up to one row is measured with the
 * real card heights: a row is as high as its highest card, so with cards of
 * different heights a count that leaves the last row short can be the lowest
 * of all. Of two counts that fit equally the narrower one wins; with cards
 * of one height that is the one whose rows are full.
 *
 * For every number of zones per row the zones are shaped twice, like the
 * whole view and like their share of it, and the best of all these
 * arrangements wins.
 *
 * @param {{id: string, cards: {id: string, h: number, floating?: boolean}[]}[]} zones
 * @param {number} aspect Width / height of the view.
 * @returns {{columns: number[], block: {places: {x: number, y: number}[], w: number, h: number}}}
 */
function automaticArrangement(zones, aspect) {
    const shapes = zones.map((zone) => {
        const count = zone.cards.filter(card => !card.floating).length;
        const choices = [];
        for (let columns = compactColumns(count); columns <= Math.max(1, count); columns++) {
            choices.push({ columns, size: automaticFrameSize(zone, columns) });
        }
        return choices;
    });
    // The shape of a zone that fits a cell of the given aspect ratio best. Narrowest first, so a tie keeps the narrower.
    const shapeFor = (choices, cell) => choices.reduce((best, shape) => (
        fitHeight(shape.size, cell) < fitHeight(best.size, cell) ? shape : best
    ));

    let best = null;
    for (let perRow = 1; perRow <= zones.length; perRow++) {
        const rows = Math.ceil(zones.length / perRow);
        for (const cell of new Set([aspect, (aspect * rows) / perRow])) {
            const chosen = shapes.map(choices => shapeFor(choices, cell));
            const block = packRows(chosen.map(shape => shape.size), perRow);
            const height = fitHeight(block, aspect);
            if (best === null || height < best.height) {
                best = { height, block, columns: chosen.map(shape => shape.columns) };
            }
        }
    }
    return best;
}

/**
 * Places the cards of an arranged zone that have no saved position.
 *
 * In this order: as one block directly below the saved cards; card by card
 * in the free places between the saved cards, so the zone does not grow; as
 * one block to the right of the saved cards, to their left, above them; and
 * when the zone is hemmed in on every side, card by card at the place nearest
 * to "below" that lies outside the frames of the other zones. A place counts
 * as free when the cards there keep their gap to every other card and, except
 * in the last step, the frame of the zone comes no closer to another zone
 * than it already is. No card is ever put on another card, and no saved card
 * is moved to make room.
 *
 * @param {{id: string, h: number, floating?: boolean}[]} rest The cards to place, in list order.
 * @param {{x: number, y: number, w: number, h: number}} saved Bounding box of the saved cards of the zone.
 * @param {{x: number, y: number, w: number, h: number}[]} placed The boxes of every card that has a position; grows.
 * @param {{x: number, y: number, w: number, h: number}[]} otherFrames The frames of the other arranged zones.
 * @param {(block: {x: number, y: number, w: number, h: number}) => boolean} keepsZonesApart
 * @param {Object<string, {x: number, y: number}>} positions Receives the positions.
 * @returns {{x: number, y: number, w: number, h: number}} Bounding box of the zone's cards afterwards.
 */
function placeRest(rest, saved, placed, otherFrames, keepsZonesApart, positions) {
    const clear = block => placed.every(other => apart(block, other, CARD_GAP));
    const boxAt = (card, at) => ({ x: at.x, y: at.y, w: CARD_WIDTH, h: card.h });
    const put = (cards, columns, spot) => {
        placeCards(cards, spot.x, spot.y, columns, positions);
        cards.forEach(card => placed.push(boxAt(card, positions[card.id])));
    };
    const blockOf = (cards) => {
        const columns = compactColumns(cards.filter(card => !card.floating).length);
        return { columns, size: placeCards(cards, 0, 0, columns, {}) };
    };
    const belowOf = size => ({ x: saved.x, y: snapUp(saved.y + saved.h + CARD_GAP), w: size.w, h: size.h });

    let block = blockOf(rest);
    const below = belowOf(block.size);
    if (keepsZonesApart(below) && clear(below)) {
        put(rest, block.columns, below);
        return bounds([saved, below]);
    }

    // The free places between the saved cards, nearest to "below" first.
    const inside = candidate => candidate.x >= saved.x
        && candidate.y >= saved.y
        && candidate.x + candidate.w <= saved.x + saved.w
        && candidate.y + candidate.h <= saved.y + saved.h;
    const left = [];
    for (const card of rest) {
        const spot = freeSpot(boxAt(card, below), placed, CARD_GAP, inside);
        if (spot === null) {
            left.push(card);
        } else {
            positions[card.id] = { x: spot.x, y: spot.y };
            placed.push(spot);
        }
    }
    if (left.length === 0) {
        return saved;
    }

    block = blockOf(left);
    const size = block.size;
    const side = [
        { x: snapUp(saved.x + saved.w + CARD_GAP), y: saved.y, w: size.w, h: size.h },
        { x: snapDown(saved.x - size.w - CARD_GAP), y: saved.y, w: size.w, h: size.h },
        { x: saved.x, y: snapDown(saved.y - size.h - CARD_GAP), w: size.w, h: size.h },
    ].find(candidate => keepsZonesApart(candidate) && clear(candidate));
    if (side) {
        put(left, block.columns, side);
        return bounds([saved, side]);
    }

    // No side is free: the frame of the zone will reach into a neighbour. The cards at least stay
    // outside the frames of the other zones, so no card looks as if it belonged to another table.
    const boxes = [saved];
    for (const card of left) {
        const wanted = boxAt(card, belowOf(size));
        const spot = freeSpot(wanted, [...placed, ...otherFrames], CARD_GAP)
            ?? freeSpot(wanted, placed, CARD_GAP)
            ?? { ...wanted, y: snapUp(Math.max(...placed.map(other => other.y + other.h)) + CARD_GAP) };
        positions[card.id] = { x: spot.x, y: spot.y };
        placed.push(spot);
        boxes.push(spot);
    }
    return bounds(boxes);
}

/**
 * Positions for every card.
 *
 * @param {{id: string, cards: {id: string, h: number, floating?: boolean}[]}[]} zones
 *        Zones in display order with their cards in list order. `floating`
 *        cards (the "more" and "empty" placeholders) never use a saved position.
 * @param {Object<string, [number, number]>} saved Saved positions by card id.
 * @param {{aspect?: number}} options `aspect` is width / height of the viewport.
 * @returns {{positions: Object<string, {x: number, y: number}>, arranged: string[]}}
 *          `arranged` lists the zones that contain at least one saved card.
 */
export function layout(zones, saved = {}, options = {}) {
    const aspect = options.aspect > 0 ? options.aspect : 16 / 9;
    const positions = {};
    const arranged = [];
    const fresh = [];
    /** The saved cards of every arranged zone, as boxes. */
    const savedBoxes = new Map();

    for (const zone of zones) {
        const fixed = zone.cards.filter(card => !card.floating && isPoint(saved[card.id]));
        if (fixed.length === 0) {
            if (zone.cards.length > 0) {
                fresh.push(zone);
            }
            continue;
        }
        arranged.push(zone.id);
        for (const card of fixed) {
            positions[card.id] = { x: saved[card.id][0], y: saved[card.id][1] };
        }
        savedBoxes.set(zone.id, fixed.map(card => ({ ...positions[card.id], w: CARD_WIDTH, h: card.h })));
    }

    // Cards without a saved position join the saved cards of their zone: no saved card is covered or
    // moved, and the zone does not grow into another arranged zone as long as there is another place.
    const frames = new Map([...savedBoxes].map(([zoneId, boxes]) => [zoneId, frameAround(bounds(boxes))]));
    const placed = [...savedBoxes.values()].flat();
    let arrangedBottom = null;
    for (const zone of zones) {
        const boxes = savedBoxes.get(zone.id);
        if (!boxes) {
            continue;
        }
        let box = bounds(boxes);
        const rest = zone.cards.filter(card => !positions[card.id]);
        if (rest.length > 0) {
            const saved = box;
            const before = frames.get(zone.id);
            const others = [...frames].filter(([zoneId]) => zoneId !== zone.id).map(([, frame]) => frame);
            box = placeRest(rest, saved, placed, others, (block) => {
                const grown = frameAround(bounds([saved, block]));
                return others.every(other => crowding(grown, other, ZONE_GAP) <= crowding(before, other, ZONE_GAP));
            }, positions);
            frames.set(zone.id, frameAround(box));
        }
        arrangedBottom = Math.max(arrangedBottom ?? -Infinity, box.y + box.h + ZONE_PADDING);
    }

    if (fresh.length > 0) {
        const { columns, block } = automaticArrangement(fresh, aspect);
        // Zones without any saved card go below everything that was arranged by hand.
        const top = arrangedBottom === null ? 0 : snapUp(arrangedBottom + ZONE_GAP);
        const left = arrangedBottom === null
            ? 0
            : Math.min(...Object.values(positions).map(position => position.x)) - ZONE_PADDING;
        fresh.forEach((zone, index) => {
            const place = block.places[index];
            placeCards(
                zone.cards,
                left + place.x + ZONE_PADDING,
                top + place.y + ZONE_HEADER + ZONE_PADDING,
                columns[index],
                positions,
            );
        });
    }

    return { positions, arranged };
}

/**
 * The frame of every zone that has cards: the bounding box of its cards plus
 * header and padding.
 *
 * @param {{id: string, cards: {id: string, h: number}[]}[]} zones
 * @param {Object<string, {x: number, y: number}>} positions
 * @returns {Object<string, {x: number, y: number, w: number, h: number}>}
 */
export function zoneFrames(zones, positions) {
    const frames = {};
    for (const zone of zones) {
        const boxes = zone.cards
            .filter(card => positions[card.id])
            .map(card => ({ ...positions[card.id], w: CARD_WIDTH, h: card.h }));
        const box = bounds(boxes);
        if (box !== null) {
            frames[zone.id] = frameAround(box);
        }
    }
    return frames;
}

// ---------------------------------------------------------------------------
// Moving
// ---------------------------------------------------------------------------

/**
 * What limits a card: the boxes of all other cards, and the rule for the frame
 * of its zone. The frame grows and shrinks with the card and must not come
 * closer to another zone than ZONE_GAP. Frames that are already too close
 * (after records were added, for example) do not lock the card: it may move
 * as long as it does not make things worse.
 */
function cardRules(cardId, zones, positions) {
    const own = zones.find(zone => zone.cards.some(card => card.id === cardId));
    const card = own?.cards.find(candidate => candidate.id === cardId);
    if (!card || !positions[cardId]) {
        return null;
    }
    const boxOf = (candidate, at = positions[candidate.id]) => ({ x: at.x, y: at.y, w: CARD_WIDTH, h: candidate.h });
    const others = zones
        .flatMap(zone => zone.cards)
        .filter(candidate => candidate.id !== cardId && positions[candidate.id])
        .map(candidate => boxOf(candidate));
    const mates = own.cards
        .filter(candidate => candidate.id !== cardId && positions[candidate.id])
        .map(candidate => boxOf(candidate));
    const otherFrames = Object.entries(zoneFrames(zones, positions))
        .filter(([zoneId]) => zoneId !== own.id)
        .map(([, frame]) => frame);
    const ownFrame = box => frameAround(bounds([...mates, box]));
    const before = ownFrame(boxOf(card));
    return {
        card,
        others,
        fits: box => {
            const frame = ownFrame(box);
            return otherFrames.every(other => crowding(frame, other, ZONE_GAP) <= crowding(before, other, ZONE_GAP));
        },
    };
}

/**
 * Where a card may be put when the user wants it at `wanted`.
 *
 * The card keeps CARD_GAP to every other card, and the frame of its zone does
 * not come closer to another zone than ZONE_GAP (see `cardRules()`).
 *
 * @returns {{x: number, y: number}|null} null when there is no free place nearby.
 */
export function placeCard(cardId, wanted, zones, positions) {
    const rules = cardRules(cardId, zones, positions);
    if (rules === null) {
        return null;
    }
    const spot = freeSpot(
        { x: snap(wanted.x), y: snap(wanted.y), w: CARD_WIDTH, h: rules.card.h },
        rules.others,
        CARD_GAP,
        rules.fits,
    );
    return spot === null ? null : { x: spot.x, y: spot.y };
}

/**
 * How far a whole zone may be moved when the user wants to move it by `delta`.
 * The zone keeps ZONE_GAP to every other zone.
 *
 * @returns {{dx: number, dy: number}|null} null when there is no free place nearby.
 */
export function placeZone(zoneId, delta, zones, positions) {
    const frames = zoneFrames(zones, positions);
    const frame = frames[zoneId];
    if (!frame) {
        return null;
    }
    const others = Object.entries(frames)
        .filter(([otherId]) => otherId !== zoneId)
        .map(([, other]) => other);
    const dx = snap(delta.dx);
    const dy = snap(delta.dy);
    const spot = freeSpot({ ...frame, x: frame.x + dx, y: frame.y + dy }, others, ZONE_GAP);
    return spot === null ? null : { dx: spot.x - frame.x, dy: spot.y - frame.y };
}

/** The distances to try for a keyboard step: the step itself, then further on in grid steps. */
function* reaches(step, reach) {
    const length = Math.hypot(step.dx, step.dy);
    if (length === 0) {
        return;
    }
    for (let distance = length; distance <= reach; distance += GRID) {
        yield { dx: (step.dx / length) * distance, dy: (step.dy / length) * distance };
    }
}

/**
 * Where a card ends up when it is moved by `step` with the keyboard.
 *
 * `placeCard()` answers with the nearest free place, which for a small step
 * against a neighbour is the place the card came from. A keyboard step is
 * therefore strict about its direction: when the place is taken, the card
 * carries on in the same direction to the next free one, so it can pass its
 * neighbours without a pointer.
 *
 * @param {{dx: number, dy: number}} step
 * @returns {{x: number, y: number}|null} null when no place is free within `reach`.
 */
export function stepCard(cardId, step, zones, positions, reach = 2400) {
    const rules = cardRules(cardId, zones, positions);
    if (rules === null) {
        return null;
    }
    const from = positions[cardId];
    for (const offset of reaches(step, reach)) {
        const box = { x: snap(from.x + offset.dx), y: snap(from.y + offset.dy), w: CARD_WIDTH, h: rules.card.h };
        if (rules.others.every(other => apart(box, other, CARD_GAP)) && rules.fits(box)) {
            return { x: box.x, y: box.y };
        }
    }
    return null;
}

/**
 * How far a zone moves when it is moved by `step` with the keyboard: like
 * `stepCard()`, past the zones in its way.
 *
 * @param {{dx: number, dy: number}} step
 * @returns {{dx: number, dy: number}|null} null when no place is free within `reach`.
 */
export function stepZone(zoneId, step, zones, positions, reach = 4800) {
    const frames = zoneFrames(zones, positions);
    const frame = frames[zoneId];
    if (!frame) {
        return null;
    }
    const others = Object.entries(frames)
        .filter(([otherId]) => otherId !== zoneId)
        .map(([, other]) => other);
    for (const offset of reaches(step, reach)) {
        const dx = snap(offset.dx);
        const dy = snap(offset.dy);
        const moved = { ...frame, x: frame.x + dx, y: frame.y + dy };
        if (others.every(other => apart(moved, other, ZONE_GAP))) {
            return { dx, dy };
        }
    }
    return null;
}

// ---------------------------------------------------------------------------
// View
// ---------------------------------------------------------------------------

export const clampZoom = zoom => Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, zoom));

/** 'full', 'compact' or 'overview' for a zoom factor. */
export function detailLevel(zoom) {
    if (zoom >= DETAIL_FULL) {
        return 'full';
    }
    return zoom >= DETAIL_COMPACT ? 'compact' : 'overview';
}

/**
 * The parts of a zone header that are left out because the header is short
 * of room. The title comes first; the parts follow in the order given, as far
 * as they fit beside it, and from the first one that does not fit the rest
 * is left out too.
 *
 * `reserved` is the room of what must never be left out: the Move button of
 * Arrange mode, the only way to move a zone without dragging. It is taken
 * before the title, and a title that is too long for the rest is cut.
 *
 * @param {number} width The room of the header between its paddings.
 * @param {number} title The width of the title in full, with its icon.
 * @param {Array<[string, number, number]>} parts Name, width and the gap before it. A part of width 0 is not there.
 * @param {number} [reserved]
 * @returns {string[]} The names of the parts to hide.
 */
export function headerOverflow(width, title, parts, reserved = 0) {
    const hidden = [];
    let room = width - title - reserved;
    for (const [name, size, gap] of parts) {
        if (size === 0) {
            continue;
        }
        if (hidden.length === 0 && room >= size + gap) {
            room -= size + gap;
        } else {
            hidden.push(name);
        }
    }
    return hidden;
}

/**
 * The zoom and scroll position that show `content` in a viewport.
 *
 * @param {{x: number, y: number, w: number, h: number}} content World box to show.
 * @param {{width: number, height: number}} viewport Size of the scroll container.
 * @param {{x: number, y: number}} origin World position of the surface's top-left corner.
 * @param {{minZoom?: number, maxZoom?: number, padding?: number}} options
 * @returns {{zoom: number, scrollLeft: number, scrollTop: number}}
 */
export function fitView(content, viewport, origin, options = {}) {
    const padding = options.padding ?? 32;
    const minZoom = options.minZoom ?? MIN_ZOOM;
    const maxZoom = options.maxZoom ?? 1;
    const whole = Math.min(
        (viewport.width - padding * 2) / Math.max(1, content.w),
        (viewport.height - padding * 2) / Math.max(1, content.h),
    );
    const zoom = Math.min(maxZoom, Math.max(minZoom, whole));
    // Content that fits is centred; content that does not fit starts at its top-left corner.
    const offset = (available, size) => (size * zoom <= available - padding * 2 ? (available - size * zoom) / 2 : padding);
    return {
        zoom,
        scrollLeft: Math.max(0, (content.x - origin.x) * zoom - offset(viewport.width, content.w)),
        scrollTop: Math.max(0, (content.y - origin.y) * zoom - offset(viewport.height, content.h)),
    };
}

/**
 * The free space before the world when it is smaller than the viewport at
 * this zoom: a small canvas sits in the middle of the surface instead of in
 * its top-left corner.
 *
 * @param {{w: number, h: number}} world
 * @param {{width: number, height: number}} viewport Size of the scroll container.
 * @returns {{x: number, y: number}}
 */
export function centring(world, zoom, viewport) {
    return {
        x: Math.max(0, (viewport.width - world.w * zoom) / 2),
        y: Math.max(0, (viewport.height - world.h * zoom) / 2),
    };
}

/**
 * The scroll position that keeps the point under the pointer in place when
 * the zoom changes.
 *
 * @param {{zoom: number, scrollLeft: number, scrollTop: number}} view Current view.
 * @param {number} zoom New zoom factor (already clamped).
 * @param {{x: number, y: number}} point Pointer position inside the viewport.
 * @param {{w: number, h: number}} [world] With `viewport`: takes the centring of a small world into account.
 * @param {{width: number, height: number}} [viewport]
 */
export function zoomAt(view, zoom, point, world = null, viewport = null) {
    const ratio = zoom / view.zoom;
    const none = { x: 0, y: 0 };
    const before = world && viewport ? centring(world, view.zoom, viewport) : none;
    const after = world && viewport ? centring(world, zoom, viewport) : none;
    return {
        zoom,
        scrollLeft: Math.max(0, (view.scrollLeft + point.x - before.x) * ratio + after.x - point.x),
        scrollTop: Math.max(0, (view.scrollTop + point.y - before.y) * ratio + after.y - point.y),
    };
}

/**
 * The world box that holds everything, with a margin, and at least as large
 * as the viewport at the smallest zoom so the surface never collapses.
 */
export function worldBox(boxes) {
    const content = bounds(boxes) ?? { x: 0, y: 0, w: 0, h: 0 };
    return {
        x: content.x - WORLD_MARGIN,
        y: content.y - WORLD_MARGIN,
        w: content.w + WORLD_MARGIN * 2,
        h: content.h + WORLD_MARGIN * 2,
    };
}

// ---------------------------------------------------------------------------
// Relations
// ---------------------------------------------------------------------------

/**
 * A curve between two cards. It leaves and enters at the sides when the
 * cards are next to each other, and at top and bottom when they are stacked.
 *
 * @returns {{d: string, from: {x: number, y: number}, to: {x: number, y: number}}}
 */
export function linkPath(a, b) {
    let from;
    let to;
    let horizontal = true;
    if (b.x >= a.x + a.w) {
        from = { x: a.x + a.w, y: a.y + a.h / 2 };
        to = { x: b.x, y: b.y + b.h / 2 };
    } else if (b.x + b.w <= a.x) {
        from = { x: a.x, y: a.y + a.h / 2 };
        to = { x: b.x + b.w, y: b.y + b.h / 2 };
    } else if (b.y + b.h / 2 >= a.y + a.h / 2) {
        horizontal = false;
        from = { x: a.x + a.w / 2, y: a.y + a.h };
        to = { x: b.x + b.w / 2, y: b.y };
    } else {
        horizontal = false;
        from = { x: a.x + a.w / 2, y: a.y };
        to = { x: b.x + b.w / 2, y: b.y + b.h };
    }
    const round = value => Math.round(value * 10) / 10;
    let c1;
    let c2;
    if (horizontal) {
        const reach = Math.max(40, Math.abs(to.x - from.x) / 2) * Math.sign(to.x - from.x || 1);
        c1 = { x: from.x + reach, y: from.y };
        c2 = { x: to.x - reach, y: to.y };
    } else {
        const reach = Math.max(40, Math.abs(to.y - from.y) / 2) * Math.sign(to.y - from.y || 1);
        c1 = { x: from.x, y: from.y + reach };
        c2 = { x: to.x, y: to.y - reach };
    }
    return {
        d: `M ${round(from.x)} ${round(from.y)} C ${round(c1.x)} ${round(c1.y)}, ${round(c2.x)} ${round(c2.y)}, ${round(to.x)} ${round(to.y)}`,
        from,
        to,
    };
}
