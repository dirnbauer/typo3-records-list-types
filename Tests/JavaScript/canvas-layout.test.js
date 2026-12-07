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
    clampZoom,
    detailLevel,
    fitView,
    frameAround,
    freeSpot,
    layout,
    linkPath,
    placeCard,
    placeZone,
    snap,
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
        const { positions } = layout(zones);
        // Six cards: three columns, two rows.
        assert.equal(positions['news:1'].y, positions['news:2'].y);
        assert.equal(positions['news:2'].y, positions['news:3'].y);
        assert.ok(positions['news:1'].x < positions['news:2'].x && positions['news:2'].x < positions['news:3'].x);
        assert.ok(positions['news:4'].y > positions['news:1'].y);
        assert.equal(positions['news:4'].x, positions['news:1'].x);
    });

    it('uses at most four columns', () => {
        const zones = [zone('news', 40)];
        const { positions } = layout(zones);
        const columns = new Set(Object.values(positions).map(position => position.x));
        assert.equal(columns.size, 4);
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
        const rows = aspect => new Set(
            Object.values(zoneFrames(zones, layout(zones, {}, { aspect }).positions)).map(frame => frame.y),
        ).size;
        // Six zones of 624 x 352 px: one row is 11.3 : 1, two rows of three are 2.6 : 1, a column is 0.27 : 1.
        assert.equal(rows(12), 1);
        assert.equal(rows(2.5), 2);
        assert.equal(rows(0.3), 6);
    });

    it('skips zones without cards', () => {
        const zones = [zone('news', 2), { id: 'empty', cards: [] }];
        const { positions } = layout(zones);
        assert.deepEqual(Object.keys(zoneFrames(zones, positions)), ['news']);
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

    it('surrounds the content with a margin', () => {
        assert.deepEqual(worldBox([{ x: 10, y: 20, w: 100, h: 50 }]), { x: -150, y: -140, w: 420, h: 370 });
        assert.deepEqual(worldBox([]), { x: -160, y: -160, w: 320, h: 320 });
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
