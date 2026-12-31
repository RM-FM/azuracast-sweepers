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

// Outside their time slots scheduled playlists are skipped, which brings the others closer together.
export function sequenceWarnings(steps, playlists, gap) {
    const byId = new Map(playlists.map((playlist) => [playlist.id, playlist]));
    const tracks = (id) => byId.get(id)?.tracks ?? 0;
    const known = turnsOf(steps).filter((id) => byId.get(id)?.enabled && Number.isInteger(byId.get(id)?.tracks));
    const always = known.filter((id) => !byId.get(id).scheduled);
    return {
        empty: [...new Set(known)].filter((id) => tracks(id) === 0),
        tooSmall: [...new Set([...tooSmall(known, tracks, gap), ...tooSmall(always, tracks, gap)])],
    };
}
