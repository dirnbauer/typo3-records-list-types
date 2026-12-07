import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    CARD_GAP,
    CARD_WIDTH,
    GRID,
    MAX_ZOOM,
    MIN_ZOOM,
    ZONE_GAP,
    ZONE_HEADER,
    ZONE_PADDING,
    apart,
    bounds,
    centring,
    clampZoom,
    detailLevel,
    fitView,
    frameAround,
    freeSpot,
    headerOverflow,
    layout,
    linkPath,
    placeCard,
    placeZone,
    snap,
    snapDown,
    snapUp,
    stepCard,
    stepZone,
    worldBox,
    zoneFrames,
    zoomAt,
} from '../../Resources/Public/JavaScript/canvas/layout.js';

const card = (id, h = 120, extra = {}) => ({ id, h, ...extra });
const zone = (id, count, h = 120) => ({ id, cards: Array.from({ length: count }, (_, index) => card(`${id}:${index + 1}`, h)) });
const boxOf = (zones, positions, id) => {
    const found = zones.flatMap(z => z.cards).find(c => c.id === id);
    return { ...positions[id], w: CARD_WIDTH, h: found.h };
};
const allBoxes = (zones, positions) => zones.flatMap(z => z.cards).map(c => ({ id: c.id, ...positions[c.id], w: CARD_WIDTH, h: c.h }));

function assertNoOverlap(zones, positions) {
    const boxes = allBoxes(zones, positions);
    for (let i = 0; i < boxes.length; i++) {
        for (let j = i + 1; j < boxes.length; j++) {
            assert.ok(apart(boxes[i], boxes[j], CARD_GAP), `${boxes[i].id} and ${boxes[j].id} are closer than the card gap`);
        }
    }
}

function assertZonesApart(zones, positions) {
    const frames = Object.entries(zoneFrames(zones, positions));
    for (let i = 0; i < frames.length; i++) {
        for (let j = i + 1; j < frames.length; j++) {
            assert.ok(apart(frames[i][1], frames[j][1], ZONE_GAP), `zones ${frames[i][0]} and ${frames[j][0]} are closer than the zone gap`);
        }
    }
}

describe('boxes', () => {
    it('treats boxes as apart only when the gap is kept', () => {
        const a = { x: 0, y: 0, w: 100, h: 100 };
        assert.equal(apart(a, { x: 116, y: 0, w: 100, h: 100 }, 16), true);
        assert.equal(apart(a, { x: 115, y: 0, w: 100, h: 100 }, 16), false);
        assert.equal(apart(a, { x: 0, y: 116, w: 100, h: 100 }, 16), true);
        assert.equal(apart(a, { x: 50, y: 50, w: 100, h: 100 }, 0), false);
    });

    it('computes bounds and the zone frame around them', () => {
        const box = bounds([{ x: 10, y: 20, w: 100, h: 50 }, { x: 200, y: 0, w: 80, h: 300 }]);
        assert.deepEqual(box, { x: 10, y: 0, w: 270, h: 300 });
        assert.deepEqual(frameAround(box), {
            x: 10 - ZONE_PADDING,
            y: 0 - ZONE_HEADER - ZONE_PADDING,
            w: 270 + ZONE_PADDING * 2,
            h: 300 + ZONE_HEADER + ZONE_PADDING * 2,
        });
        assert.equal(bounds([]), null);
    });

    it('snaps to the grid', () => {
        assert.equal(snap(11), 8);
        assert.equal(snap(12), 16);
        assert.equal(snap(-5), -8);
    });

    it('snaps up and down without leaving a grid line', () => {
        assert.equal(snapUp(16), 16);
        assert.equal(snapUp(17), 24);
        assert.equal(snapUp(-17), -16);
        assert.equal(snapDown(16), 16);
        assert.equal(snapDown(23), 16);
        assert.equal(snapDown(-17), -24);
    });
});

describe('freeSpot', () => {
    const obstacle = { x: 0, y: 0, w: CARD_WIDTH, h: 120 };

    it('keeps a box that is already free', () => {
        const box = { x: 400, y: 0, w: CARD_WIDTH, h: 120 };
        assert.deepEqual(freeSpot(box, [obstacle]), box);
    });

    it('moves a box to the nearest free place on the grid', () => {
        const spot = freeSpot({ x: 248, y: 8, w: CARD_WIDTH, h: 120 }, [obstacle]);
        assert.ok(spot);
        assert.ok(apart(spot, obstacle, CARD_GAP));
        assert.equal(spot.x % GRID, 0);
        assert.equal(spot.y % GRID, 0);
        // Pushing right by 48 px is nearer than pushing down by 128 px.
        assert.deepEqual({ x: spot.x, y: spot.y }, { x: CARD_WIDTH + CARD_GAP, y: 8 });
    });

    it('keeps the gap to obstacles whose size is not on the grid', () => {
        const odd = { x: 3, y: 5, w: 277, h: 131 };
        const spot = freeSpot({ x: 20, y: 100, w: CARD_WIDTH, h: 90 }, [odd]);
        assert.ok(spot);
        assert.ok(apart(spot, odd, CARD_GAP));
    });

    it('returns null when the extra rule rejects every candidate', () => {
        assert.equal(freeSpot({ x: 10, y: 10, w: CARD_WIDTH, h: 120 }, [obstacle], CARD_GAP, () => false), null);
    });

    it('finds the same distance as an exhaustive search among many obstacles', () => {
        // A 6 x 6 block of cards with a deterministic scatter; the box is dropped into the middle of it.
        const obstacles = [];
        for (let row = 0; row < 6; row++) {
            for (let column = 0; column < 6; column++) {
                obstacles.push({
                    x: column * 296 + ((row * 37 + column * 11) % 5) * 8,
                    y: row * 152 + ((row * 13 + column * 29) % 4) * 8,
                    w: CARD_WIDTH,
                    h: 96 + ((row + column) % 3) * 16,
                });
            }
        }
        const up = value => Math.ceil(value / GRID) * GRID;
        const down = value => Math.floor(value / GRID) * GRID;
        const exhaustive = box => {
            const xs = [box.x, ...obstacles.flatMap(o => [down(o.x - box.w - CARD_GAP), up(o.x + o.w + CARD_GAP)])];
            const ys = [box.y, ...obstacles.flatMap(o => [down(o.y - box.h - CARD_GAP), up(o.y + o.h + CARD_GAP)])];
            let best = Infinity;
            for (const x of xs) {
                for (const y of ys) {
                    if (obstacles.every(o => apart({ ...box, x, y }, o, CARD_GAP))) {
                        best = Math.min(best, Math.hypot(x - box.x, y - box.y));
                    }
                }
            }
            return best;
        };
        for (const [x, y] of [[700, 400], [8, 8], [1500, 760], [433, 291], [-200, 300]]) {
            const box = { x, y, w: CARD_WIDTH, h: 120 };
            const spot = freeSpot(box, obstacles);
            assert.ok(spot, `a free place exists for ${x}, ${y}`);
            assert.ok(obstacles.every(o => apart(spot, o, CARD_GAP)));
            assert.equal(Math.hypot(spot.x - x, spot.y - y), exhaustive(box));
        }
    });
});

describe('automatic layout', () => {
    it('is deterministic and leaves no overlaps', () => {
        const zones = [zone('news', 20), zone('category', 7, 90), zone('tag', 3, 70), zone('author', 1)];
        const first = layout(zones, {}, { aspect: 1.6 });
        const second = layout(zones, {}, { aspect: 1.6 });
        assert.deepEqual(first.positions, second.positions);
        assert.deepEqual(first.arranged, []);
        assert.equal(Object.keys(first.positions).length, 31);
        assertNoOverlap(zones, first.positions);
        assertZonesApart(zones, first.positions);
    });

    it('keeps list order as reading order inside a zone', () => {
        const zones = [zone('news', 6)];
        const { positions } = layout(zones, {}, { aspect: 2 });
        // Six cards in a view twice as wide as high: three columns, two rows.
        assert.equal(positions['news:1'].y, positions['news:2'].y);
        assert.equal(positions['news:2'].y, positions['news:3'].y);
        assert.ok(positions['news:1'].x < positions['news:2'].x && positions['news:2'].x < positions['news:3'].x);
        assert.ok(positions['news:4'].y > positions['news:1'].y);
        assert.equal(positions['news:4'].x, positions['news:1'].x);
    });

    it('keeps the rows of equal cards full', () => {
        // Ten cards of one height can be 10, 5 or 4 wide (4 + 4 + 2), never 9 with a single card in the second
        // row or 7 with three: a count that leaves the same number of rows is only wider, never better.
        const zones = [zone('news', 10)];
        for (const aspect of [0.3, 0.8, 1.2, 16 / 9, 2.5, 4, 8, 20]) {
            const { positions } = layout(zones, {}, { aspect });
            const columns = new Set(Object.values(positions).map(position => position.x)).size;
            assert.ok([10, 5, 4].includes(columns), `${columns} columns at ${aspect}`);
        }
    });

    it('tries every column count when cards differ in height', () => {
        // 36 cards of 112 px, of which the 8th, 9th, 22nd and 25th are 320 px high. In six columns the high
        // cards stand in three different rows (frame 1808 x 1472), in seven columns in two (2104 x 1264),
        // which fits a 16:9 view at a larger zoom. Seven leaves one card for a last row.
        const cards = Array.from({ length: 36 }, (_, index) => card(`news:${index + 1}`, [7, 8, 21, 24].includes(index) ? 320 : 112));
        const zones = [{ id: 'news', cards }];
        const { positions } = layout(zones, {}, { aspect: 16 / 9 });
        const frame = zoneFrames(zones, positions).news;
        assert.equal(new Set(Object.values(positions).map(position => position.x)).size, 7);
        assert.deepEqual({ w: frame.w, h: frame.h }, { w: 2104, h: 1264 });
        assertNoOverlap(zones, positions);
    });

    it('shapes a large table like the view instead of a strip', () => {
        const zones = [zone('news', 100)];
        const columns = aspect => new Set(Object.values(layout(zones, {}, { aspect }).positions).map(position => position.x)).size;
        // A hundred cards of 280 x 120 px. In a landscape view they are ten wide and ten high ...
        assert.equal(columns(1.9), 10);
        // ... in a portrait view fewer columns and more rows ...
        assert.equal(columns(0.7), 6);
        // ... and in a very wide view more columns than rows.
        assert.equal(columns(4), 15);
    });

    it('shows a large table at a larger zoom than four columns would', () => {
        const zones = [zone('news', 100)];
        const viewport = { width: 1200, height: 630 };
        const frame = zoneFrames(zones, layout(zones, {}, { aspect: viewport.width / viewport.height }).positions).news;
        // Four columns and 25 rows would be 1216 x 3480 px: 16 % to see all of it. The layout needs no less than the smallest zoom.
        const strip = { x: 0, y: 0, w: 1216, h: 3480 };
        const whole = box => fitView(box, viewport, worldBox([box]), { minZoom: 0.01 }).zoom;
        assert.ok(whole(strip) < MIN_ZOOM);
        assert.ok(whole(frame) > MIN_ZOOM, `the whole table fits at ${whole(frame)}`);
        assert.ok(frame.w > frame.h, 'a landscape view gets a landscape zone');
    });

    it('keeps small tables compact blocks', () => {
        const columns = (count, aspect = 1.9) => {
            const zones = [zone('news', count)];
            return new Set(Object.values(layout(zones, {}, { aspect }).positions).map(position => position.x)).size;
        };
        assert.deepEqual([1, 2, 3, 4, 6, 9, 10, 16, 20].map(count => columns(count)), [1, 2, 2, 2, 3, 3, 4, 4, 4]);
        // Never narrower than as many columns as rows (four at most), however high the view is:
        // the header of a zone needs the width for its title.
        assert.deepEqual([3, 9, 16, 40].map(count => columns(count, 0.2)), [2, 3, 4, 4]);
    });

    it('lets a row be as high as its highest card', () => {
        const zones = [{ id: 'news', cards: [card('a', 100), card('b', 300), card('c', 100), card('d', 100)] }];
        const { positions } = layout(zones);
        // Four cards: two columns. The second row starts below the 300 px card.
        assert.equal(positions.c.y, positions.a.y + 300 + CARD_GAP);
        assert.equal(positions.d.y, positions.c.y);
    });

    it('wraps zones into rows that follow the aspect ratio of the viewport', () => {
        const zones = Array.from({ length: 6 }, (_, index) => zone(`t${index}`, 4));
        const arrangement = (aspect) => {
            const { positions } = layout(zones, {}, { aspect });
            return {
                rows: new Set(Object.values(zoneFrames(zones, positions)).map(frame => frame.y)).size,
                columns: new Set(zones[0].cards.map(card => positions[card.id].x)).size,
            };
        };
        // Six zones of four cards. As 2 x 2 blocks of 624 x 352 px, one row is 11.3 : 1 and two rows of three are 2.6 : 1.
        assert.deepEqual(arrangement(12), { rows: 1, columns: 2 });
        assert.deepEqual(arrangement(2.5), { rows: 2, columns: 2 });
        // A narrow, high view: one zone per row. The zones stay 2 x 2 blocks.
        assert.deepEqual(arrangement(0.3), { rows: 6, columns: 2 });
    });

    it('shapes zones for their share of the view when that shows more', () => {
        // Two tables of twenty cards. As 4 x 5 blocks they would be a ribbon side by side (2480 x 760 px) or a
        // tower one above the other. Each is given half the height of the view instead: seven columns, stacked.
        const zones = [zone('news', 20), zone('category', 20)];
        const { positions } = layout(zones, {}, { aspect: 1.9 });
        const frames = zoneFrames(zones, positions);
        assert.equal(frames.news.x, frames.category.x);
        assert.ok(frames.category.y >= frames.news.y + frames.news.h + ZONE_GAP);
        assert.equal(new Set(zones[0].cards.map(card => positions[card.id].x)).size, 7);
        const whole = bounds(Object.values(frames));
        assert.ok(Math.max(whole.w / 1.9, whole.h) < Math.max(2480 / 1.9, 760), 'it fits the view at a larger zoom than the ribbon');
        assertNoOverlap(zones, positions);
        assertZonesApart(zones, positions);
    });

    it('skips zones without cards', () => {
        const zones = [zone('news', 2), { id: 'empty', cards: [] }];
        const { positions } = layout(zones);
        assert.deepEqual(Object.keys(zoneFrames(zones, positions)), ['news']);
    });

    it('puts a placeholder into a row of its own below the records', () => {
        // Ten records fill 4 + 4 + 2 places; the "more" card does not take the free third place.
        const zones = [{ id: 'news', cards: [...zone('news', 10).cards, card('more:news', 56, { floating: true })] }];
        const { positions } = layout(zones, {}, { aspect: 16 / 9 });
        assert.equal(positions['more:news'].x, positions['news:1'].x);
        assert.equal(positions['more:news'].y, positions['news:9'].y + 120 + CARD_GAP);
        assertNoOverlap(zones, positions);
    });

    it('gives a zone that holds only a placeholder a frame', () => {
        const zones = [zone('news', 2), { id: 'tag', cards: [card('empty:tag', 160, { floating: true })] }];
        const { positions } = layout(zones);
        const frames = zoneFrames(zones, positions);
        assert.deepEqual(Object.keys(frames), ['news', 'tag']);
        assert.equal(frames.tag.w, CARD_WIDTH + ZONE_PADDING * 2);
        assertZonesApart(zones, positions);
    });
});

describe('layout with saved positions', () => {
    const zones = [zone('news', 4), zone('category', 3)];

    it('never changes a saved position', () => {
        const saved = { 'news:1': [1000, 504], 'news:3': [403, -96] };
        const { positions, arranged } = layout(zones, saved);
        assert.deepEqual(positions['news:1'], { x: 1000, y: 504 });
        assert.deepEqual(positions['news:3'], { x: 403, y: -96 });
        assert.deepEqual(arranged, ['news']);
    });

    it('puts cards without a saved position below the saved cards of their zone', () => {
        const saved = { 'news:1': [0, 0], 'news:2': [600, 40] };
        const { positions } = layout(zones, saved);
        const savedBottom = Math.max(0 + 120, 40 + 120);
        for (const id of ['news:3', 'news:4']) {
            assert.ok(positions[id].y >= savedBottom + CARD_GAP, `${id} must start below every saved card`);
            assert.ok(positions[id].x >= 0, `${id} starts at the left edge of the saved cards`);
        }
        assertNoOverlap([zones[0]], positions);
    });

    it('puts zones without any saved card below everything that was arranged', () => {
        const saved = { 'news:1': [0, 0], 'news:2': [296, 0], 'news:3': [0, 136], 'news:4': [296, 136] };
        const { positions } = layout(zones, saved);
        const frames = zoneFrames(zones, positions);
        assert.ok(frames.category.y >= frames.news.y + frames.news.h + ZONE_GAP);
        assertZonesApart(zones, positions);
    });

    it('ignores saved positions of cards that are not on the canvas and malformed entries', () => {
        const saved = { 'gone:9': [5, 5], 'news:1': ['a', 2], 'news:2': [1], 'news:3': null };
        const { positions, arranged } = layout(zones, saved);
        assert.deepEqual(arranged, []);
        assert.equal(positions['gone:9'], undefined);
        assertNoOverlap(zones, positions);
    });

    it('never applies a saved position to a floating placeholder card', () => {
        const withMore = [{ id: 'news', cards: [card('news:1'), card('more:news', 60, { floating: true })] }];
        const { positions } = layout(withMore, { 'news:1': [80, 80], 'more:news': [900, 900] });
        assert.notDeepEqual(positions['more:news'], { x: 900, y: 900 });
        assert.ok(positions['more:news'].y >= 80 + 120 + CARD_GAP);
    });

    it('keeps everything in place when the automatic layout is saved as it is', () => {
        // The first move on a canvas saves every record card. Nothing may jump on the next load.
        const withMore = [
            { id: 'news', cards: [...zone('news', 6).cards, card('more:news', 56, { floating: true })] },
            zone('category', 3, 96),
        ];
        const automatic = layout(withMore, {}, { aspect: 1.6 }).positions;
        const saved = Object.fromEntries(
            withMore.flatMap(z => z.cards).filter(c => !c.floating).map(c => [c.id, [automatic[c.id].x, automatic[c.id].y]]),
        );
        const { positions, arranged } = layout(withMore, saved, { aspect: 0.5 });
        assert.deepEqual(positions, automatic);
        assert.deepEqual(arranged, ['news', 'category']);
    });

    it('does not let new cards grow a zone into the arranged zone below it', () => {
        // Two arranged zones, one above the other with exactly the zone gap between their frames.
        const lowerTop = 120 + ZONE_PADDING + ZONE_GAP + ZONE_HEADER + ZONE_PADDING;
        const stacked = [zone('news', 3), zone('category', 2)];
        const saved = {
            'news:1': [0, 0],
            'news:2': [296, 0],
            'category:1': [0, lowerTop],
            'category:2': [296, lowerTop],
        };
        const { positions } = layout(stacked, saved);
        for (const [id, point] of Object.entries(saved)) {
            assert.deepEqual(positions[id], { x: point[0], y: point[1] }, `${id} is saved and must not move`);
        }
        assertNoOverlap(stacked, positions);
        assertZonesApart(stacked, positions);
        // Below is taken, so the new card sits beside the saved cards of its zone.
        assert.deepEqual(positions['news:3'], { x: 592, y: 0 });
    });

    it('puts a new card into the free place inside its zone when every side is taken', () => {
        // Two saved cards with room for exactly one card between them, and an arranged zone the zone gap
        // away on each of the four sides: below, right, left and above would all grow into a neighbour.
        const hemmed = [zone('news', 3), zone('a', 1), zone('b', 1), zone('c', 1), zone('d', 1)];
        const saved = {
            'news:1': [0, 0],
            'news:2': [0, 272],
            'a:1': [0, -264],
            'b:1': [0, 536],
            'c:1': [-376, 0],
            'd:1': [376, 0],
        };
        const { positions } = layout(hemmed, saved);
        for (const [id, point] of Object.entries(saved)) {
            assert.deepEqual(positions[id], { x: point[0], y: point[1] }, `${id} is saved and must not move`);
        }
        assert.deepEqual(positions['news:3'], { x: 0, y: 136 });
        assertNoOverlap(hemmed, positions);
        assertZonesApart(hemmed, positions);
    });

    it('never puts a new card on another card, also when its zone has no room at all', () => {
        // The neighbour below already reaches into the zone: its card lies where "below" would be.
        const crowded = [zone('news', 2), zone('b', 1)];
        const saved = { 'news:1': [0, 0], 'b:1': [0, 160] };
        const { positions } = layout(crowded, saved);
        assert.deepEqual(positions['news:1'], { x: 0, y: 0 });
        assert.deepEqual(positions['b:1'], { x: 0, y: 160 });
        assertNoOverlap(crowded, positions);
    });

    it('keeps a new card outside the other zones when its zone is hemmed in on every side', () => {
        const side = 1000;
        const hemmed = [zone('news', 2), zone('a', 1), zone('b', 1), zone('c', 1), zone('d', 1)];
        const saved = {
            'news:1': [0, 0],
            'a:1': [0, -side],
            'b:1': [0, side],
            'c:1': [-side, 0],
            'd:1': [side, 0],
        };
        // Neighbours that are far away leave every side free: below wins.
        assert.deepEqual(layout(hemmed, saved).positions['news:2'], { x: 0, y: 136 });
        // Neighbours on all four sides that are too close for another card, and no free place between the
        // saved cards: wherever the card goes, the frame of its zone reaches into a neighbour.
        const near = 120 + ZONE_PADDING + ZONE_GAP + ZONE_HEADER + ZONE_PADDING;
        const tight = { ...saved, 'a:1': [0, -near], 'b:1': [0, near], 'c:1': [-376, 0], 'd:1': [376, 0] };
        const { positions } = layout(hemmed, tight);
        for (const [id, point] of Object.entries(tight)) {
            assert.deepEqual(positions[id], { x: point[0], y: point[1] }, `${id} is saved and must not move`);
        }
        // It keeps its distance to every card ...
        assertNoOverlap(hemmed, positions);
        // ... and lies in none of the neighbours' frames.
        const added = boxOf(hemmed, positions, 'news:2');
        for (const [id, frame] of Object.entries(zoneFrames(hemmed.slice(1), positions))) {
            assert.ok(apart(added, frame, CARD_GAP), `the new card keeps out of zone ${id}`);
        }
    });
});

describe('moving a card', () => {
    const zones = [zone('news', 4), zone('category', 2)];
    const { positions } = layout(zones);

    it('accepts a free place and snaps it to the grid', () => {
        const spot = placeCard('news:1', { x: -613, y: -207 }, zones, positions);
        assert.deepEqual(spot, { x: -616, y: -208 });
    });

    it('does not drop a card onto another card', () => {
        const target = positions['news:2'];
        const spot = placeCard('news:1', { x: target.x + 10, y: target.y + 10 }, zones, positions);
        assert.ok(spot);
        const moved = { ...positions, 'news:1': spot };
        assertNoOverlap(zones, moved);
    });

    it('does not let the zone frame of the card run into another zone', () => {
        const other = zoneFrames(zones, positions).category;
        const spot = placeCard('news:1', { x: other.x + 40, y: other.y + 80 }, zones, positions);
        if (spot !== null) {
            assertZonesApart(zones, { ...positions, 'news:1': spot });
        }
    });

    it('lets a card move when zones are already too close, as long as it gets no worse', () => {
        const tight = {
            'news:1': { x: 0, y: 0 },
            'category:1': { x: CARD_WIDTH + 2 * ZONE_PADDING, y: 0 },
        };
        const small = [zone('news', 1), zone('category', 1)];
        // The two frames touch although they should be 48 px apart. Moving away is allowed ...
        assert.deepEqual(placeCard('news:1', { x: -400, y: 0 }, small, tight), { x: -400, y: 0 });
        // ... moving closer is not: the card ends up somewhere else, or nowhere.
        assert.notDeepEqual(placeCard('news:1', { x: 40, y: 0 }, small, tight), { x: 40, y: 0 });
    });

    it('returns null for an unknown card', () => {
        assert.equal(placeCard('nope:1', { x: 0, y: 0 }, zones, positions), null);
    });
});

describe('moving a zone', () => {
    const zones = [zone('news', 4), zone('category', 2)];
    const { positions } = layout(zones);

    it('moves by the snapped distance when the place is free', () => {
        assert.deepEqual(placeZone('news', { dx: -1003, dy: 61 }, zones, positions), { dx: -1000, dy: 64 });
    });

    it('stops next to another zone instead of covering it', () => {
        const frames = zoneFrames(zones, positions);
        const delta = placeZone('category', { dx: frames.news.x - frames.category.x + 30, dy: frames.news.y - frames.category.y + 30 }, zones, positions);
        assert.ok(delta);
        const moved = { ...positions };
        for (const c of zones[1].cards) {
            moved[c.id] = { x: positions[c.id].x + delta.dx, y: positions[c.id].y + delta.dy };
        }
        assertZonesApart(zones, moved);
    });

    it('returns null for a zone without cards', () => {
        assert.equal(placeZone('nope', { dx: 8, dy: 8 }, zones, positions), null);
    });
});

describe('moving with the keyboard', () => {
    // news: 2 x 2 cards at x 24 / 320 and y 72 / 208; category: one card to the right of them.
    const zones = [zone('news', 4), zone('category', 1)];
    const { positions } = layout(zones, {}, { aspect: 4 });

    it('moves a card by the step when the place is free', () => {
        assert.deepEqual(stepCard('news:3', { dx: 0, dy: 16 }, zones, positions), {
            x: positions['news:3'].x,
            y: positions['news:3'].y + 16,
        });
        assert.deepEqual(stepCard('news:1', { dx: -64, dy: 0 }, zones, positions), {
            x: positions['news:1'].x - 64,
            y: positions['news:1'].y,
        });
    });

    it('carries a card past the neighbour that is in the way', () => {
        const alone = [zone('news', 4)];
        const at = layout(alone).positions;
        // news:2 sits 16 px to the right of news:1: the next free place is beyond it.
        const spot = stepCard('news:1', { dx: 16, dy: 0 }, alone, at);
        assert.deepEqual(spot, { x: at['news:2'].x + CARD_WIDTH + CARD_GAP, y: at['news:1'].y });
        assertNoOverlap(alone, { ...at, 'news:1': spot });
        // The nearest free place would be where the card came from; a step never answers with that.
        assert.deepEqual(placeCard('news:1', { x: at['news:1'].x + 16, y: at['news:1'].y }, alone, at), at['news:1']);
    });

    it('does not carry a card into another zone', () => {
        // To the right of the news cards lies the category zone: a card would take its frame along into it.
        assert.equal(stepCard('news:2', { dx: 16, dy: 0 }, zones, positions, 400), null);
        assert.equal(stepCard('news:1', { dx: 16, dy: 0 }, zones, positions, 400), null);
        assert.equal(stepCard('nope:1', { dx: 16, dy: 0 }, zones, positions), null);
        assert.equal(stepCard('news:1', { dx: 0, dy: 0 }, zones, positions), null);
    });

    it('moves a zone by the step and past the zone that is in the way', () => {
        assert.deepEqual(stepZone('news', { dx: 0, dy: 64 }, zones, positions), { dx: 0, dy: 64 });
        const frames = zoneFrames(zones, positions);
        const delta = stepZone('news', { dx: 16, dy: 0 }, zones, positions);
        // The news zone ends up on the other side of the category zone, the zone gap apart.
        assert.deepEqual(delta, { dx: frames.category.x + frames.category.w + ZONE_GAP - frames.news.x, dy: 0 });
        const moved = { ...positions };
        for (const c of zones[0].cards) {
            moved[c.id] = { x: positions[c.id].x + delta.dx, y: positions[c.id].y + delta.dy };
        }
        assertZonesApart(zones, moved);
        assert.equal(stepZone('nope', { dx: 16, dy: 0 }, zones, positions), null);
    });
});

describe('view', () => {
    it('clamps the zoom', () => {
        assert.equal(clampZoom(0.1), MIN_ZOOM);
        assert.equal(clampZoom(9), MAX_ZOOM);
        assert.equal(clampZoom(1), 1);
    });

    it('names the level of detail', () => {
        assert.equal(detailLevel(1), 'full');
        assert.equal(detailLevel(0.75), 'full');
        assert.equal(detailLevel(0.74), 'compact');
        assert.equal(detailLevel(0.45), 'compact');
        assert.equal(detailLevel(0.44), 'overview');
    });

    it('centres content that fits and never zooms in beyond 100 %', () => {
        const content = { x: 0, y: 0, w: 400, h: 200 };
        const view = fitView(content, { width: 1200, height: 800 }, worldBox([content]));
        assert.equal(view.zoom, 1);
        // The content sits WORLD_MARGIN (160) into the surface; centred means 400 px free on the left.
        assert.equal(view.scrollLeft, 0);
        assert.equal(view.scrollTop, 0);
    });

    it('zooms out to show everything, down to the limit', () => {
        const content = { x: 0, y: 0, w: 4000, h: 1000 };
        const origin = worldBox([content]);
        const whole = fitView(content, { width: 1064, height: 800 }, origin);
        assert.equal(whole.zoom, 0.25);
        const readable = fitView(content, { width: 1064, height: 800 }, origin, { minZoom: 0.6 });
        assert.equal(readable.zoom, 0.6);
        // Too large at 60 %: start at the top-left corner of the content with the padding.
        assert.equal(readable.scrollLeft, 160 * 0.6 - 32);
    });

    it('keeps the point under the pointer when zooming', () => {
        const view = { zoom: 1, scrollLeft: 300, scrollTop: 200 };
        const next = zoomAt(view, 0.5, { x: 100, y: 50 });
        // World point under the pointer before: (400, 250). After: (scroll + point) / zoom must be the same.
        assert.equal((next.scrollLeft + 100) / next.zoom, 400);
        assert.equal((next.scrollTop + 50) / next.zoom, 250);
    });

    it('centres a world that is smaller than the viewport', () => {
        const world = { x: -160, y: -160, w: 800, h: 600 };
        assert.deepEqual(centring(world, 1, { width: 1200, height: 700 }), { x: 200, y: 50 });
        assert.deepEqual(centring(world, 0.5, { width: 1200, height: 700 }), { x: 400, y: 200 });
        // Larger than the viewport: it scrolls, nothing to centre.
        assert.deepEqual(centring(world, 1.5, { width: 1000, height: 700 }), { x: 0, y: 0 });
    });

    it('keeps the point under the pointer when a centred world is zoomed until it scrolls', () => {
        const world = { x: 0, y: 0, w: 1000, h: 800 };
        const viewport = { width: 1200, height: 700 };
        const point = { x: 900, y: 300 };
        // At 100 % the world is 1000 px wide and centred with 100 px on each side; it is higher than the viewport.
        const view = { zoom: 1, scrollLeft: 0, scrollTop: 50 };
        const worldX = (view.scrollLeft + point.x - 100) / view.zoom;
        const worldY = (view.scrollTop + point.y) / view.zoom;
        const next = zoomAt(view, 1.5, point, world, viewport);
        // At 150 % it is 1500 px wide: no centring any more.
        assert.equal((next.scrollLeft + point.x) / next.zoom, worldX);
        assert.equal((next.scrollTop + point.y) / next.zoom, worldY);
    });

    it('surrounds the content with a margin', () => {
        assert.deepEqual(worldBox([{ x: 10, y: 20, w: 100, h: 50 }]), { x: -150, y: -140, w: 420, h: 370 });
        assert.deepEqual(worldBox([]), { x: -160, y: -160, w: 320, h: 320 });
    });
});

describe('zone header', () => {
    // Collapse button, count, Filters and New, as the header of a zone offers them.
    const parts = [['toggle', 28, 12], ['count', 31, 12], ['filter', 28, 4], ['new', 28, 4]];

    it('shows every part that fits beside the title', () => {
        assert.deepEqual(headerOverflow(576, 185, parts), []);
        assert.deepEqual(headerOverflow(185 + 40 + 43 + 32 + 32, 185, parts), []);
    });

    it('leaves out everything from the first part that does not fit', () => {
        assert.deepEqual(headerOverflow(185 + 40 + 43 + 32 + 31, 185, parts), ['new']);
        assert.deepEqual(headerOverflow(185 + 40 + 42, 185, parts), ['count', 'filter', 'new']);
        // Filters would fit into what the count leaves, but the order is kept.
        assert.deepEqual(headerOverflow(185 + 40 + 36, 185, parts), ['count', 'filter', 'new']);
        assert.deepEqual(headerOverflow(185, 185, parts), ['toggle', 'count', 'filter', 'new']);
    });

    it('skips a part that is not there', () => {
        assert.deepEqual(headerOverflow(185 + 40 + 43, 185, [['toggle', 28, 12], ['count', 31, 12], ['filter', 0, 4], ['new', 28, 4]]), ['new']);
        assert.deepEqual(headerOverflow(100, 185, [['toggle', 0, 12], ['count', 0, 12]]), []);
    });

    it('takes the room of the Move button before the title and never names it', () => {
        // A zone one card wide in Arrange mode: 280 px for a title of 185 px, the Move button and the rest.
        const arranging = [['toggle', 28, 4], ['count', 31, 12], ['filter', 28, 4], ['new', 28, 4]];
        assert.deepEqual(headerOverflow(280, 185, arranging, 40), ['count', 'filter', 'new']);
        // The title alone is wider than the header: everything else goes, the reserved room stays.
        assert.deepEqual(headerOverflow(280, 399, arranging, 40), ['toggle', 'count', 'filter', 'new']);
        assert.ok(!headerOverflow(120, 399, arranging, 40).includes('move'));
    });
});

describe('relations', () => {
    const a = { x: 0, y: 0, w: 280, h: 100 };

    it('connects cards side by side at their facing edges', () => {
        const right = linkPath(a, { x: 600, y: 40, w: 280, h: 100 });
        assert.deepEqual(right.from, { x: 280, y: 50 });
        assert.deepEqual(right.to, { x: 600, y: 90 });
        const left = linkPath(a, { x: -600, y: 0, w: 280, h: 100 });
        assert.deepEqual(left.from, { x: 0, y: 50 });
        assert.deepEqual(left.to, { x: -320, y: 50 });
    });

    it('connects stacked cards at top and bottom', () => {
        const below = linkPath(a, { x: 100, y: 400, w: 280, h: 100 });
        assert.deepEqual(below.from, { x: 140, y: 100 });
        assert.deepEqual(below.to, { x: 240, y: 400 });
        const above = linkPath(a, { x: 100, y: -400, w: 280, h: 100 });
        assert.deepEqual(above.from, { x: 140, y: 0 });
        assert.deepEqual(above.to, { x: 240, y: -300 });
    });

    it('returns an SVG path', () => {
        assert.match(linkPath(a, { x: 600, y: 0, w: 280, h: 100 }).d, /^M 280 50 C [\d.-]+ [\d.-]+, [\d.-]+ [\d.-]+, 600 50$/);
    });
});
