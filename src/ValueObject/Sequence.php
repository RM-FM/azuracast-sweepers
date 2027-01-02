<?php

declare(strict_types=1);

namespace Plugin\AzuracastSweepers\ValueObject;

use InvalidArgumentException;

// The order in which a rule's sweeper playlists take turns; empty means they share one rotation.
final readonly class Sequence
{
    public const int MAX_STEPS = 50;
    public const int MAX_COUNT = 20;
    public const array START = ['upcoming' => [], 'last' => null];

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

    public function playlistOf(int $turn): int
    {
        return $this->turns[$turn];
    }

    // Whether the sequence itself plays this turn right after another one of the same playlist.
    public function repeats(int $turn): bool
    {
        return $this->turns[$turn] === $this->turns[($turn === 0 ? count($this->turns) : $turn) - 1];
    }

    /**
     * @param array{upcoming: list<int>, last: ?int} $state
     * @param list<int> $active Playlists that may play now.
     * @return ?int The playlist heard last, unless it has the next turn as well.
     */
    public function resting(array $state, array $active): ?int
    {
        $open = $this->open($this->queue($state), $state['last'], $active);

        return in_array($state['last'], $active, true) && reset($open) !== $state['last'] ? $state['last'] : null;
    }

    /**
     * Without an eligible sweeper for the next turn, the following one plays instead, preferably from another
     * playlist than the one heard last.
     *
     * @param list<array> $candidates Eligible sweepers with the playlist_ids they belong to.
     * @param array{upcoming: list<int>, last: ?int} $state
     * @param list<int> $active
     * @param callable(list<array>): list<array> $order
     * @return array{0: array, 1: int}|null The sweeper and its turn.
     */
    public function choose(array $candidates, array $state, array $active, callable $order): ?array
    {
        $queue = $this->queue($state);
        $open = $this->open($queue, $state['last'], $active);
        $next = array_key_first($open);
        $preferred = array_filter(
            $open,
            static fn(int $playlistId, int $position): bool => $position === $next || $playlistId !== $state['last'],
            ARRAY_FILTER_USE_BOTH
        );
        foreach ([false, true] as $held) {
            foreach ($preferred + $open as $position => $playlistId) {
                $matching = array_values(array_filter(
                    $candidates,
                    static fn(array $candidate): bool => in_array($playlistId, $candidate['playlist_ids'], true)
                        && ($candidate['held'] ?? false) === $held
                ));
                if ($matching !== []) {
                    return [$order($matching)[0], $queue[$position]];
                }
            }
        }

        return null;
    }

    /**
     * A turn played early swaps places with the one it stands in for. Turns of inactive playlists are passed and
     * never made up for.
     *
     * @param array{upcoming: list<int>, last: ?int} $state
     * @param list<int> $active
     * @return array{upcoming: list<int>, last: ?int}
     */
    public function take(array $state, int $turn, array $active): array
    {
        $queue = $state['upcoming'];
        if (!in_array($turn, $queue, true)) {
            // Borrowed from the next round: each playlist carries over one open turn at most.
            $carried = [];
            foreach ($queue as $open) {
                $carried[$this->turns[$open]] ??= $open;
            }
            $queue = [...array_values($carried), ...array_keys($this->turns)];
        }
        $open = $this->open($queue, $state['last'], $active);
        $position = (int)array_search($turn, $queue, true);
        $next = min(array_key_first($open) ?? $position, $position);
        $upcoming = [];
        for ($between = $next + 1; $between < $position; $between++) {
            if (isset($open[$between]) || !in_array($this->turns[$queue[$between]], $active, true)) {
                $upcoming[] = $queue[$between];
            }
        }
        if ($next < $position && $this->turns[$queue[$next]] !== $this->turns[$turn]) {
            $upcoming[] = $queue[$next];
        }

        return [
            'upcoming' => $this->fromNextActive([...$upcoming, ...array_slice($queue, $position + 1)], $active),
            'last' => $this->turns[$turn],
        ];
    }

    public function toArray(): array
    {
        return $this->steps;
    }

    /**
     * @return list<int>
     */
    private function queue(array $state): array
    {
        return [...$state['upcoming'], ...array_keys($this->turns)];
    }

    /**
     * Turns that count, by position. Where inactive playlists drop out, turns of one playlist that the sequence
     * keeps apart would meet; they become a single one.
     *
     * @param list<int> $queue
     * @param list<int> $active
     * @return array<int, int> Playlist ID by position.
     */
    private function open(array $queue, ?int $last, array $active): array
    {
        $alone = count(array_unique(array_intersect($this->turns, $active))) < 2;
        $open = [];
        foreach ($queue as $position => $turn) {
            $playlistId = $this->turns[$turn];
            if (
                in_array($playlistId, $active, true)
                && ($alone || $playlistId !== $last || $this->repeats($turn))
            ) {
                $open[$position] = $last = $playlistId;
            }
        }

        return $open;
    }

    /**
     * @param list<int> $queue
     * @param list<int> $active
     * @return list<int>
     */
    private function fromNextActive(array $queue, array $active): array
    {
        foreach ([$queue, array_keys($this->turns)] as $turns) {
            foreach ($turns as $position => $turn) {
                if (in_array($this->turns[$turn], $active, true)) {
                    return array_slice($turns, $position);
                }
            }
        }

        return [];
    }
}
