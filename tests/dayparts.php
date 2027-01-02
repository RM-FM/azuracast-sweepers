<?php

declare(strict_types=1);

use Plugin\AzuracastSweepers\ValueObject\Links;
use Plugin\AzuracastSweepers\ValueObject\Sequence;
use Plugin\AzuracastSweepers\ValueObject\Settings;
use Plugin\AzuracastSweepers\ValueObject\SweeperRoute;

require __DIR__ . '/simulation.php';

// One sequence with a playlist for the morning on every second turn and a seasonal one that ends.
$check = new Checks();
$simulation = new Simulation(sys_get_temp_dir() . '/sweepers-dayparts-' . bin2hex(random_bytes(6)));
[$standard, $seasonal, $channel, $morning, $request] = [100, 200, 300, 400, 500];
$weekdays = [1, 2, 3, 4, 5];
$order = [$standard, $morning, $seasonal, $morning, $channel, $morning, $seasonal, $morning];
$configure = static fn(array $order, array $options = [], bool $preRoll = false): Settings => new Settings(...[
    'playlistIds' => array_values(array_unique($order)),
    'songsAfterJingle' => 0,
    'songsAfterSweeper' => 0,
    'sweeperRoutes' => [
        new SweeperRoute(
            SweeperRoute::DEFAULT,
            array_values(array_unique($order)),
            $preRoll,
            sequence: new Sequence(array_map(
                static fn(int $id): array => ['playlist_id' => $id, 'count' => 1],
                $order
            ))
        ),
        new SweeperRoute(SweeperRoute::LISTENER_REQUEST, [$request]),
    ],
    ...$options,
]);
$settings = static fn(array $options = []): Settings => $configure($order, $options);
$library = static function () use ($simulation, $standard, $seasonal, $channel, $morning, $request, $weekdays): void {
    $simulation->playlist($standard, 'S', 6);
    $simulation->playlist($seasonal, 'N', 5, [new Window(0, 2359, endDate: '2027-01-08')]);
    $simulation->playlist($channel, 'K', 9);
    $simulation->playlist($morning, 'M', 4, [new Window(500, 900, $weekdays)]);
    $simulation->playlist($request, 'R', 3);
    $simulation->media->intros = $simulation->queue->requests = [];
};
// Whether the sweepers heard are an uninterrupted part of this round, leaving some playlists out.
$follows = static function (string $played, string $round, array $without = []): bool {
    $regular = str_replace($without, '', $played);

    return $regular !== '' && str_contains(str_repeat($round, strlen($regular)), $regular);
};
$everySecond = static fn(string $played): bool => preg_match('/^[SNK]{0,2}(M[SNK])*M?$/', $played) === 1;

foreach ([1, 2] as $ahead) {
    foreach ([0, 1] as $spacing) {
        $options = ['songsAfterSweeper' => $spacing];
        $case = ' (ahead ' . $ahead . ', spacing ' . $spacing . '): ';
        $library();

        // A weekday while the seasonal playlist is active.
        $simulation->start($settings($options), '2027-01-07 03:45');
        $simulation->until('2027-01-07 10:00', $ahead);
        $all = $simulation->between('2027-01-07 00:00', '2027-01-07 23:59');
        $night = $simulation->between('2027-01-07 00:00', '2027-01-07 05:00');
        $inside = $simulation->between('2027-01-07 05:00', '2027-01-07 09:00');
        $after = $simulation->between('2027-01-07 09:00', '2027-01-07 12:00');
        $check($follows($night, 'SNKN'), 'Before the time slot its turns are skipped' . $case . $night);
        $check($inside[0] !== 'M', 'The time slot starts with another playlist' . $case . $inside);
        $check(
            $everySecond($inside) && $follows(substr($inside, 2), 'SMNMKMNM'),
            'The full round plays in the time slot' . $case . $inside
        );
        $check($follows($after, 'SNKN', ['M']), 'The sequence continues after the time slot' . $case . $after);
        $check(!str_contains(substr($after, 2), 'M'), 'Only prepared sweepers outlive the slot' . $case . $after);
        $check($follows($all, 'SNKN', ['M']), 'The other playlists keep their order throughout' . $case . $all);
        $check(!str_contains($all, 'MM'), 'No turns are made up for' . $case . $all);

        // The seasonal playlist ends at midnight before a weekend.
        $simulation->start($settings($options), '2027-01-08 21:02');
        $simulation->until('2027-01-09 06:30', $ahead);
        $friday = $simulation->between('2027-01-08 21:00', '2027-01-08 23:59');
        $saturday = $simulation->between('2027-01-09 00:20', '2027-01-09 06:30');
        $check($follows($friday, 'SNKN'), 'Daytime round' . $case . $friday);
        $check($follows($saturday, 'SK'), 'Ended and weekday playlists drop out' . $case . $saturday);

        // The first Monday without the seasonal playlist.
        $simulation->start($settings($options), '2027-01-11 04:03');
        $simulation->until('2027-01-11 09:40', $ahead);
        $all = $simulation->between('2027-01-11 00:00', '2027-01-11 23:59');
        $inside = $simulation->between('2027-01-11 05:00', '2027-01-11 09:00');
        $check(
            $follows($all, 'SK', ['M']) && $everySecond($inside) && $follows(substr($inside, 2), 'SMKM'),
            'Turns meeting without the seasonal playlist are joined' . $case . $all
        );

        // The time slot follows station time on both sides of the clock change.
        foreach (['2027-03-26', '2027-03-29'] as $day) {
            $simulation->start($settings($options), $day . ' 04:25');
            $simulation->until($day . ' 06:00', $ahead);
            $early = $simulation->between($day . ' 04:00', $day . ' 05:00');
            $inside = $simulation->between($day . ' 05:00', $day . ' 06:30');
            $check(
                !str_contains($early, 'M') && $everySecond($inside) && str_contains(substr($inside, 0, 3), 'M'),
                'The slot starts at station time on ' . $day . $case . $early . '|' . $inside
            );
        }
    }
}

// Cancelled sweepers, whatever the reason, never put two of a scheduled playlist next to each other.
foreach ([1, 2] as $ahead) {
    foreach (['skipped', 'jingle_follows', 'live'] as $reason) {
        foreach ([3, 4, 5, 7] as $every) {
            $library();
            $simulation->start($settings(), '2027-01-07 05:01');
            $played = $simulation->play(50, $ahead, static fn(int $song): ?string => $song % $every === 0 ? $reason : null);
            $check(
                !preg_match('/MM|NN|[SNK]{3}/', $played),
                'Cancelled: ' . $reason . ' every ' . $every . ' songs, ahead ' . $ahead . ': ' . $played
            );
        }
    }
}
$library();
$simulation->start($settings(), '2027-01-07 05:01');
$simulation->play(7, 2, static fn(int $song): ?string => $song % 3 === 0 ? 'skipped' : null);
$check(
    in_array('playlist_repeat', array_column($simulation->data()['log'], 'result'), true),
    'A sweeper left without another playlist before it is withdrawn with its own reason.'
);

// Without a suitable sweeper the sequence continues, and nothing is made up for afterwards.
$library();
$simulation->playlist($morning, 'M', 4, [new Window(500, 900, $weekdays)], 6.0);
$simulation->media->intros = array_fill(5, 12, 5.0);
$simulation->start($settings(), '2027-01-07 05:01');
$played = $simulation->play(40);
$check(
    strlen($played) === 40 && $follows($played, 'SNKN', ['M']) && !str_contains(substr($played, 4, 12), 'M')
        && $everySecond(substr($played, 16)),
    'Songs whose intro is too short get the next other sweeper: ' . $played
);
foreach ([0 => 'an empty playlist', 1 => 'a playlist blocked by the repeat rule'] as $size => $case) {
    $library();
    $simulation->playlist($morning, 'M', $size, [new Window(500, 900, $weekdays)]);
    $simulation->start($settings(['sweeperGap' => 5]), '2027-01-07 05:01');
    $played = $simulation->play(40);
    $check(
        strlen($played) === 40 && $follows($played, 'SNKN', ['M']) && !str_contains($played, 'MM')
            && substr_count($played, 'M') === ($size === 0 ? 0 : 7),
        'The sequence keeps playing with ' . $case . ': ' . $played
    );
}
$library();
$simulation->playlist($channel, 'K', 9, [], 6.0);
$simulation->media->intros = array_fill(4, 3, 5.0);
$simulation->start($settings(), '2027-01-07 05:01');
$played = $simulation->play(30);
$check(
    strlen($played) === 30 && $everySecond($played),
    'Another playlist standing in leaves the every-second turns in place: ' . $played
);
$library();
$simulation->playlist($standard, 'S', 0);
$simulation->playlist($seasonal, 'N', 0);
$simulation->playlist($channel, 'K', 1);
$simulation->start($settings(['sweeperGap' => 5]), '2027-01-07 05:01');
$played = $simulation->play(20);
$check($played === str_repeat('MK', 10), 'A single other sweeper still alternates: ' . $played);
$simulation->playlist($channel, 'K', 1, [], 30.0);
$simulation->start($settings(), '2027-01-07 05:01');
$played = $simulation->play(20);
$check($played === 'M', 'A scheduled playlist does not fill in for itself: ' . $played);
$simulation->media->playlists[$standard]->is_enabled = false;
$simulation->media->playlists[$seasonal]->is_enabled = false;
$simulation->media->playlists[$channel]->is_enabled = false;
$simulation->start($settings(), '2027-01-07 05:01');
$check($simulation->play(5) === 'MMMMM', 'The only active playlist plays every turn.');

// A linked jingle that was just heard holds back its sweepers like in any other rule.
$library();
$simulation->start($settings(['links' => new Links([
    ['name' => 'Morning', 'media_ids' => [401, 402, 403, 404, 999]],
])]), '2027-01-07 05:01');
$simulation->play(4);
$simulation->planner->heartbeat($simulation->station, [], [[
    'event' => 'start', 'token' => '900', 'detail' => 'jingle', 'media_id' => '999', 'at' => $simulation->at(),
]]);
$played = $simulation->play(6);
$check($played === 'KNMSMN', 'Linked tracks keep their priority over the sequence: ' . $played);

// Pre-roll changes where a sweeper starts, not whose turn it is.
$library();
$simulation->media->intros = array_fill(1, 24, 0.0);
$simulation->start($configure($order, preRoll: true), '2027-01-07 05:01');
$played = $simulation->play(20);
$check(strlen($played) === 20 && $follows($played, 'SMNMKMNM'), 'Songs without an intro use pre-roll: ' . $played);

// Song matching looks for a song that fits whichever sweeper may play next.
$library();
foreach ([$standard, $seasonal, $channel] as $id) {
    $simulation->playlist($id, 'P', 3, [], 6.0);
}
$simulation->media->intros = [51 => 5.0];
$simulation->queue->rows = array_map(static fn(int $id): array => [
    'id' => $id, 'sent' => false, 'media_id' => $id, 'playlist_id' => 1, 'request_id' => null,
    'playlist_chain' => [], 'is_jingle' => false, 'playlist_order' => 'shuffle',
], [51, 52]);
$gap = ['songs_since_jingle' => 9, 'songs_since_sweeper' => 9, 'previous_song' => true, 'previous_clear' => true];
foreach ([[[1, 2], $standard, ''], [[2, 3], $morning, '52']] as [$upcoming, $last, $moved]) {
    $matching = $settings(['swapForIntro' => true]);
    $simulation->start($matching, '2027-01-07 06:00');
    $simulation->state->update($simulation->station->getRadioConfigDir(), static fn(array $data): array => [
        'sequences' => [SweeperRoute::DEFAULT => [
            'steps' => $matching->sweeperRoutes[0]->sequence->toArray(), 'upcoming' => $upcoming, 'last' => $last,
        ]],
    ] + $data);
    $check(
        $simulation->arranger->arrange($simulation->station, $gap, '50', $simulation->timings, 5)['moved'] === $moved,
        'A song is moved only if no playlist that may play next has a fitting sweeper.'
    );
}

// Requests have their own rule and neither take nor shift a turn.
$library();
$simulation->queue->requests = array_fill_keys(range(3, 60, 5), 7);
$simulation->start($settings(), '2027-01-07 05:01');
$played = $simulation->play(50, 2);
$check(
    substr_count($played, 'R') === 10 && $follows($played, 'SMNMKMNM', ['R']),
    'Listener requests leave the sequence alone: ' . $played
);

// A restart keeps the position although prepared sweepers are lost.
foreach ([1, 2] as $ahead) {
    foreach ([6, 7] as $songs) {
        $library();
        $simulation->start($settings(), '2027-01-07 05:01');
        $played = $simulation->play($songs, $ahead);
        $simulation->restart();
        $played .= $simulation->play(20, $ahead);
        $check($follows($played, 'SMNMKMNM'), 'The saved position survives a restart: ' . $played);
    }
}

// The last turn may be left out; then two other playlists meet once per round.
$library();
$simulation->start($configure(array_slice($order, 0, -1)), '2027-01-07 05:01');
$played = $simulation->play(21);
$check($played === str_repeat('SMNMKMN', 3), 'A round may end without the morning playlist: ' . $played);
echo $check->count . " daypart checks passed.\n";
