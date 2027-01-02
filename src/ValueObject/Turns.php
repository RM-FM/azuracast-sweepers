<?php

declare(strict_types=1);

namespace Plugin\AzuracastSweepers\ValueObject;

// Where each rule stands in its sequence: confirmed playback, plus reservations for upcoming songs.
final class Turns
{
    private const int LIMIT = 64;

    /**
     * @param list<int> $active
     * @param bool $timed Whether the turn's playlist has a schedule, so it must not follow itself.
     */
    public static function reserve(
        array $data,
        string $token,
        SweeperRoute $route,
        ?int $turn,
        array $active,
        bool $timed
    ): array {
        unset($data['turns'][$token]);
        if ($turn !== null) {
            // This turn was chosen as if the ones before it play with the same playlists active.
            foreach (array_keys(self::pending($data, $route)) as $earlier) {
                $data['turns'][$earlier]['active'] = $active;
            }
            $playlistId = $route->sequence->playlistOf($turn);
            // Outlives the reservation, so playback confirmed after an outage still counts.
            $data['turns'][$token] = [
                'route_key' => $route->key,
                'steps' => $route->sequence->toArray(),
                'turn' => $turn,
                'active' => $active,
                'single' => $timed && !$route->sequence->repeats($turn) && array_diff($active, [$playlistId]) !== [],
            ];
            $data['turns'] = array_slice($data['turns'], -self::LIMIT, preserve_keys: true);
        }

        return $data;
    }

    public static function confirm(array $data, string $token): array
    {
        $turn = $data['turns'][$token] ?? null;
        unset($data['turns'][$token]);
        $route = $turn === null
            ? null : Settings::fromArray($data['settings'] ?? [])->route((string)$turn['route_key']);
        // The sequence may have been changed since this sweeper was planned.
        if ($route !== null && $turn['steps'] === $route->sequence->toArray()) {
            $data['sequences'][$route->key] = [
                'steps' => $turn['steps'],
                ...$route->sequence->take(self::saved($data, $route), $turn['turn'], $turn['active']),
            ];
        }

        return $data;
    }

    /**
     * @param list<int> $active
     * @return array{upcoming: list<int>, last: ?int}
     */
    public static function state(array $data, SweeperRoute $route, array $active): array
    {
        $state = self::saved($data, $route);
        foreach (self::pending($data, $route) as $turn) {
            $state = $route->sequence->take($state, $turn['turn'], $active);
        }

        return $state;
    }

    /**
     * Withdraws sweepers of scheduled playlists that would follow the same playlist, because the sweeper planned
     * between them was cancelled.
     */
    public static function withdrawRepeated(array $data): array
    {
        if (($data['turns'] ?? []) === []) {
            return $data;
        }
        foreach (Settings::fromArray($data['settings'] ?? [])->sweeperRoutes as $route) {
            $last = self::saved($data, $route)['last'];
            foreach (self::pending($data, $route) as $token => $turn) {
                $playlistId = $route->sequence->playlistOf($turn['turn']);
                if ($turn['single'] && $playlistId === $last) {
                    $data['plans'][$token]['withdrawn'] = 'playlist_repeat';
                    continue;
                }
                $last = $playlistId;
            }
        }

        return $data;
    }

    /**
     * @return array<int|string, array> Reserved turns by queue token, in playback order.
     */
    private static function pending(array $data, SweeperRoute $route): array
    {
        $pending = [];
        foreach ($data['plans'] ?? [] as $token => $plan) {
            $turn = $data['turns'][$token] ?? null;
            if (
                $turn !== null && !($plan['played'] ?? false) && !isset($plan['withdrawn'])
                && $turn['route_key'] === $route->key && $turn['steps'] === $route->sequence->toArray()
            ) {
                $pending[$token] = $turn;
            }
        }

        return $pending;
    }

    private static function saved(array $data, SweeperRoute $route): array
    {
        $saved = $data['sequences'][$route->key] ?? [];

        return ($saved['steps'] ?? null) === $route->sequence->toArray() && isset($saved['upcoming'])
            ? ['upcoming' => $saved['upcoming'], 'last' => $saved['last']] : Sequence::START;
    }
}
