<?php

declare(strict_types=1);

use Plugin\AzuracastSweepers\ValueObject\Links;
use Plugin\AzuracastSweepers\ValueObject\Sequence;
use Plugin\AzuracastSweepers\ValueObject\Settings;
use Plugin\AzuracastSweepers\ValueObject\SweeperRoute;

require __DIR__ . '/simulation.php';

$check = new Checks();
$simulation = new Simulation(sys_get_temp_dir() . '/sweepers-sequence-' . bin2hex(random_bytes(6)));
[$a, $b, $c] = [100, 200, 300];
$default = SweeperRoute::DEFAULT;
$steps = static fn(array $counts): array => array_map(
    static fn(array $step): array => ['playlist_id' => $step[0], 'count' => $step[1]],
    $counts
);
$settings = static function (array $sequence, array $options = []): Settings {
    $playlistIds = array_values(array_unique(array_column($sequence, 'playlist_id')));

    return new Settings(...[
        'playlistIds' => $playlistIds,
        'songsAfterJingle' => 0,
        'songsAfterSweeper' => 0,
        'sweeperRoutes' => [
            new SweeperRoute(SweeperRoute::DEFAULT, $playlistIds, sequence: new Sequence($sequence)),
        ],
        ...$options,
    ]);
};
$run = static function (Settings $settings, int $songs, int $ahead = 1) use ($simulation): string {
    $simulation->start($settings);

    return $simulation->play($songs, $ahead);
};

$sequence = new Sequence($steps([[$a, 2], [$b, 1]]));
$check(
    Sequence::fromArray($sequence->toArray())->toArray() === $sequence->toArray()
        && !(new Sequence())->enabled() && $sequence->enabled(),
    'Sequence steps round trip; without steps the playlists share one rotation.'
);
// Plays a sequence without the planner: every turn whose playlist is active, or the given ones only.
$turns = static function (Sequence $sequence, array $active, int $count, array $state = Sequence::START): string {
    $played = '';
    for (; $count > 0; $count--) {
        $candidates = array_map(static fn(int $id): array => ['id' => $id, 'playlist_ids' => [$id]], $active);
        [$candidate, $turn] = $sequence->choose($candidates, $state, $active, static fn(array $all): array => $all);
        $state = $sequence->take($state, $turn, $active);
        $played .= chr(64 + intdiv($candidate['id'], 100));
    }

    return $played;
};
$round = new Sequence($steps([[$a, 1], [400, 1], [$b, 1], [400, 1], [$c, 1], [400, 1], [$b, 1], [400, 1]]));
foreach ([
    'ADBDCDBDADBD' => [$a, $b, $c, 400], 'ABCBABCBABCB' => [$a, $b, $c], 'ADCDADCDADCD' => [$a, $c, 400],
    'ACACACACACAC' => [$a, $c], 'DDDDDDDDDDDD' => [400],
] as $expected => $active) {
    $check(
        $turns($round, $active, 12) === $expected,
        'Without inactive playlists the remaining ones keep their order and never meet themselves: ' . $expected
    );
}
$check(
    $turns(new Sequence($steps([[400, 1], [$a, 1], [400, 1], [$b, 1]])), [$a, 400], 6) === 'DADADA',
    'Turns meeting at the end of a round are joined as well.'
);
$check(
    $turns($sequence, [$a, $b], 6) === 'AABAAB' && $turns($sequence, [$a], 3) === 'AAA'
        && $turns(new Sequence($steps([[$a, 2], [$b, 1], [$c, 1]])), [$a, $c], 6) === 'AACAAC',
    'Turns that the sequence repeats on purpose stay.'
);
$state = Sequence::START;
foreach ([0, 2, 4] as $turn) {
    $state = $round->take($state, $turn, [$a, $b, $c]);
}
$check(
    $turns($round, [$a, $b, $c, 400], 6, $state) === 'BDADBD',
    'A playlist becoming active joins after the next regular turn and makes up for nothing.'
);
$state = $round->take(Sequence::START, 0, [$a, $b, $c, 400]);
$state = $round->take($state, 2, [$a, $b, $c, 400]);
$check(
    $turns($round, [$a, $b, $c, 400], 5, $state) === 'DCDBD',
    'A skipped turn is not made up for right before the next one of its playlist.'
);
$state = $round->take($round->take(Sequence::START, 0, [$a, $b, $c, 400]), 1, [$a, $b, $c, 400]);
$state = $round->take($state, 4, [$a, $b, $c, 400]);
$check(
    $turns($round, [$a, $b, $c, 400], 6, $state) === 'DBDBDA',
    'A playlist standing in for another one swaps places with it.'
);
foreach ([
    'A', [['playlist_id' => 0, 'count' => 1]], [['playlist_id' => 1, 'count' => 0]],
    [['playlist_id' => 1, 'count' => 21]], [['playlist_id' => '1', 'count' => 1]], [['count' => 1]], ['x'],
    ['a' => ['playlist_id' => 1, 'count' => 1]], array_fill(0, 51, ['playlist_id' => 1, 'count' => 1]),
] as $invalid) {
    $check->rejects(static fn() => Sequence::fromArray($invalid), 'Invalid sequence steps are rejected.');
}
foreach ([[$a], [$a, $b, $c]] as $playlistIds) {
    $check->rejects(
        static fn() => new SweeperRoute('playlist:12', $playlistIds, sequence: $sequence),
        'A sequence uses exactly the playlists of its pool.'
    );
}
$saved = $settings($steps([[$b, 1], [$a, 2]]));
$check(
    Settings::fromArray($saved->toArray())->toArray() === $saved->toArray()
        && $saved->arrangesQueue() && !(new Settings(playlistIds: [$a]))->arrangesQueue(),
    'The Default rule keeps its sequence in the saved settings and has unplayed reservations released.'
);
$legacy = $saved->toArray();
unset($legacy['sweeper_routes'][0]['sequence']);
$check(!Settings::fromArray($legacy)->arrangesQueue(), 'Settings without a sequence keep the shared rotation.');

$simulation->playlist($a, 'A', 6);
$simulation->playlist($b, 'B', 3);
$aab = $steps([[$a, 2], [$b, 1]]);
foreach ([1, 2] as $ahead) {
    $check($run($settings($aab), 12, $ahead) === 'AABAABAABAAB', 'Playlists take turns in order.');
    foreach ([1, 2] as $spacing) {
        $played = $run($settings($aab, ['songsAfterSweeper' => $spacing]), 24, $ahead);
        $check(
            strlen($played) >= 8 && str_starts_with(str_repeat('AAB', 9), $played),
            'Reservations cancelled by song spacing do not use up a turn: ' . $played
        );
    }
}
$check(
    $run($settings($steps([[$a, 1], [$b, 1], [$a, 2]])), 8) === 'ABAAABAA',
    'A playlist may have several turns.'
);

$simulation->playlist($b, 'B', 1);
$check(
    $run($settings($aab, ['sweeperGap' => 3]), 11) === 'AABAAABAAAB',
    'The repeat rule outranks the sequence; the waiting playlist plays as soon as it may.'
);

$simulation->playlist($b, 'B', 3);
$simulation->playlist($c, 'C', 2, [new Window(1220, 1250)]);
$played = $run($settings($steps([[$a, 2], [$b, 1], [$c, 1]])), 24);
$check(
    $played === 'AABAABCAABCAABAABAABAABA',
    'Turns of a scheduled playlist are played only in its time slot: ' . $played
);
$simulation->playlist($c, 'C', 2, [new Window(1203, 1400)]);
$check(
    $run($settings($steps([[$a, 1], [$c, 1], [$b, 1], [$c, 1]])), 10) === 'ABCACBCACB',
    'A time slot starting in the middle of a round continues at the current position.'
);

$simulation->playlist($c, 'C', 1, length: 6.0);
$simulation->media->intros = array_fill(1, 4, 5.0);
$check(
    $run($settings($steps([[$a, 1], [$c, 1]]), ['sweeperGap' => 0]), 8) === 'AAAACACA',
    'Another playlist fills in while no sweeper of the due one fits; its turn stays open.'
);
$simulation->media->intros = [];

$simulation->playlist($a, 'A', 1);
$simulation->playlist($b, 'B', 1);
$simulation->start($settings($steps([[$a, 1], [$b, 1]]), [
    'sweeperGap' => 0, 'links' => new Links([['name' => 'Station', 'media_ids' => [101, 999]]]),
]));
$now = microtime(true);
$simulation->state->update($simulation->station->getRadioConfigDir(), static fn(array $data): array => [
    'history' => [999 => $now - 10], 'log' => [['at' => $now - 60, 'result' => 'played', 'jingle_id' => 201]],
] + $data);
$check(
    $simulation->play(1) === 'B',
    'A sweeper whose linked jingle was just heard lets the next playlist go first.'
);

$simulation->playlist($a, 'A', 3);
$simulation->playlist($b, 'B', 3);
$run($settings($aab), 2);
$state = $simulation->data()['sequences'][$default];
$check($state['upcoming'] === [2] && $state['last'] === $a, 'Progress is stored per rule and advances only with confirmed playback.');
$repeat = ['event' => 'played', 'token' => '2', 'jingle_id' => 101, 'offset' => 1.0];
$simulation->planner->heartbeat($simulation->station, [], [$repeat]);
$check(
    $simulation->data()['sequences'][$default] === $state,
    'A repeated playback event does not take another turn.'
);
$changed = $settings($steps([[$b, 1], [$a, 1]]));
$simulation->state->update(
    $simulation->station->getRadioConfigDir(),
    static fn(array $data): array => ['settings' => $changed->toArray()] + $data
);
$simulation->planner->heartbeat($simulation->station, [], [['token' => '3'] + $repeat]);
$check(
    $simulation->data()['sequences'][$default] === $state,
    'A sweeper planned for an earlier sequence does not advance the new one.'
);
$next = $simulation->planner->plan($simulation->station, 4, '4', 0, 180, $simulation->timings);
$check(intdiv($next['jingle_id'], 100) === 2, 'A changed sequence starts from its first step.');

$run($settings($aab), 1);
$simulation->state->update($simulation->station->getRadioConfigDir(), static fn(array $data): array => [
    'plans' => [],
] + $data);
$simulation->planner->heartbeat($simulation->station, [], [['jingle_id' => 102] + $repeat]);
$check(
    $simulation->data()['sequences'][$default]['upcoming'] === [2],
    'Playback confirmed after the reservation ran out still takes its turn.'
);

// Requests ignore song spacing, so their sweeper must survive the release of blocked reservations.
$simulation->playlist($a, 'A', 4);
$simulation->playlist($b, 'B', 2);
$simulation->queue->requests = [2 => 7, 4 => 8];
$requests = new Settings(
    playlistIds: [$a],
    songsAfterSweeper: 1,
    songsAfterJingle: 0,
    swapForIntro: true,
    sweeperRoutes: [
        new SweeperRoute(SweeperRoute::DEFAULT, [$a]),
        new SweeperRoute(SweeperRoute::LISTENER_REQUEST, [$b]),
    ]
);
foreach ([1, 2] as $ahead) {
    $check(
        substr_count($run($requests, 6, $ahead), 'B') === 2,
        'Sweepers of rules that ignore song spacing keep their reservation.'
    );
}
echo $check->count . " sequence checks passed.\n";
