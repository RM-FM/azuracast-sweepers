<?php

declare(strict_types=1);

namespace Plugin\AzuracastSweepers\Service;

use App\Entity\Station;
use App\Entity\StationPlaylist;
use App\Radio\AutoDJ\Scheduler;
use DateTimeImmutable;
use DateTimeZone;
use Plugin\AzuracastSweepers\ValueObject\SweeperRoute;
use Plugin\AzuracastSweepers\ValueObject\Turns;

final readonly class Schedule
{
    public function __construct(
        private Media $media,
        private Scheduler $scheduler
    ) {
    }

    /**
     * @param list<int> $ids
     * @return list<int> Enabled sweeper playlists scheduled now; playlists without a schedule always are.
     */
    public function active(Station $station, array $ids): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // Without special rules AzuraCast only reads the schedule and never resets playlist queues.
        return self::filter(
            $this->media->sweeperPlaylists($station, $ids),
            fn(StationPlaylist $playlist): bool => $this->scheduler->isPlaylistScheduledToPlayNow($playlist, $now, true)
        );
    }

    /**
     * @param list<int> $active The rule's active playlists.
     * @return list<int> Those that may play next: in a sequence, a playlist with a schedule never follows itself
     *     unless the sequence says so.
     */
    public function playable(Station $station, SweeperRoute $route, array $active, array $data): array
    {
        $resting = $route->sequence->enabled()
            ? $route->sequence->resting(Turns::state($data, $route, $active), $active) : null;

        return $resting !== null && $this->timed($station, $resting)
            ? array_values(array_diff($active, [$resting])) : $active;
    }

    public function timed(Station $station, int $id): bool
    {
        return array_any(
            $this->media->sweeperPlaylists($station, [$id]),
            static fn(StationPlaylist $playlist): bool => $playlist->schedule_items->count() > 0
        );
    }

    /**
     * @param iterable<object{id: int, is_enabled: bool}> $playlists
     * @param callable(object): bool $scheduled
     * @return list<int>
     */
    public static function filter(iterable $playlists, callable $scheduled): array
    {
        $active = [];
        foreach ($playlists as $playlist) {
            if ($playlist->is_enabled && $scheduled($playlist)) {
                $active[] = $playlist->id;
            }
        }

        return $active;
    }
}
