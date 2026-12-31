<?php

declare(strict_types=1);

namespace Plugin\AzuracastSweepers\ValueObject;

use InvalidArgumentException;

// The order in which a rule's sweeper playlists take turns; empty means they share one rotation.
final readonly class Sequence
{
    public const int MAX_STEPS = 50;
    public const int MAX_COUNT = 20;

    /** @var list<int> Playlist ID of every turn in one round. */
    private array $turns;

    /**
     * @param list<array{playlist_id: int, count: int}> $steps
     */
    public function __construct(public array $steps = [])
    {
        if (!array_is_list($steps) || count($steps) > self::MAX_STEPS) {
            throw new InvalidArgumentException('Invalid sweeper sequence.');
        }
        $turns = [];
        foreach ($steps as $step) {
            $playlistId = $step['playlist_id'] ?? null;
            $count = $step['count'] ?? null;
            if (!is_int($playlistId) || $playlistId < 1 || !is_int($count) || $count < 1 || $count > self::MAX_COUNT) {
                throw new InvalidArgumentException('A sequence step needs a playlist and 1 to 20 sweepers.');
            }
            array_push($turns, ...array_fill(0, $count, $playlistId));
        }
        $this->turns = $turns;
    }

    public static function fromArray(mixed $steps): self
    {
        if (!is_array($steps)) {
            throw new InvalidArgumentException('Invalid sweeper sequence.');
        }

        return new self(array_map(static fn(mixed $step): array => is_array($step) ? [
            'playlist_id' => $step['playlist_id'] ?? null,
            'count' => $step['count'] ?? null,
        ] : [], $steps));
    }

    public function enabled(): bool
    {
        return $this->steps !== [];
    }

    /**
     * @param list<int> $playlistIds
     */
    public function covers(array $playlistIds): bool
    {
        return array_diff($playlistIds, $this->turns) === [] && array_diff($this->turns, $playlistIds) === [];
    }

    /**
     * @param list<int> $taken Turns already played in this round.
     * @param list<int> $active Playlists that may play now; the turns of others are skipped.
     * @return array<int, int> Playlist ID by turn, in order; a completed round starts over.
     */
    public function due(array $taken, array $active): array
    {
        $round = array_intersect($this->turns, $active);

        return array_diff_key($round, array_flip($taken)) ?: $round;
    }

    /**
     * @param list<int> $taken
     * @param list<int> $active
     * @return list<int> The turns taken after playing this one.
     */
    public function take(array $taken, int $turn, array $active): array
    {
        if (!array_key_exists($turn, $this->due($taken, $active))) {
            return $taken;
        }

        return in_array($turn, $taken, true) ? [$turn] : [...$taken, $turn];
    }

    /**
     * @param list<array> $candidates Eligible sweepers with the playlist_ids they belong to.
     * @param list<int> $taken
     * @param list<int> $active
     * @param callable(list<array>): list<array> $order
     * @return array{0: array, 1: ?int}|null The sweeper and its turn; null when it only fills in for a turn
     *     that has to wait.
     */
    public function choose(array $candidates, array $taken, array $active, callable $order): ?array
    {
        $due = $this->due($taken, $active);
        foreach ([false, true] as $held) {
            $eligible = array_values(array_filter(
                $candidates,
                static fn(array $candidate): bool => ($candidate['held'] ?? false) === $held
            ));
            foreach ($due as $turn => $playlistId) {
                $matching = array_values(array_filter(
                    $eligible,
                    static fn(array $candidate): bool => in_array($playlistId, $candidate['playlist_ids'], true)
                ));
                if ($matching !== []) {
                    return [$order($matching)[0], $turn];
                }
            }
            if ($eligible !== []) {
                return [$order($eligible)[0], null];
            }
        }

        return null;
    }

    public function toArray(): array
    {
        return $this->steps;
    }
}
