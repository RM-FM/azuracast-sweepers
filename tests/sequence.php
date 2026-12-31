<?php

declare(strict_types=1);

namespace App\Entity {
    final class Station
    {
        public object $backend_config;

        public function __construct(private string $directory)
        {
            $this->backend_config = (object)['autodj_queue_length' => 3];
        }

        public function getRadioConfigDir(): string
        {
            return $this->directory;
        }
    }
}

namespace Plugin\AzuracastSweepers\Service {
    use App\Entity\Station;

    final class Media
    {
        /** @var array<int, list<int>> */
        public array $playlists = [];
        public array $intros = [];

        public function sharedTracks(): array
        {
            return [];
        }

        public function jingles(Station $station, array $playlistIds): array
        {
            $ids = array_unique(array_merge(...array_values(array_intersect_key(
                $this->playlists,
                array_flip($playlistIds)
            ))));

            return array_map(static fn(int $id): object => (object)['id' => $id, 'path' => $id . '.mp3'], $ids);
        }

        public function jinglePlaylists(Station $station, array $playlistIds): array
        {
            $result = [];
            foreach (array_intersect_key($this->playlists, array_flip($playlistIds)) as $playlistId => $ids) {
                foreach ($ids as $id) {
                    $result[$id][] = $playlistId;
                }
            }

            return $result;
        }

        public function get(Station $station, int $id): object
        {
            return (object)['id' => $id, 'length' => 180.0];
        }

        public function intro(object $media): ?float
        {
            return $this->intros[$media->id] ?? 10.0;
        }

        public function uri(): string
        {
            return 'annotate:liq_cue_in="0",liq_cue_out="180":song';
        }

        public static function identity(object $media): array
        {
            return [$media->id];
        }
    }

    final class Schedule
    {
        public array $off = [];

        public function active(Station $station, array $ids): array
        {
            return array_values(array_diff($ids, $this->off));
        }
    }

    final class Queue
    {
        public array $rows = [];
        public array $requests = [];

        public static function length(): int
        {
            return 3;
        }

        public static function isExcluded(): bool
        {
            return false;
        }

        public function excludedNames(): array
        {
            return [];
        }

        public function excluded(): bool
        {
            return false;
        }

        public function queuedMedia(): array
        {
            return [];
        }

        public function blocked(): array
        {
            return [];
        }

        public function upcoming(): array
        {
            return $this->rows;
        }

        public function context(Station $station, string $token): array
        {
            return ['playlist_id' => 1, 'request_id' => $this->requests[$token] ?? null];
        }
    }

    final class PlaylistReplacement
    {
    }
}

namespace {
    use App\Entity\Station;
    use Plugin\AzuracastSweepers\Service\Arranger;
    use Plugin\AzuracastSweepers\Service\Media;
    use Plugin\AzuracastSweepers\Service\Planner;
    use Plugin\AzuracastSweepers\Service\PlaylistReplacement;
    use Plugin\AzuracastSweepers\Service\Queue;
    use Plugin\AzuracastSweepers\Service\Schedule;
    use Plugin\AzuracastSweepers\Service\State;
    use Plugin\AzuracastSweepers\ValueObject\Links;
    use Plugin\AzuracastSweepers\ValueObject\Sequence;
    use Plugin\AzuracastSweepers\ValueObject\Settings;
    use Plugin\AzuracastSweepers\ValueObject\SweeperRoute;
    use Plugin\AzuracastSweepers\ValueObject\Timing;

    require dirname(__DIR__) . '/vendor/autoload.php';

    $directory = sys_get_temp_dir() . '/sweepers-sequence-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $station = new Station($directory);
    $state = new State();
    $media = new Media();
    $queue = new Queue();
    $schedule = new Schedule();
    $planner = new Planner($state, $media, $queue, $schedule);
    $arranger = new Arranger($state, $media, $queue, $schedule, new PlaylistReplacement());
    $checks = 0;
    $check = static function (bool $condition, string $message) use (&$checks): void {
        ++$checks;
        if (!$condition) {
            throw new RuntimeException($message);
        }
    };
    $rejects = static function (callable $callback) use ($check): void {
        try {
            $callback();
        } catch (InvalidArgumentException) {
            $check(true, '');

            return;
        }
        $check(false, 'Invalid sequence was accepted.');
    };
    $steps = static fn(array $counts): array => array_map(
        static fn(array $step): array => ['playlist_id' => $step[0], 'count' => $step[1]],
        $counts
    );
    [$a, $b, $c] = [100, 200, 300];
    $names = [$a => 'A', $b => 'B', $c => 'C'];
    $pool = static fn(int $playlistId, int $size): array => range($playlistId + 1, $playlistId + $size);
    $settings = static fn(array $sequence, array $options = []): Settings => new Settings(...[
        'playlistIds' => array_values(array_unique(array_column($sequence, 'playlist_id'))),
        'songsAfterJingle' => 0,
        'songsAfterSweeper' => 0,
        'sweeperRoutes' => [new SweeperRoute(
            SweeperRoute::DEFAULT,
            array_values(array_unique(array_column($sequence, 'playlist_id'))),
            sequence: new Sequence($sequence)
        )],
        ...$options,
    ]);

    // Drives planner and arranger like the Liquidsoap module: before fetching a song it releases what spacing
    // forbids. The next song is fetched either before the current sweeper is heard, or, with a crossfade
    // reading ahead, after it while another song is already waiting.
    $run = static function (Settings $settings, int $songs, int $ahead = 1, ?callable $before = null) use (
        $state,
        $directory,
        $station,
        $media,
        $queue,
        $planner,
        $arranger,
        $names
    ): string {
        $state->update($directory, static fn(): array => ['settings' => $settings->toArray()]);
        $timings = [];
        foreach (array_merge(...array_values($media->playlists)) as $id) {
            $timings[$id] = Timing::fromArray(['cue_in' => 0, 'cue_out' => 3, 'cross_start_next' => 3], 3);
        }
        $timings[399] = Timing::fromArray(['cue_in' => 0, 'cue_out' => 9, 'cross_start_next' => 9], 9);
        $gap = [
            'songs_since_jingle' => 99, 'songs_since_sweeper' => 99, 'previous_song' => true, 'previous_clear' => true,
        ];
        $payloads = [];
        $events = [];
        $played = '';
        $fetched = 0;
        for ($song = 1; $song <= $songs; $song++) {
            if ($before !== null) {
                $before($song);
            }
            if ($song > $fetched) {
                $payloads[$song] = $planner->plan($station, $song, (string)$song, 0, 180, $timings);
                $fetched = $song;
            }
            $gap['songs_since_sweeper'] += $gap['previous_clear'] ? 1 : 0;
            $gap['previous_clear'] = true;
            $id = $payloads[$song]['jingle_id'];
            $plays = $id > 0 && ($gap['songs_since_sweeper'] >= $settings->songsAfterSweeper
                || !$payloads[$song]['follow_spacing']);
            $events[] = ['event' => 'start', 'token' => (string)$song, 'media_id' => (string)$song,
                'detail' => $id === 0 ? 'none' : ($plays ? 'scheduled' : 'after_sweeper')];
            if ($id > 0 && !$plays) {
                $events[] = ['event' => 'release', 'token' => (string)$song, 'detail' => 'after_sweeper'];
            }
            foreach ($ahead === 1 ? ['fetch', 'play'] : ['play', 'fetch'] as $step) {
                if ($step === 'play') {
                    if ($plays) {
                        $events[] = ['event' => 'played', 'token' => (string)$song, 'jingle_id' => $id, 'offset' => 1.0];
                        $played .= $names[intdiv($id, 100) * 100];
                        if ($payloads[$song]['counts_for_spacing']) {
                            $gap = ['songs_since_sweeper' => 0, 'previous_clear' => false] + $gap;
                        }
                    }
                    continue;
                }
                while ($fetched < $song + $ahead) {
                    $queue->rows = [];
                    for ($row = $song + 1; $row <= $fetched + 1; $row++) {
                        $queue->rows[] = [
                            'id' => $row, 'sent' => $row <= $fetched, 'media_id' => $row, 'playlist_id' => 1,
                            'request_id' => $queue->requests[$row] ?? null, 'playlist_chain' => [],
                            'is_jingle' => false, 'playlist_order' => 'shuffle',
                        ];
                    }
                    $released = $arranger->arrange($station, $gap, (string)$song, $timings, 5, true)['released'] ?? [];
                    if ($released !== []) {
                        foreach ($released as $token) {
                            $events[] = ['event' => 'release', 'token' => $token];
                            $payloads[(int)$token]['jingle_id'] = 0;
                            $plays = $plays && $token !== (string)$song;
                        }
                        $planner->heartbeat($station, [], $events);
                        $events = [];
                    }
                    $fetched++;
                    $payloads[$fetched] = $planner->plan($station, $fetched, (string)$fetched, 0, 180, $timings);
                }
            }
            unset($payloads[$song]);
            $planner->heartbeat($station, array_map('strval', array_keys($payloads)), $events);
            $events = [];
        }

        return $played;
    };

    try {
        $sequence = new Sequence($steps([[$a, 2], [$b, 1]]));
        $check(
            Sequence::fromArray($sequence->toArray())->toArray() === $sequence->toArray()
                && !(new Sequence())->enabled() && $sequence->enabled(),
            'Sequence steps round trip; without steps the playlists share one rotation.'
        );
        $check(
            array_keys($sequence->due([0], [$a, $b])) === [1, 2] && array_keys($sequence->due([0, 1, 2], [$a, $b])) === [0, 1, 2],
            'Played turns are skipped until the round is complete.'
        );
        $check(
            array_keys($sequence->due([0, 1], [$a])) === [0, 1],
            'A round is complete when only turns of inactive playlists are left.'
        );
        $check(
            $sequence->take([0, 1], 2, [$a, $b]) === [0, 1, 2] && $sequence->take([0, 1, 2], 0, [$a, $b]) === [0]
                && $sequence->take([0, 1], 0, [$a, $b]) === [0, 1],
            'A turn from the next round neither completes nor resets a round that still has open turns.'
        );
        foreach ([
            'A', [['playlist_id' => 0, 'count' => 1]], [['playlist_id' => 1, 'count' => 0]],
            [['playlist_id' => 1, 'count' => 21]], [['playlist_id' => '1', 'count' => 1]], [['count' => 1]], ['x'],
            ['a' => ['playlist_id' => 1, 'count' => 1]], array_fill(0, 51, ['playlist_id' => 1, 'count' => 1]),
        ] as $invalid) {
            $rejects(static fn() => Sequence::fromArray($invalid));
        }
        foreach ([[$a], [$a, $b, $c]] as $playlistIds) {
            $rejects(static fn() => new SweeperRoute('playlist:12', $playlistIds, sequence: $sequence));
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

        $media->playlists = [$a => $pool($a, 6), $b => $pool($b, 3)];
        foreach ([1, 2] as $ahead) {
            $check($run($settings($steps([[$a, 2], [$b, 1]])), 12, $ahead) === 'AABAABAABAAB', 'Playlists take turns in order.');
            foreach ([1, 2] as $spacing) {
                $played = $run($settings($steps([[$a, 2], [$b, 1]]), ['songsAfterSweeper' => $spacing]), 24, $ahead);
                $check(
                    strlen($played) >= 8 && str_starts_with(str_repeat('AAB', 9), $played),
                    'Reservations cancelled by song spacing do not use up a turn: ' . $played
                );
            }
        }
        $check($run($settings($steps([[$a, 1], [$b, 1], [$a, 2]])), 8) === 'ABAAABAA', 'A playlist may have several turns.');

        $media->playlists[$b] = [201];
        $check(
            $run($settings($steps([[$a, 2], [$b, 1]]), ['sweeperGap' => 3]), 11) === 'AABAAABAAAB',
            'The repeat rule outranks the sequence; the waiting playlist plays as soon as it may.'
        );

        $media->playlists = [$a => $pool($a, 6), $b => $pool($b, 3), $c => [301, 302]];
        $played = $run($settings($steps([[$a, 2], [$b, 1], [$c, 1]])), 20, 1, static function (int $song) use ($schedule, $c): void {
            $schedule->off = $song >= 5 && $song < 13 ? [] : [$c];
        });
        $check(
            str_starts_with($played, 'AABAABC') && str_ends_with($played, 'AABAAB') && substr_count($played, 'C') === 2,
            'Turns of a scheduled playlist are played only in its time slot: ' . $played
        );
        $schedule->off = [];

        $media->playlists = [$a => $pool($a, 6), $c => [399]];
        $media->intros = array_fill(1, 4, 5.0);
        $check(
            $run($settings($steps([[$a, 1], [$c, 1]]), ['sweeperGap' => 0]), 8) === 'AAAACACA',
            'Another playlist fills in while no sweeper of the due one fits; its turn stays open.'
        );
        $media->intros = [];

        $media->playlists = [$a => [101], $b => [201]];
        $linked = $settings($steps([[$a, 1], [$b, 1]]), [
            'sweeperGap' => 0, 'links' => new Links([['name' => 'Station', 'media_ids' => [101, 999]]]),
        ]);
        $now = microtime(true);
        $state->update($directory, static fn(): array => [
            'settings' => $linked->toArray(), 'history' => [999 => $now - 10],
            'log' => [['at' => $now - 60, 'result' => 'played', 'jingle_id' => 201]],
        ]);
        $timings = array_fill_keys([101, 201], Timing::fromArray(['cue_in' => 0, 'cue_out' => 3, 'cross_start_next' => 3], 3));
        $check(
            $planner->plan($station, 1, '1', 0, 180, $timings)['jingle_id'] === 201,
            'A sweeper whose linked jingle was just heard lets the next playlist go first.'
        );

        $media->playlists = [$a => $pool($a, 3), $b => $pool($b, 3)];
        $first = $settings($steps([[$a, 2], [$b, 1]]));
        $run($first, 2);
        $taken = $state->read($directory)['sequences'][SweeperRoute::DEFAULT]['taken'];
        $check($taken === [0, 1], 'Progress is stored per rule and advances only with confirmed playback.');
        $planner->heartbeat($station, [], [['event' => 'played', 'token' => '2', 'jingle_id' => 101, 'offset' => 1.0]]);
        $check(
            $state->read($directory)['sequences'][SweeperRoute::DEFAULT]['taken'] === $taken,
            'A repeated playback event does not take another turn.'
        );
        $changed = $settings($steps([[$b, 1], [$a, 1]]));
        $state->update($directory, static fn(array $data): array => ['settings' => $changed->toArray()] + $data);
        $planner->heartbeat($station, [], [['event' => 'played', 'token' => '3', 'jingle_id' => 201, 'offset' => 1.0]]);
        $check(
            $state->read($directory)['sequences'][SweeperRoute::DEFAULT]['taken'] === $taken,
            'A sweeper planned for an earlier sequence does not advance the new one.'
        );
        $check(
            intdiv($planner->plan($station, 4, '4', 0, 180, array_fill_keys(
                [...$pool($a, 3), ...$pool($b, 3)],
                $timings[101]
            ))['jingle_id'], 100) === 2,
            'A changed sequence starts from its first step.'
        );

        // Requests ignore song spacing, so their sweeper must survive the release of blocked reservations.
        $media->playlists = [$a => $pool($a, 4), $b => $pool($b, 2)];
        $queue->requests = [2 => 7, 4 => 8];
        $requests = new Settings(
            playlistIds: [$a],
            songsAfterSweeper: 1,
            songsAfterJingle: 0,
            swapForIntro: true,
            sweeperRoutes: [new SweeperRoute(SweeperRoute::DEFAULT, [$a]), new SweeperRoute(SweeperRoute::LISTENER_REQUEST, [$b])]
        );
        foreach ([1, 2] as $ahead) {
            $check(
                substr_count($run($requests, 6, $ahead), 'B') === 2,
                'Sweepers of rules that ignore song spacing keep their reservation.'
            );
        }
        echo $checks . " sequence checks passed.\n";
    } finally {
        foreach (glob($directory . '/*') as $path) {
            unlink($path);
        }
        rmdir($directory);
    }
}
