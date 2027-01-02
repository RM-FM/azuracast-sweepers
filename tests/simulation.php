<?php

declare(strict_types=1);

// Drives the real planner, arranger, schedule and state the way the Liquidsoap module does, on a simulated clock.

namespace App\Entity {
    use Doctrine\Common\Collections\ArrayCollection;

    final class Station
    {
        public object $backend_config;
        public string $timezone = 'Europe/Berlin';

        public function __construct(private string $directory)
        {
            $this->backend_config = (object)['autodj_queue_length' => 3];
        }

        public function getRadioConfigDir(): string
        {
            return $this->directory;
        }
    }

    final class StationPlaylist
    {
        public bool $is_enabled = true;
        /** @var ArrayCollection<int, \Window> */
        public ArrayCollection $schedule_items;

        /**
         * @param list<int> $media
         */
        public function __construct(public int $id, public string $name, public array $media, array $windows = [])
        {
            $this->schedule_items = new ArrayCollection($windows);
        }
    }
}

namespace App\Radio\AutoDJ {
    use App\Entity\StationPlaylist;

    final class Scheduler
    {
        public float $now = 0.0;
        public \DateTimeZone $timezone;

        public function isPlaylistScheduledToPlayNow(
            StationPlaylist $playlist,
            \DateTimeImmutable $now,
            bool $excludeSpecialRules = false
        ): bool {
            $time = new \DateTimeImmutable('@' . (int)$this->now);

            return $excludeSpecialRules && ($playlist->schedule_items->isEmpty() || $playlist->schedule_items->exists(
                fn(int $key, \Window $window): bool => $window->contains($time, $this->timezone)
            ));
        }
    }
}

namespace Plugin\AzuracastSweepers\Service {
    use App\Entity\Station;
    use App\Entity\StationPlaylist;

    final class Media
    {
        /** @var array<int, StationPlaylist> */
        public array $playlists = [];
        public array $intros = [];

        public function sharedTracks(): array
        {
            return [];
        }

        public function sweeperPlaylists(Station $station, array $ids): array
        {
            return array_values(array_intersect_key($this->playlists, array_flip($ids)));
        }

        public function jingles(Station $station, array $playlistIds): array
        {
            return array_map(
                static fn(int $id): object => (object)['id' => $id, 'path' => $id . '.mp3'],
                array_keys($this->jinglePlaylists($station, $playlistIds))
            );
        }

        public function jinglePlaylists(Station $station, array $playlistIds): array
        {
            $result = [];
            foreach ($this->sweeperPlaylists($station, $playlistIds) as $playlist) {
                foreach ($playlist->media as $id) {
                    $result[$id][] = $playlist->id;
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

        public function exchange(): bool
        {
            return true;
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
    use App\Entity\StationPlaylist;
    use App\Radio\AutoDJ\Scheduler;
    use Plugin\AzuracastSweepers\Service\Arranger;
    use Plugin\AzuracastSweepers\Service\Media;
    use Plugin\AzuracastSweepers\Service\Planner;
    use Plugin\AzuracastSweepers\Service\PlaylistReplacement;
    use Plugin\AzuracastSweepers\Service\Queue;
    use Plugin\AzuracastSweepers\Service\Schedule;
    use Plugin\AzuracastSweepers\Service\State;
    use Plugin\AzuracastSweepers\ValueObject\Settings;
    use Plugin\AzuracastSweepers\ValueObject\Timing;

    require __DIR__ . '/windows.php';
    require dirname(__DIR__) . '/vendor/autoload.php';

    final class Simulation
    {
        public const int SONG_SECONDS = 240;
        // Sweepers of this length need a longer intro than the default song has.
        public const float LONG_SWEEPER = 30.0;

        public readonly Station $station;
        public readonly State $state;
        public readonly Media $media;
        public readonly Queue $queue;
        public readonly Scheduler $scheduler;
        public readonly Schedule $schedule;
        public Planner $planner;
        public Arranger $arranger;
        /** @var array<int, Timing> */
        public array $timings = [];
        /** @var list<array{song: int, playlist: string, media: int, at: float}> */
        public array $heard = [];

        // Playback is reported in the recent past, because the planner rejects future events.
        private float $shift = 0.0;
        private int $song = 0;
        private int $fetched = 0;
        private array $gap;
        private array $payloads = [];
        private array $events = [];

        public function __construct(private readonly string $directory)
        {
            mkdir($directory);
            $this->station = new Station($directory);
            $this->state = new State();
            $this->media = new Media();
            $this->queue = new Queue();
            $this->scheduler = new Scheduler();
            $this->scheduler->timezone = new DateTimeZone($this->station->timezone);
            $this->schedule = new Schedule($this->media, $this->scheduler);
            $this->connect();
        }

        public function __destruct()
        {
            array_map(unlink(...), glob($this->directory . '/*'));
            rmdir($this->directory);
        }

        /**
         * @param list<Window> $windows
         */
        public function playlist(int $id, string $name, int $sweepers, array $windows = [], float $length = 3.0): void
        {
            $ids = $sweepers === 0 ? [] : range($id + 1, $id + $sweepers);
            $this->media->playlists[$id] = new StationPlaylist($id, $name, $ids, $windows);
            foreach ($ids as $mediaId) {
                $this->timings[$mediaId] = Timing::fromArray(
                    ['cue_in' => 0, 'cue_out' => $length, 'cross_start_next' => $length],
                    $length
                );
            }
        }

        public function start(Settings $settings, string $from = '2027-01-07 12:00'): void
        {
            $this->state->update($this->directory, static fn(): array => ['settings' => $settings->toArray()]);
            $this->scheduler->now = (float)(new DateTimeImmutable($from, $this->scheduler->timezone))->getTimestamp();
            $this->shift = $this->scheduler->now - time() + 6 * 86400;
            $this->song = $this->fetched = 0;
            $this->payloads = $this->events = $this->heard = [];
            $this->gap = [
                'songs_since_jingle' => 99, 'songs_since_sweeper' => 99,
                'previous_song' => true, 'previous_clear' => true,
            ];
        }

        public function until(string $to, int $ahead = 1, ?callable $cancel = null): string
        {
            $end = (new DateTimeImmutable($to, $this->scheduler->timezone))->getTimestamp();

            return $this->play((int)ceil(($end - $this->scheduler->now) / self::SONG_SECONDS), $ahead, $cancel);
        }

        /**
         * @param int $ahead 1 fetches the next song before the current sweeper is heard; 2 fetches after it, with
         *     another song already waiting, as a crossfade that reads ahead does.
         * @param ?callable(int): ?string $cancel Reason to drop the sweeper prepared for a song when it starts.
         * @return string Playlist names of the sweepers heard.
         */
        public function play(int $songs, int $ahead = 1, ?callable $cancel = null): string
        {
            $first = count($this->heard);
            while ($songs-- > 0) {
                $song = ++$this->song;
                $started = $this->scheduler->now;
                if ($song > $this->fetched) {
                    $this->fetch($song);
                }
                $id = $this->begin($song, $cancel === null ? null : $cancel($song));
                if ($ahead === 1) {
                    $id = $this->fetchAhead($song, 1) ? 0 : $id;
                }
                $this->scheduler->now = $started + 10;
                if ($id > 0) {
                    $this->hear($song, $id);
                }
                unset($this->payloads[$song]);
                $this->heartbeat();
                if ($ahead > 1) {
                    $this->scheduler->now = $started + self::SONG_SECONDS - 15;
                    $this->fetchAhead($song, $ahead);
                }
                $this->scheduler->now = $started + self::SONG_SECONDS;
            }

            return implode('', array_column(array_slice($this->heard, $first), 'playlist'));
        }

        // A new module has lost its prepared sweepers; the server's reservations run out.
        public function restart(): void
        {
            $this->connect();
            $this->payloads = $this->events = [];
            $this->fetched = $this->song;
            $this->state->update($this->directory, static function (array $data): array {
                $data['plans'] = array_map(
                    static fn(array $plan): array => ['expires_at' => time() - 1] + $plan,
                    $data['plans'] ?? []
                );

                return $data;
            });
        }

        /**
         * @return string Sweepers heard between two station times, by playlist name.
         */
        public function between(string $from, string $to): string
        {
            $from = (new DateTimeImmutable($from, $this->scheduler->timezone))->getTimestamp();
            $to = (new DateTimeImmutable($to, $this->scheduler->timezone))->getTimestamp();

            return implode('', array_column(array_filter(
                $this->heard,
                static fn(array $entry): bool => $entry['at'] >= $from && $entry['at'] < $to
            ), 'playlist'));
        }

        public function data(): array
        {
            return $this->state->read($this->directory);
        }

        private function connect(): void
        {
            $this->planner = new Planner($this->state, $this->media, $this->queue, $this->schedule);
            $this->arranger = new Arranger(
                $this->state,
                $this->media,
                $this->queue,
                $this->schedule,
                new PlaylistReplacement()
            );
        }

        private function settings(): Settings
        {
            return Settings::fromArray($this->data()['settings']);
        }

        public function at(): float
        {
            return $this->scheduler->now - $this->shift;
        }

        private function begin(int $song, ?string $cancelled): int
        {
            $this->gap['songs_since_sweeper'] += $this->gap['previous_clear'] ? 1 : 0;
            $this->gap['previous_clear'] = true;
            $id = $this->payloads[$song]['jingle_id'];
            $outcome = match (true) {
                $id === 0 => 'none',
                $cancelled !== null => $cancelled,
                $this->payloads[$song]['follow_spacing']
                    && $this->gap['songs_since_sweeper'] < $this->settings()->songsAfterSweeper => 'after_sweeper',
                default => 'scheduled',
            };
            $this->report('start', $song, $outcome, ['media_id' => (string)$song]);
            if ($id > 0 && $outcome !== 'scheduled') {
                $this->report('release', $song, $outcome);
                $this->heartbeat();

                return 0;
            }

            return $id;
        }

        private function hear(int $song, int $id): void
        {
            $this->report('played', $song, '', ['jingle_id' => $id, 'offset' => 1.0]);
            $playlist = $this->media->playlists[intdiv($id, 100) * 100];
            $this->heard[] = [
                'song' => $song, 'playlist' => $playlist->name, 'media' => $id, 'at' => $this->scheduler->now,
            ];
            if ($this->payloads[$song]['counts_for_spacing']) {
                $this->gap = ['songs_since_sweeper' => 0, 'previous_clear' => false] + $this->gap;
            }
        }

        /**
         * @return bool Whether the current song's own sweeper was released.
         */
        private function fetchAhead(int $song, int $ahead): bool
        {
            $dropped = false;
            while ($this->fetched < $song + $ahead) {
                $this->queue->rows = [];
                for ($row = $song + 1; $row <= $this->fetched + 1; $row++) {
                    $this->queue->rows[] = [
                        'id' => $row, 'sent' => $row <= $this->fetched, 'media_id' => $row, 'playlist_id' => 1,
                        'request_id' => $this->queue->requests[$row] ?? null, 'playlist_chain' => [],
                        'is_jingle' => false, 'playlist_order' => 'shuffle',
                    ];
                }
                $arranged = $this->arranger->arrange(
                    $this->station,
                    $this->gap,
                    (string)$song,
                    $this->timings,
                    5,
                    true
                );
                foreach ($arranged['released'] ?? [] as $token) {
                    $this->report('release', (int)$token);
                    $this->payloads[(int)$token]['jingle_id'] = 0;
                    $dropped = $dropped || $token === (string)$song;
                }
                if (isset($arranged['released'])) {
                    $this->heartbeat();
                }
                $this->fetch($this->fetched + 1);
            }

            return $dropped;
        }

        private function fetch(int $song): void
        {
            $this->payloads[$song] = $this->planner->plan(
                $this->station,
                $song,
                (string)$song,
                0,
                180,
                $this->timings
            );
            $this->fetched = $song;
        }

        private function report(string $event, int $song, string $detail = '', array $extra = []): void
        {
            $this->events[] = [
                'event' => $event, 'token' => (string)$song, 'detail' => $detail, 'at' => $this->at(), ...$extra,
            ];
        }

        private function heartbeat(): void
        {
            $tokens = array_map(strval(...), array_keys(array_filter(
                $this->payloads,
                static fn(array $payload): bool => $payload['jingle_id'] > 0
            )));
            $blocked = $this->planner->heartbeat($this->station, $tokens, $this->events)['blocked'];
            $this->events = [];
            foreach ($blocked as $token) {
                $this->payloads[(int)$token]['jingle_id'] = 0;
                $this->report('release', (int)$token, 'jingle_follows');
            }
            if ($blocked !== []) {
                $this->heartbeat();
            }
        }
    }

    final class Checks
    {
        public int $count = 0;

        public function __invoke(bool $condition, string $message): void
        {
            ++$this->count;
            if (!$condition) {
                throw new RuntimeException($message);
            }
        }

        public function rejects(callable $callback, string $message): void
        {
            try {
                $callback();
            } catch (InvalidArgumentException) {
                $this(true, $message);

                return;
            }
            $this(false, $message);
        }
    }
}
