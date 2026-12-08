import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    CONTENT_SAMPLE,
    COORDINATE_LIMIT,
    SAVE_MAX_BYTES,
    clampCoordinate,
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
} from '../../Resources/Public/JavaScript/canvas/state.js';

const card = (search, state = 'visible', workspace = false) => ({ search: normalizeText(search), state, workspace });

describe('quick filter', () => {
    it('normalises text so case, accents and spacing do not matter', () => {
        assert.equal(normalizeText('  Ärger   im\tBüro '), 'arger im buro');
        assert.equal(normalizeText(null), '');
        assert.equal(normalizeText(42), '42');
    });

    it('is inactive without a term and without state chips', () => {
        assert.equal(isFilterActive(createFilter('   ')), false);
        assert.equal(isFilterActive(createFilter('news')), true);
        assert.equal(isFilterActive(createFilter('', ['hidden'])), true);
    });

    it('matches every card while it is inactive', () => {
        assert.equal(matchesFilter(card('Anything', 'expired', true), createFilter()), true);
    });

    it('requires every word of the term, in any order', () => {
        const summer = card('Summer festival 2026 uid 12');
        assert.equal(matchesFilter(summer, createFilter('festival summer')), true);
        assert.equal(matchesFilter(summer, createFilter('SUMMER 12')), true);
        assert.equal(matchesFilter(summer, createFilter('summer winter')), false);
    });

    it('finds accented text with a plain term and the other way round', () => {
        assert.equal(matchesFilter(card('Ärger im Büro'), createFilter('arger buro')), true);
        assert.equal(matchesFilter(card('Arger'), createFilter('Ärger')), true);
    });

    it('combines the state chips with OR and the term with AND', () => {
        const filter = createFilter('news', ['hidden', 'scheduled']);
        assert.equal(matchesFilter(card('News one', 'hidden'), filter), true);
        assert.equal(matchesFilter(card('News two', 'scheduled'), filter), true);
        assert.equal(matchesFilter(card('News three', 'visible'), filter), false);
        assert.equal(matchesFilter(card('Category', 'hidden'), filter), false);
    });

    it('treats the workspace chip independently of the record state', () => {
        const workspace = createFilter('', ['workspace']);
        assert.equal(matchesFilter(card('Changed', 'visible', true), workspace), true);
        assert.equal(matchesFilter(card('Changed and hidden', 'hidden', true), workspace), true);
        assert.equal(matchesFilter(card('Live', 'visible', false), workspace), false);
        // "Visible" is a state of its own: none of hidden, scheduled, expired.
        const visible = createFilter('', ['visible']);
        assert.equal(matchesFilter(card('Live', 'visible'), visible), true);
        assert.equal(matchesFilter(card('Later', 'scheduled'), visible), false);
    });

    it('ignores state chips it does not know', () => {
        assert.equal(isFilterActive(createFilter('', ['deleted'])), false);
    });

    it('counts the cards per state chip', () => {
        const counts = countStates([
            card('a'),
            card('b', 'hidden'),
            card('c', 'hidden', true),
            card('d', 'scheduled'),
            card('e', 'expired'),
            card('f', 'visible', true),
            card('g', 'unknown'),
        ]);
        assert.deepEqual(counts, { visible: 2, hidden: 2, scheduled: 1, expired: 1, workspace: 2 });
    });

    it('knows the state of a card after hiding and showing its record', () => {
        assert.equal(stateAfterToggle(true, 'visible'), 'hidden');
        assert.equal(stateAfterToggle(true, 'scheduled'), 'hidden');
        assert.equal(stateAfterToggle(false, 'visible'), 'visible');
        assert.equal(stateAfterToggle(false, 'scheduled'), 'scheduled');
        assert.equal(stateAfterToggle(false, 'expired'), 'expired');
        // Without the announcement of the server a shown record counts as visible.
        assert.equal(stateAfterToggle(false, undefined), 'visible');
        assert.equal(stateAfterToggle(false, 'hidden'), 'visible');
    });

    it('steps through matches and wraps around', () => {
        const ids = ['a', 'b', 'c'];
        assert.equal(cycle(ids, null), 'a');
        assert.equal(cycle(ids, 'a'), 'b');
        assert.equal(cycle(ids, 'c'), 'a');
        assert.equal(cycle(ids, 'a', -1), 'c');
        assert.equal(cycle(ids, null, -1), 'c');
        assert.equal(cycle(ids, 'gone'), 'a');
        assert.equal(cycle([], 'a'), null);
    });
});

describe('relations', () => {
    const cards = new Set(['news:1', 'news:2', 'category:1', 'category:2', 'tag:1']);
    const index = indexLinks(
        [
            ['news:1', 'category:1', 'Categories'],
            ['news:1', 'category:2', 'Categories'],
            ['news:2', 'category:1', 'Categories'],
            ['news:2', 'tag:1', 'Tags'],
            ['news:2', 'tag:9', 'Tags'],
            ['news:1', 'news:1', 'Related'],
            ['news:1', 'category:1', 'Categories'],
            ['broken'],
            null,
        ],
        cardId => cards.has(cardId),
    );

    it('keeps the links whose two ends are cards on the canvas', () => {
        assert.equal(index.links.length, 4);
        assert.deepEqual(index.links[3], { index: 3, from: 'news:2', to: 'tag:1', label: 'Tags' });
    });

    it('tolerates a missing or malformed list', () => {
        assert.deepEqual(indexLinks(undefined, () => true).links, []);
        assert.deepEqual(indexLinks({ a: 1 }, () => true).links, []);
    });

    it('lists the neighbours of a card in both directions', () => {
        assert.deepEqual([...neighbours(index, 'news:1')].sort(), ['category:1', 'category:2']);
        assert.deepEqual([...neighbours(index, 'category:1')].sort(), ['news:1', 'news:2']);
        assert.deepEqual([...neighbours(index, 'category:9')], []);
    });

    it('draws nothing when relations are off', () => {
        assert.deepEqual(linksToDraw(index, 'off', ['news:1']), []);
    });

    it('draws the links of the active cards in the selected mode', () => {
        assert.deepEqual(linksToDraw(index, 'selected', []), []);
        assert.deepEqual(
            linksToDraw(index, 'selected', ['category:1']),
            [{ index: 0, active: true }, { index: 2, active: true }],
        );
        // A hovered card adds its links; a link is never drawn twice.
        assert.deepEqual(
            linksToDraw(index, 'selected', ['category:1', 'news:2']).map(link => link.index),
            [0, 2, 3],
        );
    });

    it('draws every link in the all mode and marks the links of the active cards', () => {
        assert.deepEqual(
            linksToDraw(index, 'all', ['tag:1']),
            [
                { index: 0, active: false },
                { index: 1, active: false },
                { index: 2, active: false },
                { index: 3, active: true },
            ],
        );
    });

    it('does not draw links to cards of a collapsed zone', () => {
        const drawable = cardId => !cardId.startsWith('category:');
        assert.deepEqual(linksToDraw(index, 'all', [], drawable), [{ index: 3, active: false }]);
        assert.deepEqual(linksToDraw(index, 'selected', ['news:1'], drawable), []);
    });
});

describe('relations mode', () => {
    it('starts with the configured mode and lets the stored choice win', () => {
        assert.deepEqual(resolveRelationsMode('selected', null), { mode: 'selected', available: true, chosen: false });
        assert.deepEqual(resolveRelationsMode('all', null), { mode: 'all', available: true, chosen: false });
        assert.deepEqual(resolveRelationsMode('selected', 'all'), { mode: 'all', available: true, chosen: true });
        assert.deepEqual(resolveRelationsMode('all', 'off'), { mode: 'off', available: true, chosen: true });
        // Anything unexpected: the documented default.
        assert.deepEqual(resolveRelationsMode(undefined, 'sometimes'), { mode: 'selected', available: true, chosen: false });
    });

    it('treats "off" in the configuration as a switch that no stored choice overrides', () => {
        assert.deepEqual(resolveRelationsMode('off', 'all'), { mode: 'off', available: false, chosen: false });
        assert.deepEqual(resolveRelationsMode('off', null), { mode: 'off', available: false, chosen: false });
    });
});

describe('view state', () => {
    const limits = { minZoom: 0.25, maxZoom: 1.5 };

    it('round-trips zoom, position, collapsed zones and the relations mode', () => {
        const raw = serializeViewState({
            view: { zoom: 0.6789, x: 120.4, y: -33.6 },
            collapsed: new Set(['tx_news_domain_model_news']),
            relations: 'all',
        });
        assert.deepEqual(parseViewState(raw, limits), {
            view: { zoom: 0.679, x: 120, y: -34 },
            content: null,
            collapsed: ['tx_news_domain_model_news'],
            relations: 'all',
        });
    });

    it('round-trips the fingerprint of the content the view was stored for', () => {
        const content = contentFingerprint(['news:1', 'news:2', 'category:7']);
        const raw = serializeViewState({ view: { zoom: 0.5, x: 0, y: 0 }, content, collapsed: [], relations: null });
        assert.deepEqual(parseViewState(raw, limits).content, content);
        // A fingerprint that cannot be right is dropped: the view is then treated as stored for other content.
        assert.equal(parseViewState('{"zoom":1,"x":0,"y":0,"cards":2,"sample":"a.b.c"}', limits).content, null);
        assert.equal(parseViewState('{"zoom":1,"x":0,"y":0,"cards":-1,"sample":""}', limits).content, null);
        assert.equal(parseViewState('{"zoom":1,"x":0,"y":0,"cards":3,"sample":"a.?.c"}', limits).content, null);
        assert.equal(parseViewState('{"zoom":1,"x":0,"y":0,"cards":3}', limits).content, null);
    });

    it('starts empty when nothing usable is stored', () => {
        const empty = { view: null, content: null, collapsed: [], relations: null };
        assert.deepEqual(parseViewState(null, limits), empty);
        assert.deepEqual(parseViewState('', limits), empty);
        assert.deepEqual(parseViewState('{not json', limits), empty);
        assert.deepEqual(parseViewState('42', limits), empty);
        assert.deepEqual(parseViewState('null', limits), empty);
    });

    it('drops what it does not understand and keeps the rest', () => {
        const state = parseViewState(
            JSON.stringify({ zoom: 'big', x: 1, y: 2, collapsed: ['a', 7, 'a', null], relations: 'everything' }),
            limits,
        );
        assert.deepEqual(state, { view: null, content: null, collapsed: ['a'], relations: null });
    });

    it('clamps a stored zoom into the allowed range', () => {
        assert.equal(parseViewState('{"zoom":9,"x":0,"y":0}', limits).view.zoom, 1.5);
        assert.equal(parseViewState('{"zoom":0.01,"x":0,"y":0}', limits).view.zoom, 0.25);
    });

    it('stores no view before the canvas has one', () => {
        assert.equal(serializeViewState({ view: null, collapsed: [], relations: null }), '{"collapsed":[]}');
    });
});

describe('content of a canvas', () => {
    const ids = (table, from, to) => Array.from({ length: to - from + 1 }, (_, index) => `${table}:${from + index}`);

    it('gives the same cards the same fingerprint in any order', () => {
        const a = contentFingerprint(['news:3', 'news:1', 'category:2']);
        const b = contentFingerprint(['category:2', 'news:1', 'news:3', 'news:1']);
        assert.deepEqual(a, b);
        assert.equal(a.count, 3);
        assert.equal(a.sample.length, 3);
        assert.deepEqual([...a.sample].sort((x, y) => x - y), a.sample);
    });

    it('keeps a sample of a large canvas, not every card', () => {
        const large = contentFingerprint(ids('news', 1, 300));
        assert.equal(large.count, 300);
        assert.equal(large.sample.length, CONTENT_SAMPLE);
    });

    it('calls the content the same when a few cards came or went', () => {
        const before = contentFingerprint(ids('news', 1, 20));
        assert.equal(sameContent(before, contentFingerprint(ids('news', 1, 20))), true);
        assert.equal(sameContent(before, contentFingerprint(ids('news', 1, 21))), true, 'one record more');
        assert.equal(sameContent(before, contentFingerprint(ids('news', 2, 20))), true, 'one record fewer');
        assert.equal(sameContent(before, contentFingerprint(ids('news', 1, 12))), true, 'a filter that keeps more than half');
        // The same for a canvas that is larger than the sample.
        const large = contentFingerprint(ids('news', 1, 300));
        assert.equal(sameContent(large, contentFingerprint(ids('news', 1, 301))), true);
        assert.equal(sameContent(large, contentFingerprint(ids('news', 4, 300))), true);
    });

    it('calls the content different when little or nothing is left of it', () => {
        const before = contentFingerprint(ids('news', 1, 100));
        assert.equal(sameContent(before, contentFingerprint(ids('news', 101, 150))), false, 'the next page of the table');
        assert.equal(sameContent(before, contentFingerprint(ids('news', 1, 3))), false, 'a filter that keeps three of a hundred');
        assert.equal(sameContent(contentFingerprint(ids('news', 1, 3)), before), false, 'and the way back');
        assert.equal(sameContent(before, contentFingerprint(ids('category', 1, 100))), false, 'another table');
        assert.equal(sameContent(contentFingerprint(ids('news', 1, 10)), contentFingerprint(ids('news', 1, 4))), false, 'four of ten');
    });

    it('compares empty canvases and missing fingerprints', () => {
        const none = contentFingerprint([]);
        assert.deepEqual(none, { count: 0, sample: [] });
        assert.equal(sameContent(none, contentFingerprint([])), true);
        assert.equal(sameContent(none, contentFingerprint(['news:1'])), false);
        assert.equal(sameContent(contentFingerprint(['news:1']), none), false);
        // A view stored by a version without fingerprints is treated as stored for other content.
        assert.equal(sameContent(null, contentFingerprint(['news:1'])), false);
        assert.equal(sameContent(contentFingerprint(['news:1']), null), false);
    });
});

describe('arrangement', () => {
    it('reads the saved positions and drops malformed entries', () => {
        assert.deepEqual(
            parsePositions({ 'news:1': [8, -16], 'news:2': ['8', 0], 'news:3': [1], 'news:4': null, 'news:5': [1, 2, 3] }),
            { 'news:1': [8, -16] },
        );
    });

    it('reads an empty arrangement, which PHP sends as a list', () => {
        assert.deepEqual(parsePositions([]), {});
        assert.deepEqual(parsePositions(null), {});
        assert.deepEqual(parsePositions(undefined), {});
        assert.deepEqual(parsePositions('x'), {});
    });

    it('sends whole numbers inside the range the server accepts', () => {
        const payloads = savePayloads(
            { 'news:1': [8.4, -15.6], 'news:2': [9e9, -9e9], 'news:3': ['8', 0], 'news:4': [1] },
            ['news:1', 'news:2', 'news:1', 'news:3', 'news:4', 'news:404'],
        );
        assert.deepEqual(payloads, [{ 'news:1': [8, -16], 'news:2': [COORDINATE_LIMIT, -COORDINATE_LIMIT] }]);
    });

    it('sends whole numbers the server reads as integers', () => {
        // The endpoint rejects 10.0 and "10"; -0 would be written as 0, but is not sent in the first place.
        const [payload] = savePayloads({ 'news:1': [-0.2, 16], 'news:2': [24.5, -8.5] }, ['news:1', 'news:2']);
        assert.equal(JSON.stringify(payload), '{"news:1":[0,16],"news:2":[25,-8]}');
        assert.ok(Object.is(payload['news:1'][0], 0));
    });

    it('splits a large arrangement into the portions the server takes', () => {
        const positions = Object.fromEntries(
            Array.from({ length: 1201 }, (_, index) => [`news:${index + 1}`, [index * 8, 0]]),
        );
        const payloads = savePayloads(positions, Object.keys(positions));
        assert.deepEqual(payloads.map(payload => Object.keys(payload).length), [500, 500, 201]);
        assert.deepEqual(payloads[2]['news:1201'], [9600, 0]);
        assert.deepEqual(savePayloads(positions, []), []);
    });

    it('splits payloads by UTF-8 byte budget when long keys exceed the keepalive ceiling', () => {
        const longTable = 'tx_very_long_extension_domain_model_record_with_long_name_exceeding_budget_0123456789_abcdef';
        const positions = Object.fromEntries(
            Array.from({ length: 500 }, (_, index) => [`${longTable}:${100000 + index}`, [10000, -10000]]),
        );
        const payloads = savePayloads(positions, Object.keys(positions));
        assert.ok(payloads.length >= 2, '500 long-key entries (~59 KiB) split below the 48 KiB budget');
        const encoder = new TextEncoder();
        for (const payload of payloads) {
            assert.ok(encoder.encode(JSON.stringify(payload)).length <= SAVE_MAX_BYTES);
        }
        // Also verify strict custom byte cap with multi-byte UTF-8 keys.
        const utf8Positions = {
            'tabelle_äöü:1': [100, 200],
            'tabelle_äöü:2': [300, 400],
            'tabelle_äöü:3': [500, 600],
        };
        const smallPayloads = savePayloads(utf8Positions, Object.keys(utf8Positions), 500, 40);
        assert.equal(smallPayloads.length, 3);
        for (const payload of smallPayloads) {
            assert.ok(encoder.encode(JSON.stringify(payload)).length <= 40);
        }
    });

    it('clamps coordinates consistently across parsePositions, journalCommit and savePayloads', () => {
        assert.equal(clampCoordinate(150000.7), COORDINATE_LIMIT);
        assert.equal(clampCoordinate(-150000.7), -COORDINATE_LIMIT);
        assert.ok(Object.is(clampCoordinate(-0.2), 0));
        assert.deepEqual(clampPoint([120000.4, -120000.6]), [COORDINATE_LIMIT, -COORDINATE_LIMIT]);

        assert.deepEqual(
            parsePositions({ 'news:1': [120000.4, -120000.6] }),
            { 'news:1': [COORDINATE_LIMIT, -COORDINATE_LIMIT] },
        );

        const journal = {};
        journalCommit(journal, 'news:1', [120000.4, -120000.6], null);
        const [payload] = savePayloads({ 'news:1': [120000.4, -120000.6] }, ['news:1']);
        journalSent(journal, payload);
        journalConfirm(journal, payload);
        assert.deepEqual(journal, {}, 'Clamped save payload matches journal entry and clears it cleanly');
    });

    it('moves by 16 px with an arrow key and by 64 px with Shift', () => {
        assert.deepEqual(nudge('ArrowLeft'), { dx: -16, dy: 0 });
        assert.deepEqual(nudge('ArrowRight'), { dx: 16, dy: 0 });
        assert.deepEqual(nudge('ArrowUp', true), { dx: 0, dy: -64 });
        assert.deepEqual(nudge('ArrowDown', true), { dx: 0, dy: 64 });
        assert.equal(nudge('Enter'), null);
    });
});

describe('journal of unconfirmed positions', () => {
    const has = () => true;

    it('holds a committed position until the server has confirmed exactly that position', () => {
        const journal = {};
        journalCommit(journal, 'news:1', [16, 32], null);
        assert.deepEqual(journal, { 'news:1': { at: [16, 32], held: [null] } });
        journalSent(journal, { 'news:1': [16, 32] });
        assert.deepEqual(journal['news:1'].held, [null, [16, 32]]);
        journalConfirm(journal, { 'news:1': [16, 32] });
        assert.deepEqual(journal, {});
    });

    it('keeps a card that was moved again while its earlier position was on its way', () => {
        const journal = {};
        journalCommit(journal, 'news:1', [16, 32], [0, 0]);
        journalSent(journal, { 'news:1': [16, 32] });
        journalCommit(journal, 'news:1', [48, 32], [16, 32]);
        // The answer to the first request: the server holds [16, 32] now, the later position is still owed.
        journalConfirm(journal, { 'news:1': [16, 32] });
        assert.deepEqual(journal, { 'news:1': { at: [48, 32], held: [[16, 32]] } });
        journalSent(journal, { 'news:1': [48, 32] });
        journalConfirm(journal, { 'news:1': [48, 32] });
        assert.deepEqual(journal, {});
    });

    it('ignores answers for cards it does not hold and positions sent twice', () => {
        const journal = {};
        journalConfirm(journal, { 'news:9': [1, 1] });
        journalSent(journal, { 'news:9': [1, 1] });
        assert.deepEqual(journal, {});
        journalCommit(journal, 'news:1', [8, 8], null);
        journalSent(journal, { 'news:1': [8, 8] });
        journalSent(journal, { 'news:1': [8, 8] });
        assert.deepEqual(journal['news:1'].held, [null, [8, 8]]);
    });

    it('replays on the next load what the server did not get, and what it may yet lose to an older request', () => {
        const journal = {
            // Never arrived: the server still has what it had before the move.
            'news:1': { at: [48, 32], held: [[0, 0]] },
            // An earlier position arrived, the later one did not.
            'news:2': { at: [96, 0], held: [null, [64, 0]] },
            // Arrived. An older request may still be on its way, so it is sent once more.
            'news:3': { at: [8, 8], held: [null, [4, 4]] },
        };
        const server = { 'news:1': [0, 0], 'news:2': [64, 0], 'news:3': [8, 8] };
        const replay = journalReplay(journal, server, has);
        assert.deepEqual(replay.positions, { 'news:1': [48, 32], 'news:2': [96, 0], 'news:3': [8, 8] });
        assert.deepEqual(Object.keys(replay.journal), ['news:1', 'news:2', 'news:3']);
    });

    it('lets a position stand that somebody else stored in the meantime', () => {
        // The server holds a position this journal never sent: the card was arranged in another window.
        const journal = { 'news:1': { at: [48, 32], held: [[0, 0], [16, 32]] } };
        const replay = journalReplay(journal, { 'news:1': [500, 500] }, has);
        assert.deepEqual(replay.positions, {});
        assert.deepEqual(replay.journal, {});
        // The same when the arrangement was reset elsewhere after the journal had sent something.
        const sent = { 'news:2': { at: [8, 8], held: [[4, 4]] } };
        assert.deepEqual(journalReplay(sent, {}, has).positions, {});
    });

    it('replays a first move when the server has no arrangement yet', () => {
        const journal = { 'news:1': { at: [24, 72], held: [null] } };
        assert.deepEqual(journalReplay(journal, {}, has).positions, { 'news:1': [24, 72] });
    });

    it('keeps entries of cards that are not on the canvas for the visit that shows them', () => {
        const journal = { 'news:1': { at: [8, 8], held: [null] }, 'news:2': { at: [16, 16], held: [null] } };
        const replay = journalReplay(journal, {}, cardId => cardId === 'news:2');
        assert.deepEqual(replay.positions, { 'news:2': [16, 16] });
        assert.deepEqual(Object.keys(replay.journal), ['news:1', 'news:2']);
    });

    it('survives storage: round trip, and nothing usable gives an empty journal', () => {
        const journal = { 'news:1': { at: [48, 32], held: [null, [16, 32]] } };
        assert.deepEqual(parseJournal(serializeJournal(journal)), journal);
        assert.deepEqual(parseJournal(null), {});
        assert.deepEqual(parseJournal('not json'), {});
        assert.deepEqual(parseJournal('[1,2]'), {});
        assert.deepEqual(parseJournal('{"news:1":{"at":[1],"held":[]},"news:2":{"at":[1,2],"held":"x"},"news:3":{"at":[1,2],"held":[null,[3,"4"],[5,6]]}}'), {
            'news:3': { at: [1, 2], held: [null, [5, 6]] },
        });
    });
});

describe('session', () => {
    it('keeps the selected card and Arrange mode across a reload', () => {
        const raw = serializeSession({ selected: 'tt_content:11', arranging: true });
        assert.deepEqual(parseSession(raw), { selected: 'tt_content:11', arranging: true });
        assert.deepEqual(parseSession(serializeSession({ selected: null, arranging: false })), { selected: null, arranging: false });
    });

    it('starts empty when nothing usable is stored', () => {
        const empty = { selected: null, arranging: false };
        assert.deepEqual(parseSession(null), empty);
        assert.deepEqual(parseSession('not json'), empty);
        assert.deepEqual(parseSession('"text"'), empty);
        assert.deepEqual(parseSession('{"selected": 7, "arranging": "yes"}'), empty);
    });
});

describe('zoom gesture', () => {
    it('zooms in when the wheel moves up and out when it moves down', () => {
        assert.ok(wheelZoomFactor(-4) > 1);
        assert.ok(wheelZoomFactor(4) < 1);
        assert.equal(wheelZoomFactor(0), 1);
        assert.ok(Math.abs(wheelZoomFactor(-4) * wheelZoomFactor(4) - 1) < 1e-12);
    });

    it('limits one notch of a mouse wheel to a step', () => {
        assert.equal(wheelZoomFactor(120), wheelZoomFactor(24));
        assert.equal(wheelZoomFactor(-120), wheelZoomFactor(-24));
        // Firefox reports lines (deltaMode 1) or pages (deltaMode 2) instead of pixels.
        assert.equal(wheelZoomFactor(3, 1), wheelZoomFactor(24));
        assert.equal(wheelZoomFactor(1, 2), wheelZoomFactor(24));
        assert.ok(wheelZoomFactor(120) > 0.75 && wheelZoomFactor(-120) < 1.3);
    });

    it('gives a small world a layer of its own and a large one none', () => {
        const small = { w: 2400, h: 1600 };
        const large = { w: 9000, h: 6000 };
        assert.equal(fitsLayerBudget(small, 1, 1), true);
        assert.equal(fitsLayerBudget(small, 1.5, 2), false);
        assert.equal(fitsLayerBudget(large, 1, 1), false);
        assert.equal(fitsLayerBudget(large, 0.25, 2), true);
        assert.equal(fitsLayerBudget(small, 1, 0), true);
    });
});
