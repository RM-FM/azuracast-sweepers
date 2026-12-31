import assert from "node:assert/strict";
import test from "node:test";
import { sequenceWarnings, syncSteps } from "../frontend/sequence.js";

const step = (playlist_id, count = 1) => ({ playlist_id, count });
const playlist = (id, tracks, scheduled = false, enabled = true) => ({ id, tracks, scheduled, enabled });

test("sequence steps follow the sweeper pool without losing their order", () => {
    assert.deepEqual(syncSteps([], [1, 2]), [step(1), step(2)]);
    assert.deepEqual(syncSteps([step(2, 3), step(1), step(2)], [1, 2, 3]), [step(2, 3), step(1), step(2), step(3)]);
    assert.deepEqual(syncSteps([step(2, 3), step(1)], [1]), [step(1)], "A playlist that left the pool loses its turns");
});

test("the sequence warns when a playlist is too small for the repeat rule", () => {
    const steps = [step(1, 2), step(2)];
    assert.deepEqual(sequenceWarnings(steps, [playlist(1, 6), playlist(2, 1)], 2).tooSmall, []);
    assert.deepEqual(sequenceWarnings(steps, [playlist(1, 6), playlist(2, 1)], 3).tooSmall, [2]);
    assert.deepEqual(sequenceWarnings(steps, [playlist(1, 6), playlist(2, 2)], 5).tooSmall, []);
    assert.deepEqual(sequenceWarnings([step(1)], [playlist(1, 1)], 5).tooSmall, [], "A single sweeper can always repeat");
    assert.deepEqual(sequenceWarnings([step(1), step(2)], [playlist(1, 3), playlist(2, 0)], 1).empty, [2]);
});

test("the sequence warning also covers the time outside a schedule", () => {
    const steps = [step(1), step(2), step(3, 2)];
    assert.deepEqual(sequenceWarnings(steps, [playlist(1, 1), playlist(2, 4), playlist(3, 4)], 3).tooSmall, []);
    assert.deepEqual(sequenceWarnings(steps, [playlist(1, 1), playlist(2, 4), playlist(3, 4, true)], 3).tooSmall, [1]);
    assert.deepEqual(sequenceWarnings(steps, [playlist(1, 1), playlist(2, 4), playlist(3, 4, false, false)], 1).tooSmall, []);
    assert.deepEqual(sequenceWarnings([step(1, "")], [playlist(1, 1)], 1).tooSmall, [], "An unfinished input is ignored");
});
