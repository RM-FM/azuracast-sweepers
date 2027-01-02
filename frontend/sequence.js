// Must match Sequence.php.
export const MAX_STEPS = 50;
export const MAX_COUNT = 20;

// Keeps the saved order, drops playlists that left the pool and appends new ones.
export function syncSteps(steps, playlistIds) {
    const kept = steps.filter((step) => playlistIds.includes(step.playlist_id));
    const missing = playlistIds.filter((id) => !kept.some((step) => step.playlist_id === id));
    return [...kept, ...missing.map((id) => ({ playlist_id: id, count: 1 }))];
}

export function turnsOf(steps) {
    return steps.flatMap((step) => {
        const count = Number.isInteger(step.count) ? Math.min(Math.max(step.count, 0), MAX_COUNT) : 0;
        return Array(count).fill(step.playlist_id);
    });
}

// Must match Sequence::open(): turns that meet only because inactive playlists drop out become one.
function roundOf(steps, active) {
    const turns = turnsOf(steps);
    if (active.size < 2) return turns.filter((id) => active.has(id));
    let last = null;
    const play = () => turns.filter((id, index) => {
        const repeats = id === turns[(index || turns.length) - 1];
        if (!active.has(id) || (id === last && !repeats)) return false;
        last = id;
        return true;
    });
    play();
    return play();
}

// One round with every playlist, then without those that can be outside their schedule.
export function sequenceRounds(steps, playlists) {
    const used = playlists.filter((playlist) => playlist.enabled && steps.some((step) => step.playlist_id === playlist.id));
    const ids = (items) => items.map((playlist) => playlist.id);
    const scheduled = ids(used.filter((playlist) => playlist.scheduled));
    const inactive = scheduled.length === 2 ? [[], [scheduled[0]], [scheduled[1]], scheduled] : scheduled.length ? [[], scheduled] : [[]];
    return inactive.map((without) => ({
        without,
        turns: roundOf(steps, new Set(ids(used).filter((id) => !without.includes(id)))),
    }));
}

// Playlists whose oldest sweeper is due again before the repeat rule allows it.
function tooSmall(turns, tracks, gap) {
    const total = [...new Set(turns)].reduce((sum, id) => sum + tracks(id), 0);
    const required = Math.min(gap, total - 1);
    return [...new Set(turns)].filter((id) => {
        const size = tracks(id);
        const positions = turns.flatMap((turn, index) => turn === id ? [index] : []);
        return size > 0 && positions.some((position, index) => {
            const next = index + size;
            const distance = positions[next % positions.length]
                + Math.floor(next / positions.length) * turns.length - position;
            return distance - 1 < required;
        });
    });
}

// Without the playlists outside their schedule the others come closer together.
export function sequenceWarnings(steps, playlists, gap) {
    const known = playlists.filter((playlist) => Number.isInteger(playlist.tracks));
    const byId = new Map(known.map((playlist) => [playlist.id, playlist.tracks]));
    const tracks = (id) => byId.get(id) ?? 0;
    const rounds = sequenceRounds(steps, known).map((round) => round.turns);
    return {
        empty: [...new Set(rounds[0])].filter((id) => tracks(id) === 0),
        tooSmall: [...new Set(rounds.flatMap((turns) => tooSmall(turns, tracks, gap)))],
    };
}
