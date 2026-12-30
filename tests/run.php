<?php

declare(strict_types=1);

use Plugin\AzuracastSweepers\Service\Arranger;
use Plugin\AzuracastSweepers\Service\Media;
use Plugin\AzuracastSweepers\Service\Planner;
use Plugin\AzuracastSweepers\Service\Queue;
use Plugin\AzuracastSweepers\Service\Schedule;
use Plugin\AzuracastSweepers\Service\State;
use Plugin\AzuracastSweepers\ValueObject\Arrangement;
use Plugin\AzuracastSweepers\ValueObject\JingleRotation;
use Plugin\AzuracastSweepers\ValueObject\Links;
use Plugin\AzuracastSweepers\ValueObject\Settings;
use Plugin\AzuracastSweepers\ValueObject\Selection;
use Plugin\AzuracastSweepers\ValueObject\SweeperRoute;
use Plugin\AzuracastSweepers\ValueObject\Timing;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Plugin\\AzuracastSweepers\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    ++$checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $callback): void
{
    try {
        $callback();
    } catch (InvalidArgumentException) {
        check(true, 'Rejected invalid input.');

        return;
    }
    check(false, 'Invalid input was accepted.');
}

$settings = new Settings(enabled: true, playlistIds: [1], margin: 0.8);
$timing = Timing::fromArray(['cue_in' => 1, 'cue_out' => 10, 'cross_start_next' => 7], 12);
$preRollTiming = Timing::fromArray(['cue_in' => 0, 'cue_out' => 5, 'cross_start_next' => 5], 5);
$preRollSettings = new Settings(margin: 0.5);
$shortIntro = $preRollTiming->fitWithPreRoll(3, 0, 180, $preRollSettings, true);
check($shortIntro['song_delay'] === 2.5 && $shortIntro['pre_roll'], 'Use remaining intro before delaying the song.');
$unknownIntro = $preRollTiming->fitWithPreRoll(null, 0, 180, $preRollSettings, true);
check($unknownIntro['song_delay'] === 5.0, 'Unknown intro starts the song at the sweeper handover.');
$zeroIntro = $preRollTiming->fitWithPreRoll(0, 0, 180, $preRollSettings, true);
check($zeroIntro['song_delay'] === 5.0, 'Zero intro starts the song at the sweeper handover.');
$normalOverlay = $preRollTiming->fitWithPreRoll(10, 0, 180, $preRollSettings, true);
check($normalOverlay['song_delay'] === 0.0 && !$normalOverlay['pre_roll'], 'A fitting intro keeps normal overlay timing.');
check($preRollTiming->fitWithPreRoll(null, 0, 180, $preRollSettings, false) === null, 'Pre-roll is opt-in.');
$sixtySecondSweeper = Timing::fromArray(['cue_in' => 0, 'cue_out' => 60, 'cross_start_next' => 60], 60);
check($sixtySecondSweeper->fitWithPreRoll(null, 0, 180, $preRollSettings, true)['song_delay'] === 60.0,
    'The hard pre-roll ceiling allows 60 seconds.');
$sixtyOneSecondSweeper = Timing::fromArray(['cue_in' => 0, 'cue_out' => 61, 'cross_start_next' => 61], 61);
check($sixtyOneSecondSweeper->fitWithPreRoll(null, 0, 180, $preRollSettings, true) === null,
    'The hard pre-roll ceiling rejects delays over 60 seconds.');
check($timing !== null, 'Valid jingle timing.');
$fit = $timing->fit(12, 2, 180, $settings);
check(abs($fit['offset'] - 3.2) < 0.001, 'Subtract song cue-in once.');
check(abs($fit['duck_duration'] - 6) < 0.001, 'Use body handover, not jingle file end.');
check(abs($timing->fit(30, 0, 180, $settings)['offset'] - 23.2) < 0.001, 'Default handover aligns to intro minus margin.');
$limited = static fn(float $maxWait, float $earlyStart = 2.0): Settings
    => new Settings(margin: 0.8, limitDelay: true, maxWait: $maxWait, earlyStart: $earlyStart);
check(abs($timing->fit(30, 0, 180, $limited(5))['offset'] - 2.0) < 0.001, 'Long delay starts at the default early start.');
check(abs($timing->fit(30, 0, 180, $limited(5, 3.5))['offset'] - 3.5) < 0.001, 'Configured early start.');
check(
    abs($timing->fit(30, 0, 180, $limited(5, 30))['offset'] - 23.2) < 0.001,
    'Early start never exceeds the aligned start, so the body still ends before the intro.'
);
check(abs($timing->fit(30, 5, 180, $limited(5))['offset'] - 2.0) < 0.001, 'Early start is measured from the song cue-in.');
check($timing->fit(30, 0, 180, $limited(5, 0))['offset'] === 0.0, 'Early start 0 starts at cue-in.');
check(abs($timing->fit(12, 2, 180, $limited(5))['offset'] - 3.2) < 0.001, 'Short delay retains end alignment.');
check(
    abs($timing->fit(30, 0, 180, new Settings(margin: 0.8, limitDelay: false, maxWait: 5))['offset'] - 23.2) < 0.001,
    'A disabled limit keeps end alignment regardless of the saved maximum.'
);
$defaults = Settings::fromArray([]);
check(
    $defaults->enabled && $defaults->playlistIds === [] && $defaults->songsAfterJingle === 1
        && $defaults->songsAfterSweeper === 1 && $defaults->songsBeforeJingle === 0 && $defaults->countJingleMode
        && !$defaults->longestFit && $defaults->margin === 0.5 && !$defaults->limitDelay
        && $defaults->maxWait === 10.0 && $defaults->earlyStart === 2.0 && $defaults->duckDb === -7.0
        && $defaults->jingleGain === 1.0,
    'New installations start with the agreed defaults.'
);
check(Settings::fromArray([])->toArray() === (new Settings())->toArray(), 'Constructor and stored defaults agree.');
$legacyOff = Settings::fromArray(['max_wait' => null]);
check(!$legacyOff->limitDelay && $legacyOff->maxWait === 10.0, 'A saved disabled limit stays disabled.');
$legacyOn = Settings::fromArray(['max_wait' => 5]);
check($legacyOn->limitDelay && $legacyOn->maxWait === 5.0, 'A saved numeric limit stays enabled with its value.');
$kept = Settings::fromArray(['limit_delay' => false, 'max_wait' => 7]);
check(!$kept->limitDelay && $kept->maxWait === 7.0, 'The maximum is kept while the limit is off.');
check(Settings::fromArray(['minimum_songs' => 3])->songsAfterJingle === 3, 'A saved legacy gap overrides the default.');
check($timing->fit(5, 0, 180, $settings) === null, 'Reject a jingle body that does not fit.');
check($timing->fit(12, 2, 13, $settings) === null, 'The tail must fit before the next transition.');
check($timing->fit(12, 2, 180, $limited(0, 0))['offset'] === 0.0, 'Allow an immediate overlay.');
check(abs($timing->fit(12, 2, 180, $limited(0))['offset'] - 2.0) < 0.001, 'Limit 0 uses the early start.');
check($timing->fit(NAN, 0, 100, $settings) === null, 'Reject nonfinite intro.');

foreach ([
    ['cue_in' => 2, 'cue_out' => 1],
    ['cue_in' => 0, 'cue_out' => 20],
    ['cue_in' => 0, 'cue_out' => 10, 'cross_start_next' => 11],
    ['cue_in' => 0, 'cue_out' => 10, 'amplify' => INF],
    [],
] as $invalid) {
    check(Timing::fromArray($invalid, 12) === null, 'Invalid AutoCue timing.');
}
check(Timing::fromArray(['cue_in' => 0, 'cue_out' => -2, 'fade_out' => 1], 12)->handover === 9.0, 'Relative cue-out.');
check(Timing::fromArray(['cue_in' => 0, 'cue_out' => 10, 'amplify' => '-3 dB'], 12)->gainDb === -3.0, 'dB gain.');
$rounded = Timing::fromMetadata([
    'autocue_cue_in' => '0.00', 'autocue_cue_out' => '5.96', 'autocue_fade_out' => '0.36',
], 5.956);
check(
    $rounded?->cueOut === 5.956 && abs($rounded->handover - 5.596) < 0.000001,
    'Rounded AutoCue preserves the fade length at the file end.'
);
$window = ['cue_in' => 0, 'cue_out' => '5.96'];
$roundedEnd = Timing::fromArray($window + ['cross_start_next' => '5.96'], 5.955);
check($roundedEnd?->cueOut === 5.955 && $roundedEnd->handover === 5.955, 'Clamp a rounded explicit handover.');
check(Timing::fromArray($window, 5.954) === null, 'Reject cue-out beyond the rounded duration.');
$milliseconds = Timing::fromMetadata(['autocue_cue_in' => '0.', 'autocue_cue_out' => '5.954'], 5.953604);
check($milliseconds?->cueOut === 5.953604, 'Clamp a cue-out rounded up to milliseconds.');
check(Timing::fromArray(['cue_in' => 0, 'cue_out' => 5.955], 5.953604) === null, 'Reject a cue-out one millisecond late.');
check(Timing::fromArray($window + ['cross_start_next' => 5.97], 5.956) === null, 'Reject handover beyond cue-out.');
check(Timing::fromArray(['cue_in' => 5.956, 'cue_out' => 5.96], 5.956) === null, 'Reject an empty clamped window.');
$metadata = [
    'liq_cue_in' => '',
    'liq_cue_out' => '',
    'liq_cross_start_next' => '',
    'liq_amplify' => '-3 dB',
    'autocue_cue_in' => '1',
    'autocue_cue_out' => '10',
    'autocue_start_next' => '7',
];
$cachedTiming = Timing::fromMetadata($metadata, 12);
check($cachedTiming->cueIn === 1.0 && $cachedTiming->handover === 7.0, 'Cached annotations need no cue fields.');
check($cachedTiming->gainDb === -3.0, 'Use annotation loudness.');
$metadata['liq_cue_in'] = '2';
check(Timing::fromMetadata($metadata, 12)->cueIn === 2.0, 'Resolved cue-in takes precedence.');
$metadata['autocue_start_next'] = '';
$metadata['autocue_fade_out'] = '2';
check(Timing::fromMetadata($metadata, 12)->handover === 8.0, 'Use effective fade when crossfade is absent.');
check(Timing::fromMetadata([], 12) === null, 'Missing annotations cannot invent a jingle window.');
$computed = Timing::fromMetadata([
    'liq_cue_in' => '', 'liq_cue_out' => '', 'liq_cross_start_next' => '', 'liq_fade_out' => '',
    'liq_amplify' => '1.887 dB', 'autocue_cue_in' => '0.0', 'autocue_cue_out' => '2.9',
    'autocue_start_next' => '', 'autocue_fade_out' => '0.10002267574',
], 3.5);
check(
    $computed !== null && $computed->cueOut === 2.9 && abs($computed->handover - 2.79997732426) < 0.0001
        && abs($computed->gainDb - 1.887) < 0.0001,
    'Values from the built-in AutoCue fallback are accepted as Liquidsoap formats them.'
);
$metadata['liq_amplify'] = '0.5';
check(abs(Timing::fromMetadata($metadata, 12)->gainDb + 6.0206) < 0.001, 'Linear amplification metadata.');
$metadata['liq_amplify'] = '-3 dB';
$metadata['liq_normalize_track_gain'] = '-2.5 dB';
check(Timing::fromMetadata($metadata, 12)->gainDb === -3.0, 'ReplayGain is ignored when the station does not apply it.');
check(Timing::fromMetadata($metadata, 12, true)->gainDb === -5.5, 'ReplayGain adds to amplification like on songs.');
$metadata['liq_normalize_track_gain'] = 'loud';
check(Timing::fromMetadata($metadata, 12, true) === null, 'Invalid ReplayGain metadata.');
check(Timing::fromMetadata($metadata, 12) !== null, 'Unused ReplayGain metadata is not validated.');
$metadata['liq_amplify'] = 'x dB';
check(Timing::fromMetadata($metadata, 12) === null, 'Invalid amplification metadata.');
check(Settings::fromArray($settings->toArray())->toArray() === $settings->toArray(), 'Settings round trip.');
check(Settings::fromArray($settings->toArray())->revision() === $settings->revision(), 'Stable settings revision.');
$requestRoute = new SweeperRoute(
    SweeperRoute::LISTENER_REQUEST,
    [4, 5],
    preRoll: true,
    cooldownSongs: 3,
    cooldownMinutes: 10
);
check(
    SweeperRoute::fromArray($requestRoute->toArray())->toArray() === $requestRoute->toArray(),
    'Route settings round trip.'
);
check(!$requestRoute->cooldownAllows(2, 120), 'Both cooldown thresholds can remain unmet.');
check($requestRoute->cooldownAllows(3, 120), 'The song cooldown independently allows reuse.');
check($requestRoute->cooldownAllows(2, 600), 'The time cooldown independently allows reuse.');
check((new SweeperRoute('playlist:12'))->cooldownAllows(0, 0), 'Disabled cooldowns allow reuse.');
check((new SweeperRoute(SweeperRoute::DEFAULT, preRoll: true))->preRoll, 'Default routes may enable pre-roll.');
check(
    !$requestRoute->followSpacing && !$requestRoute->countsForSpacing
        && (new SweeperRoute('playlist:12'))->followSpacing && (new SweeperRoute('playlist:12'))->countsForSpacing,
    'Listener requests ignore song spacing by default; playlist rules follow it.'
);
check(
    SweeperRoute::fromArray(['key' => 'playlist:12', 'follow_spacing' => false, 'counts_for_spacing' => true])
        ->toArray()['follow_spacing'] === false,
    'A playlist rule may ignore song spacing.'
);
$routes = [
    new SweeperRoute(SweeperRoute::DEFAULT, [1]),
    new SweeperRoute('playlist:12', [4]),
    new SweeperRoute(SweeperRoute::LISTENER_REQUEST, [5]),
];
$routed = Settings::fromArray([
    'playlist_ids' => [1],
    'sweeper_routes' => array_map(static fn(SweeperRoute $route): array => $route->toArray(), $routes),
]);
check($routed->routeFor(12, false)->key === 'playlist:12', 'An exact playlist route overrides Default.');
check($routed->routeFor(12, true)->key === SweeperRoute::LISTENER_REQUEST, 'Listener Request takes route precedence.');
check($routed->routeFor(13, false)->key === SweeperRoute::DEFAULT, 'Unmatched playlists use Default.');
check($routed->allSweeperPlaylistIds() === [1, 4, 5], 'All route pools contribute to catalogue validation.');
check(
    Settings::fromArray(['playlist_ids' => [8]])->sweeperRoutes[0]->toArray()
        === (new SweeperRoute(SweeperRoute::DEFAULT, [8]))->toArray(),
    'Legacy playlist settings migrate to Default with pre-roll off.'
);
check(
    Settings::fromArray(['playlist_ids' => [9], 'sweeper_routes' => [
        (new SweeperRoute(SweeperRoute::DEFAULT, [9]))->toArray(),
        (new SweeperRoute(SweeperRoute::LISTENER_REQUEST))->toArray(),
    ]])->routeFor(null, true)->key === SweeperRoute::DEFAULT,
    'An empty Listener Request pool inherits Default.'
);
foreach ([
    ['key' => 'unknown', 'playlist_ids' => []],
    ['key' => SweeperRoute::DEFAULT, 'playlist_ids' => [], 'cooldown_songs' => 1],
    ['key' => SweeperRoute::DEFAULT, 'playlist_ids' => [], 'follow_spacing' => false],
    ['key' => SweeperRoute::DEFAULT, 'playlist_ids' => [], 'counts_for_spacing' => false],
    ['key' => 'playlist:12', 'playlist_ids' => [], 'follow_spacing' => 'no'],
    ['key' => SweeperRoute::LISTENER_REQUEST, 'playlist_ids' => ['4']],
    ['key' => 'playlist:0', 'playlist_ids' => []],
] as $invalidRoute) {
    rejects(static fn() => SweeperRoute::fromArray($invalidRoute));
}
rejects(static fn() => new SweeperRoute('playlist:12', [2 => 4]));
$links = new Links([['name' => 'Hot Hits', 'media_ids' => [1, 2, 3]], ['name' => 'Weekend', 'media_ids' => [4, 5]]], 10);
check($links->members(2) === [1, 3] && $links->members(9) === [], 'Link groups list the other tracks of a group.');
check($links->lastPlayed([1 => 100, 3 => 300, 4 => 900], 2) === 300.0, 'A group shares its latest play.');
check(
    $links->recent([3 => 1000], 1, 1000 + 599) && !$links->recent([3 => 1000], 1, 1000 + 600)
        && !$links->recent([1 => 1000], 1, 1001),
    'The window counts only the other tracks of a group.'
);
check(!(new Links([['name' => 'A', 'media_ids' => [1, 2]]]))->recent([2 => 1000], 1, 1001), 'A zero window never blocks.');
check(
    $links->heardSince([3 => 1000], 1, 999) && !$links->heardSince([3 => 1000], 1, 1000)
        && !$links->heardSince([1 => 1000], 1, 999),
    'Only a later play of another group track counts as heard since.'
);
$linked = Settings::fromArray(['link_groups' => [['name' => ' Hot Hits ', 'media_ids' => [1, 2]]], 'link_window' => 5]);
check(
    $linked->links->groups === [['name' => 'Hot Hits', 'media_ids' => [1, 2]]]
        && Settings::fromArray($linked->toArray())->toArray() === $linked->toArray(),
    'Link groups round trip with trimmed names.'
);
foreach ([
    ['link_groups' => [['name' => 'One', 'media_ids' => [1]]]],
    ['link_groups' => [['name' => 'A', 'media_ids' => [1, 2]], ['name' => 'B', 'media_ids' => [2, 3]]]],
    ['link_groups' => [['name' => 'A', 'media_ids' => [1, '2']]]],
    ['link_groups' => [['name' => 'A', 'media_ids' => [1, 2]]], 'link_window' => 1441],
    ['link_groups' => ['a' => ['name' => 'A', 'media_ids' => [1, 2]]]],
] as $invalidLinks) {
    rejects(static fn() => Settings::fromArray($invalidLinks));
}
$linkedStart = Planner::apply(['settings' => $linked->toArray()], [
    'event' => 'start', 'token' => '700', 'detail' => 'jingle', 'media_id' => '2', 'at' => 1000.0,
]);
$unlinkedStart = Planner::apply(['settings' => $linked->toArray()], [
    'event' => 'start', 'token' => '701', 'detail' => '', 'media_id' => '8', 'at' => 1000.0,
]);
check(
    ($linkedStart['history'][2] ?? null) === 1000.0 && !isset($unlinkedStart['history'][8]),
    'Only linked tracks record their start in the shared rotation history.'
);
$shared = $links->withShared([2, 7]);
check(
    $shared->members(2) === [1, 3, 2] && $shared->members(7) === [7] && $shared->linked(7)
        && !$shared->linked(8) && $shared->toArray() === $links->toArray(),
    'A track that is a sweeper and a jingle is linked with itself, without changing the saved groups.'
);
check(
    $shared->recent([7 => 1000], 7, 1001) && !$links->recent([1 => 1000], 1, 1001),
    'The window keeps a shared track apart from its own plays in the other role.'
);
$sharedStart = Planner::apply(['settings' => $linked->toArray()], [
    'event' => 'start', 'token' => '702', 'detail' => 'jingle', 'media_id' => '8', 'at' => 1000.0,
], [8]);
check(
    ($sharedStart['history'][8] ?? null) === 1000.0,
    'A shared track playing as a jingle counts as a play in the sweeper rotation.'
);
$sharedRotation = new JingleRotation((new Links())->withShared([31]), [31 => 900.0], [], 32, 800.0, 1000.0, false);
check(
    $sharedRotation->tier(31) === JingleRotation::HELD
        && (new JingleRotation((new Links())->withShared([31]), [], [31], 32, 800.0, 1000.0, false))->tier(31)
            === JingleRotation::HELD
        && (new JingleRotation(new Links(), [31 => 900.0], [31], 32, 800.0, 1000.0, false))->tier(31)
            === JingleRotation::FREE,
    'A shared track waits as a jingle while it is planned or was heard as a sweeper since the last jingle.'
);
$jingleLinks = new Links([
    ['name' => 'Dropin 1', 'media_ids' => [21, 11]],
    ['name' => 'Dropin 2', 'media_ids' => [22, 12]],
    ['name' => 'Dropin 3', 'media_ids' => [23, 13]],
]);
$heard = [21 => 500.0, 12 => 300.0, 13 => 400.0];
$rotation = new JingleRotation($jingleLinks, $heard, [], 13, 400.0, 1000.0, false);
check(
    $rotation->tier(11) === JingleRotation::HELD && $rotation->tier(12) === JingleRotation::FREE
        && $rotation->tier(13) === JingleRotation::REPEAT,
    'A jingle waits while its sweeper was heard since the last jingle and never follows itself.'
);
check(
    $rotation->key(14, true, 200) < $rotation->key(12, true, 0)
        && $rotation->key(12, true, 0) < $rotation->key(11, true, 0)
        && $rotation->key(11, true, 0) < $rotation->key(13, true, 0),
    'Free entries play first, least recently heard group first; held entries and the last jingle follow.'
);
check(
    $rotation->key(11, true, 0) < $rotation->key(12, false, 0),
    'Entries still in the round come before entries it already played.'
);
check(
    $rotation->key(14, true, null, true) < $rotation->key(12, true, 0)
        && $rotation->key(12, true, 0) < $rotation->key(14, true, 900, false),
    'AzuraCast\'s choice of an unlinked jingle stands among equals.'
);
check(
    (new JingleRotation($jingleLinks, $heard, [22], 13, 400.0, 1000.0, false))->tier(12) === JingleRotation::HELD,
    'A planned sweeper holds back its linked jingles.'
);
check(
    (new JingleRotation($jingleLinks, $heard, [], null, null, 1000.0, false))->tier(11) === JingleRotation::FREE
        && (new JingleRotation(
            new Links($jingleLinks->groups, 10),
            [22 => 700.0],
            [],
            null,
            null,
            1000.0,
            false
        ))->tier(12) === JingleRotation::HELD,
    'Without an earlier jingle only plans and the configured window hold a jingle back.'
);
$randomRotation = new JingleRotation($jingleLinks, $heard, [], 13, 400.0, 1000.0, true);
check(
    $randomRotation->key(12, true, 0) === $randomRotation->key(14, true, 900)
        && $randomRotation->key(12, true, 0) < $randomRotation->key(11, true, 0),
    'Random playlists choose freely among equals, still after the holds.'
);
$playedAt = microtime(true);
$preRollPlan = [
    'plans' => ['401' => [
        'route_key' => SweeperRoute::LISTENER_REQUEST,
        'song_id' => 1,
        'jingle_id' => 9,
        'played' => false,
        'payload' => ['jingle_id' => 9, 'offset' => 0.0, 'song_delay' => 5.0, 'pre_roll' => true],
    ]],
];
$playedFirst = Planner::apply($preRollPlan, [
    'event' => 'played', 'token' => '401', 'jingle_id' => 9, 'offset' => 0.0, 'at' => $playedAt,
]);
check(
    $playedFirst['route_cooldowns'][SweeperRoute::LISTENER_REQUEST]['carrying_token'] === '401',
    'Pre-roll playback waits to count its carrying song.'
);
$songStarted = Planner::apply($playedFirst, [
    'event' => 'start', 'token' => '401', 'media_id' => '1', 'detail' => 'none', 'at' => $playedAt + 0.1,
]);
check(
    $songStarted['route_cooldowns'][SweeperRoute::LISTENER_REQUEST]['songs_since'] === 0
        && $songStarted['route_cooldowns'][SweeperRoute::LISTENER_REQUEST]['carrying_token'] === '401'
        && $songStarted['log'][0]['song_started_at'] === $playedAt + 0.1,
    'Pre-roll song start neither counts as an intervening song nor loses its carrier marker.'
);
$carrierEnded = Planner::apply($songStarted, [
    'event' => 'end', 'token' => '401', 'at' => $playedAt + 0.15,
]);
check(
    $carrierEnded['route_cooldowns'][SweeperRoute::LISTENER_REQUEST]['songs_since'] === 0
        && !isset($carrierEnded['route_cooldowns'][SweeperRoute::LISTENER_REQUEST]['carrying_token'])
        && $carrierEnded['log'][0]['song_ended_at'] === $playedAt + 0.15,
    'The song carrying a sweeper does not advance its route cooldown.'
);
$interveningStart = Planner::apply($carrierEnded, [
    'event' => 'start', 'token' => '402', 'media_id' => '2', 'detail' => 'none', 'at' => $playedAt + 0.2,
]);
$intervening = Planner::apply($interveningStart, [
    'event' => 'end', 'token' => '402', 'at' => $playedAt + 1.2,
]);
$duplicateEnd = Planner::apply($intervening, [
    'event' => 'end', 'token' => '402', 'at' => $playedAt + 1.2,
]);
check($interveningStart['route_cooldowns'][SweeperRoute::LISTENER_REQUEST]['songs_since'] === 0,
    'A started but incomplete song does not advance the route cooldown.');
check(
    $intervening['route_cooldowns'][SweeperRoute::LISTENER_REQUEST]['songs_since'] === 1
        && $duplicateEnd['route_cooldowns'][SweeperRoute::LISTENER_REQUEST]['songs_since'] === 1,
    'A completed song advances the route cooldown exactly once.'
);
$historyRow = \Plugin\AzuracastSweepers\Service\History::rows($songStarted['log'], [])[0];
check(
    $historyRow['route_key'] === SweeperRoute::LISTENER_REQUEST && $historyRow['pre_roll']
        && $historyRow['song_delay'] === 5.0 && $historyRow['sweeper_started_at'] === $playedAt,
    'Timeline projection preserves route and pre-roll timing.'
);
foreach ([
    'enabled' => false, 'playlist_ids' => [1, 2], 'songs_after_jingle' => 3, 'songs_after_sweeper' => 2,
    'songs_before_jingle' => 1, 'count_jingle_mode' => false,
    'jingle_playlist_ids' => [4, 5], 'max_wait' => 0, 'limit_delay' => true, 'margin' => 1.2, 'duck_db' => -10,
    'jingle_gain' => 0.5, 'longest_fit' => true, 'length_tolerance' => 50, 'early_start' => 4,
    'swap_for_intro' => true, 'reverb' => true, 'reverb_intensity' => 70, 'swap_sequential' => true,
    'excluded_playlist_ids' => [6], 'sweeper_gap' => 3,
] as $key => $value) {
    check(
        Settings::fromArray([$key => $value] + $settings->toArray())->revision() !== $settings->revision(),
        'Every changed setting invalidates old plans: ' . $key
    );
}
check((new Settings())->runtime()['jingle_playlists'] === [], 'No null playlist in disabled runtime settings.');
check(
    (new Settings(playlistIds: [2, 3], jinglePlaylistIds: [2, 4]))->runtime()['jingle_playlists'] === [2, 3, 4],
    'Runtime recognition includes every sweeper playlist once.'
);
check(Settings::fromArray(['playlist_id' => 7])->playlistIds === [7], 'A saved single sweeper playlist is kept.');
check(Settings::fromArray(['playlist_id' => null])->playlistIds === [], 'No saved sweeper playlist stays empty.');
check(
    Settings::fromArray(['playlist_ids' => [3, 5, 3], 'playlist_id' => 9])->playlistIds === [3, 5],
    'The playlist list replaces the legacy value and lists each playlist once.'
);
check(!array_key_exists('playlist_id', $settings->toArray()), 'Only the playlist list is stored.');
rejects(static fn() => Settings::fromArray(['playlist_ids' => 7]));
rejects(static fn() => Settings::fromArray(['playlist_ids' => ['7']]));
rejects(static fn() => Settings::fromArray(['playlist_ids' => [0]]));
$playlist = static fn(int $id, bool $enabled = true): object => (object)['id' => $id, 'is_enabled' => $enabled];
$slots = [2 => true, 3 => false, 4 => true];
check(
    Schedule::filter(
        [$playlist(1), $playlist(2), $playlist(3), $playlist(4, false)],
        static fn(object $p): bool => $slots[$p->id] ?? true
    ) === [1, 2],
    'Playlists in their time slot and those without a schedule are active together; disabled ones are skipped.'
);
foreach ([['enabled' => 'false'], ['limit_delay' => 1], ['duck_db' => -21], ['max_wait' => -1], ['playlist_id' => 0]] as $invalid) {
    rejects(static fn() => Settings::fromArray($invalid));
}

$rotation = [
    ['id' => 1, 'body' => 10.0, 'last_played' => 1],
    ['id' => 2, 'body' => 24.0, 'last_played' => 2],
    ['id' => 3, 'body' => 29.0, 'last_played' => 3],
];
check(Selection::order($rotation, 30, new Settings())[0]['id'] === 1, 'Default rotates all fitting sweepers.');
$longest = new Settings(longestFit: true);
check(
    array_column(Selection::order($rotation, 30, $longest), 'id') === [2, 3, 1],
    '20% prefers 24 to 30 seconds without discarding shorter fitting sweepers.'
);
check(Selection::order($rotation, 30, new Settings(longestFit: true, lengthTolerance: 0))[0]['id'] === 1,
    'If no exact-length body exists, regular oldest-played rotation applies.');
check(
    Selection::order($rotation, 100, $longest) === Selection::order($rotation, 100, new Settings()),
    'No candidate in tolerance falls back to regular rotation, not the longest remaining body.'
);
foreach ([
    ['log' => [['result' => 'played', 'jingle_id' => 2], ['result' => 'played', 'jingle_id' => 3]]],
    ['plans' => ['a' => ['jingle_id' => 2, 'played' => false], 'b' => ['jingle_id' => 3, 'played' => false]]],
] as $unavailable) {
    $blockedIds = Selection::unavailable($unavailable, 2, 3);
    $eligible = array_values(array_filter(
        $rotation,
        static fn(array $row): bool => !in_array($row['id'], $blockedIds, true)
    ));
    check(
        array_column(Selection::order($eligible, 30, $longest), 'id') === [1],
        'Unavailable preferred sweepers do not block an eligible shorter sweeper.'
    );
}
check(
    array_column(Selection::order([$rotation[1], $rotation[0]], 30, $longest), 'id') === [2, 1],
    'A preferred eligible sweeper still precedes the older short sweeper.'
);
check(Selection::order([], 30, $longest) === [], 'No fitting sweeper remains empty.');
$rotation[1]['last_played'] = 4;
check(Selection::order($rotation, 30, $longest)[0]['id'] === 3, 'Within tolerance actual playback advances rotation.');
check(Selection::order($rotation, 30, new Settings(longestFit: true, lengthTolerance: 100))[0]['id'] === 1,
    '100% tolerance admits every fitting body.');
$heldRotation = $rotation;
$heldRotation[1]['held'] = true;
$heldRotation[2]['held'] = true;
check(
    array_column(Selection::order($heldRotation, 30, $longest), 'id') === [1, 3, 2]
        && array_column(Selection::order([$heldRotation[1], $heldRotation[2]], 30, $longest), 'id') === [3, 2],
    'A held group follows every other fitting sweeper, even a preferred length, but remains usable.'
);
$custom = new Settings(
    songsAfterJingle: 3,
    countJingleMode: false,
    jinglePlaylistIds: [3, 7],
    longestFit: true,
    songsAfterSweeper: 2,
    songsBeforeJingle: 1
);
check(Settings::fromArray($custom->toArray())->toArray() === $custom->toArray(), 'New settings persist without conversion.');
check(!array_key_exists('minimum_songs', $custom->toArray()), 'The shared legacy gap is no longer saved.');
$legacy = Settings::fromArray(['minimum_songs' => 2]);
check(
    $legacy->songsAfterJingle === 2 && $legacy->songsAfterSweeper === 2 && $legacy->songsBeforeJingle === 0,
    'A saved shared gap migrates to both after-gaps without adding a before-gap.'
);
check(
    Settings::fromArray(['minimum_songs' => 2, 'songs_after_sweeper' => 0])->songsAfterSweeper === 0,
    'Explicit separate gaps take precedence over the legacy value.'
);
$runtime = $custom->runtime();
check(
    $runtime['songs_after_jingle'] === 3 && $runtime['songs_after_sweeper'] === 2
        && !array_key_exists('songs_before_jingle', $runtime),
    'Liquidsoap receives both after-gaps; the queue lookahead stays server-side.'
);
foreach ([
    ['songs_after_jingle' => -1], ['songs_after_sweeper' => 1.5], ['songs_before_jingle' => -1],
    ['songs_before_jingle' => 1001], ['minimum_songs' => -1], ['minimum_songs' => 1.5],
    ['early_start' => -1], ['early_start' => 61], ['early_start' => '2'],
    ['count_jingle_mode' => 'false'],
    ['jingle_playlist_ids' => '2'], ['jingle_playlist_ids' => ['2']], ['jingle_playlist_ids' => [0]],
    ['longest_fit' => 1], ['length_tolerance' => -1], ['length_tolerance' => 101], ['max_wait' => ''],
] as $invalid) {
    rejects(static fn() => Settings::fromArray($invalid));
}

check(Media::parseIntro(null, 300) === null, 'Unknown is null.');

$at = static fn(int $second): DateTimeImmutable => new DateTimeImmutable('@' . $second);
$queueRow = static fn(int $id, bool $sent, int $cued, ?int $playlist = null, bool $jingle = false, bool $played = false)
    => [
        'id' => $id, 'is_played' => $played, 'sent_to_autodj' => $sent, 'timestamp_cued' => $at($cued),
        'playlist_id' => $playlist, 'is_jingle' => $playlist === null ? null : $jingle,
    ];
$lookahead = new Settings(playlistIds: [9], jinglePlaylistIds: [8], songsBeforeJingle: 2);
$queue = [
    $queueRow(10, true, 100, 1),
    $queueRow(11, true, 200, 1),
    $queueRow(12, false, 300, 1),
    $queueRow(13, false, 400, 5, true),
];
check(Queue::select($queue, [11], 2, $lookahead) === ['11'], 'A Jingle Mode track two songs ahead blocks.');
check(Queue::select($queue, [11], 1, $lookahead) === [], 'A jingle beyond the lookahead does not block.');
check(Queue::select($queue, [10], 2, $lookahead) === [], 'Count tracks after the planned song, not the queue head.');
check(Queue::select($queue, [12], 1, $lookahead) === ['12'], 'Unsent planned rows use their queue position.');
check(
    Queue::select($queue, [11], 2, new Settings(countJingleMode: false, songsBeforeJingle: 2)) === [],
    'Disabled Jingle Mode recognition is honoured.'
);
$played = [$queueRow(10, true, 100, 1, played: true), $queueRow(11, true, 200, 1), $queueRow(14, false, 300, 8)];
check(Queue::select($played, [10], 2, $lookahead) === ['10'], 'A playing song still sees later queued jingles.');
check(
    Queue::select([$queueRow(10, true, 100, 1, played: true), $queueRow(9, true, 50, 8), $queueRow(11, false, 300, 1)], [10], 1, $lookahead) === [],
    'An earlier sent but unplayed row is not after the playing song.'
);
check(Queue::select($played, [10], 1, $lookahead) === [], 'Respect the configured count for playing songs.');
check(
    Queue::select([$queueRow(11, true, 200, 1), $queueRow(12, false, 300, 9)], [11], 1, $lookahead) === ['11'],
    'The sweeper playlist itself counts as a jingle.'
);
check(
    Queue::select([$queueRow(11, true, 200, 1), $queueRow(12, false, 300)], [11], 2, $lookahead) === [],
    'Listener requests without a playlist are not jingles.'
);
check(Queue::select($queue, [99], 2, $lookahead) === [], 'Unknown or removed queue rows never block.');
check(Media::parseIntro('0', 300) === 0.0, 'No intro is zero.');
check(Media::parseIntro('11.5', 300) === 11.5, 'Decimal cue.');
foreach ([-1, 301, NAN, 'vocals', true, '30s+'] as $invalid) {
    rejects(static fn() => Media::parseIntro($invalid, 300));
}

$song = static fn(int $id, bool $sent = false, int $media = 0, array $extra = []): array => [
    'id' => $id, 'sent' => $sent, 'media_id' => $media ?: $id, 'request_id' => null, 'playlist_id' => 1,
    'is_jingle' => false, 'playlist_type' => 'default', 'playlist_order' => 'shuffle', 'planned' => false,
    ...$extra,
];
$due = ['songs_since_jingle' => 5, 'songs_since_sweeper' => 5, 'previous_song' => true, 'previous_clear' => true];
$gapSettings = new Settings(playlistIds: [9], songsAfterJingle: 1, songsAfterSweeper: 1);
$intros = static fn(int ...$ids): Closure => static fn(int $media): bool => in_array($media, $ids, true);
$alternating = [
    $song(30, true, extra: ['planned' => true]),
    $song(31, true, extra: ['is_jingle' => true]),
    $song(32, true),
    $song(33, true, extra: ['playlist_id' => 8]),
    $song(34, true, extra: ['planned' => true]),
];
foreach ([0 => ['30', '34'], 1 => ['30', '34'], 2 => ['30']] as $spacing => $expected) {
    check(
        Arrangement::playing(
            $alternating,
            $due,
            new Settings(jinglePlaylistIds: [8], songsAfterJingle: 0, songsAfterSweeper: $spacing)
        ) === $expected,
        'Alternating songs and jingles respect the post-sweeper song gap.'
    );
}
check(
    Arrangement::choose(
        [$song(31, true, extra: ['is_jingle' => true]), $song(32), $song(33)],
        ['songs_since_jingle' => 0, 'songs_since_sweeper' => 0, 'previous_song' => true, 'previous_clear' => true],
        new Settings(songsAfterJingle: 0, songsAfterSweeper: 1),
        3,
        $intros(33)
    ) === [32, 33],
    'A clear song before a jingle counts when choosing a replacement.'
);
check(
    Arrangement::choose([$song(21), $song(22), $song(23)], $due, $gapSettings, 3, $intros(23)) === [21, 23],
    'A due sweeper on a song without intro moves the first later song with one forward.'
);
check(
    Arrangement::choose([$song(21), $song(22)], $due, $gapSettings, 3, $intros(21, 22)) === null,
    'Nothing moves when the next song has a usable intro.'
);
check(
    Arrangement::choose([$song(21), $song(22)], $due, $gapSettings, 3, $intros(), $blocked) === null
        && $blocked === 'move_none',
    'Nothing moves when no queued song has an intro, and the reason is reported.'
);
check(
    Arrangement::choose([$song(21), $song(22)], $due, $gapSettings, 3, $intros(21, 22), $blocked) === null
        && $blocked === null,
    'No reason is reported when no move is needed.'
);
$sequential = ['playlist_order' => 'sequential'];
check(
    Arrangement::choose([$song(21), $song(23, extra: $sequential)], $due, $gapSettings, 3, $intros(23), $blocked) === null
        && $blocked === 'move_sequential',
    'A sequential song with an intro is reported as the reason.'
);
$fresh = ['songs_since_jingle' => 0, 'songs_since_sweeper' => 5, 'previous_song' => false, 'previous_clear' => true];
check(
    Arrangement::choose([$song(21), $song(22)], $fresh, $gapSettings, 3, $intros(22)) === null,
    'Nothing moves while the spacing rules do not allow a sweeper yet.'
);
check(
    Arrangement::choose([$song(20, true, extra: ['planned' => true]), $song(21), $song(22)], $due, $gapSettings, 3, $intros(22))
        === null,
    'A sweeper planned on the song already sent resets the gap for the next song.'
);
check(
    Arrangement::choose([$song(20, true), $song(21), $song(22)], $due, $gapSettings, 3, $intros(22)) === [21, 22],
    'A sent song without sweeper keeps the sweeper due.'
);
$withSequential = new Settings(playlistIds: [9], songsAfterJingle: 1, songsAfterSweeper: 1, swapSequential: true);
check(
    Arrangement::choose(
        [$song(21), $song(23, extra: $sequential), $song(25, extra: ['is_jingle' => true]),
            $song(26, extra: ['playlist_id' => 8]), $song(27, extra: ['excluded' => true]),
            $song(22, extra: ['request_id' => 4, 'playlist_id' => null, 'playlist_type' => null])],
        $due,
        new Settings(playlistIds: [9], songsAfterJingle: 1, songsAfterSweeper: 1, jinglePlaylistIds: [8]),
        6,
        $intros(22, 23, 25, 26, 27)
    ) === null,
    'Sequential songs by default, jingles, additional jingle playlists, excluded playlists and requests never move.'
);
check(
    Arrangement::choose([$song(21), $song(23, extra: $sequential)], $due, $withSequential, 3, $intros(23)) === [21, 23],
    'Sequential songs move when allowed.'
);
check(
    Arrangement::choose([$song(21, extra: $sequential), $song(22)], $due, $gapSettings, 3, $intros(22)) === null
        && Arrangement::choose([$song(21, extra: $sequential), $song(22)], $due, $withSequential, 3, $intros(22))
            === [21, 22],
    'A sequential next song keeps its place unless sequential songs may move.'
);
check(
    Arrangement::choose(
        [$song(21), $song(24, extra: ['playlist_type' => 'once_per_x_songs'])],
        $due,
        $gapSettings,
        3,
        $intros(24)
    ) === [21, 24],
    'Songs from interval playlists that are not jingles may move.'
);
check(
    Arrangement::choose([$song(21, extra: ['excluded' => true]), $song(22)], $due, $gapSettings, 3, $intros(22)) === null,
    'A song from a playlist without sweepers keeps its place.'
);
check(
    Queue::isExcluded(305, ['00 - Rotation', 'Full Day Mix'], [7], ['News'])
        === false
        && Queue::isExcluded(7, null, [7], ['News'])
        && Queue::isExcluded(305, ['00 - Rotation', 'Full Day Mix'], [322], ['00 - Rotation']),
    'Exclusion matches the playlist itself or a selected group in the playlist chain.'
);
check(
    Arrangement::choose(
        [$song(21, extra: ['request_id' => 3, 'playlist_id' => null, 'playlist_type' => null]), $song(22)],
        $due,
        $gapSettings,
        3,
        $intros(22)
    ) === null,
    'A requested song without intro stays in its queue position.'
);
$moveDefaults = Settings::fromArray([]);
check(!$moveDefaults->swapSequential && $moveDefaults->excludedPlaylistIds === [], 'New options are off and empty by default.');
rejects(static fn() => Settings::fromArray(['excluded_playlist_ids' => [0]]));
rejects(static fn() => Settings::fromArray(['excluded_playlist_ids' => 'news']));
rejects(static fn() => Settings::fromArray(['swap_sequential' => 'yes']));
check(
    Arrangement::choose(
        [$song(21), $song(22), $song(23, extra: ['is_jingle' => true]), $song(24)],
        $due,
        new Settings(playlistIds: [9], songsAfterJingle: 1, songsAfterSweeper: 1, songsBeforeJingle: 2),
        4,
        $intros(22, 24),
        $blocked
    ) === null && $blocked === 'move_jingle',
    'A moved song must still respect the songs-before-a-jingle rule.'
);
check(
    Arrangement::choose([$song(21), $song(22)], $due, $gapSettings, 3, $intros(22)) === [21, 22]
        && Arrangement::choose([$song(21, true), $song(22, true)], $due, $gapSettings, 3, $intros(22)) === null,
    'Rows already sent to Liquidsoap never move.'
);
check(
    Arranger::window('annotate:autocue_cue_in="1.5",autocue_cue_out="200",autocue_start_next="190":/m.mp3', 210)
        === [1.5, 190.0],
    'Planning window uses AzuraCast cue values like the module.'
);
check(Arranger::window('/media/song.mp3', 210) === [0.0, 210.0], 'Without cue values the whole file is used.');
check(!Settings::fromArray([])->swapForIntro, 'Moving songs forward is off by default.');

$plan = static fn(int $jingle): array => ['jingle_id' => $jingle, 'song_id' => 7, 'played' => false, 'payload' => ['offset' => 3.5]];
$start = static fn(string $token, string $detail, string $title = 'Song'): array
    => ['event' => 'start', 'token' => $token, 'detail' => $detail, 'media_id' => '7', 'title' => $title, 'artist' => 'Artist'];
$timeline = ['plans' => ['5' => $plan(42), '9' => $plan(43), '10' => $plan(44)], 'decisions' => ['6' => 'no_intro', '11' => 'planned']];
$timeline = Planner::apply($timeline, $start('5', 'scheduled'));
check(
    $timeline['log'][0]['result'] === 'scheduled' && $timeline['log'][0]['jingle_id'] === 42
        && $timeline['log'][0]['song_id'] === 7 && $timeline['log'][0]['title'] === 'Song',
    'A song with a reserved sweeper is recorded when it starts.'
);
$timeline = Planner::apply($timeline, $start('5', 'scheduled'));
check(count($timeline['log']) === 1, 'A re-sent start event is recorded once.');
$timeline = Planner::apply($timeline, ['event' => 'played', 'token' => '5']);
check(
    count($timeline['log']) === 1 && $timeline['log'][0]['result'] === 'played' && $timeline['log'][0]['offset'] === 3.5
        && isset($timeline['history'][42]),
    'The sweeper start completes the song entry.'
);
$timeline = Planner::apply($timeline, $start('6', 'none'));
check($timeline['log'][0]['result'] === 'no_intro' && !isset($timeline['decisions']['6']), 'Planning reasons are shown.');
$timeline = Planner::apply($timeline, $start('7', 'after_jingle'));
check($timeline['log'][0]['result'] === 'after_jingle', 'Module reasons are shown.');
$timeline = Planner::apply($timeline, $start('8', 'none'));
check($timeline['log'][0]['result'] === 'not_planned', 'A song the plugin never saw is marked as not planned.');
$delayedAt = microtime(true) - 300;
$delayed = Planner::apply([], ['at' => $delayedAt] + $start('80', 'none'));
check($delayed['log'][0]['at'] === $delayedAt, 'A delayed start keeps its original event time.');
$delayed = Planner::apply($delayed, ['at' => $delayedAt + 2] + $start('80', 'none'));
check(count($delayed['log']) === 1 && $delayed['log'][0]['at'] === $delayedAt, 'A retried start keeps its original time.');
$failed = Planner::apply([], ['event' => 'release', 'token' => '81', 'detail' => 'error', 'at' => $delayedAt]);
$failed = Planner::apply($failed, ['at' => $delayedAt + 1] + $start('81', 'none'));
check($failed['log'][0]['result'] === 'error', 'An API failure stays a planning error when the song starts.');
$playedAt = microtime(true) - 200;
$delayed = Planner::apply(['plans' => ['82' => $plan(46)]], [
    'event' => 'played', 'token' => '82', 'at' => $playedAt,
]);
check(
    $delayed['history'][46] === $playedAt && $delayed['log'][0]['at'] === $playedAt,
    'Delayed playback reports retain the audible time for history and repetition protection.'
);
foreach (['invalid', -1, INF, microtime(true) + 3600] as $at) {
    rejects(static fn() => Planner::apply([], ['at' => $at] + $start('83', 'none')));
}
$timeline = Planner::apply($timeline, $start('9', 'scheduled'));
$timeline = Planner::apply($timeline, ['event' => 'release', 'token' => '9', 'detail' => 'skipped']);
check(
    $timeline['log'][0]['result'] === 'skipped' && $timeline['log'][0]['jingle_id'] === null && !isset($timeline['plans']['9']),
    'A released sweeper shows why it did not play.'
);
$timeline = Planner::apply($timeline, ['event' => 'release', 'token' => '10', 'detail' => 'settings']);
$timeline = Planner::apply($timeline, $start('10', 'none'));
check($timeline['log'][0]['result'] === 'settings', 'A release before the song starts keeps its reason.');
$timeline = Planner::apply($timeline, $start('11', 'none'));
check($timeline['log'][0]['result'] === 'unavailable', 'A planned sweeper the module could not load is reported.');
$timeline = Planner::apply($timeline, ['event' => 'start', 'token' => '', 'detail' => 'other', 'media_id' => '', 'title' => 'Live show', 'artist' => '']);
check(
    $timeline['log'][0]['result'] === 'other' && $timeline['log'][0]['song_id'] === null
        && $timeline['log'][0]['title'] === 'Live show',
    'Tracks outside the queue are listed with their title.'
);
$legacy = Planner::apply(['plans' => ['12' => $plan(45)]], ['event' => 'played', 'token' => '12']);
check(
    $legacy['log'][0]['result'] === 'played' && $legacy['log'][0]['jingle_id'] === 45,
    'Modules without start events still record played sweepers.'
);
$receiptAt = microtime(true) - 600;
$receipt = ['event' => 'played', 'token' => '90', 'at' => $receiptAt + 3.5,
    'jingle_id' => 47, 'offset' => 3.5, 'media_id' => '7', 'title' => 'Song', 'artist' => 'Artist'];
$recovered = Planner::apply([], ['at' => $receiptAt, 'jingle_id' => 47, 'offset' => 3.5] + $start('90', 'scheduled'));
check(
    $recovered['log'][0]['jingle_id'] === 47 && empty($recovered['history']),
    'A scheduled receipt preserves its sweeper identity without counting prefetch as playback.'
);
$recovered = Planner::apply($recovered, $receipt);
check(
    $recovered['log'][0]['result'] === 'played' && $recovered['log'][0]['at'] === $receiptAt
        && $recovered['log'][0]['offset'] === 3.5 && $recovered['history'][47] === $receiptAt + 3.5
        && empty($recovered['plans']),
    'A self-contained playback receipt survives a missing reservation without reviving it.'
);
check(Planner::apply($recovered, $receipt) === $recovered, 'A playback receipt remains idempotent without a reservation.');
$standalone = Planner::apply([], $receipt);
check(
    $standalone['log'][0]['result'] === 'played' && $standalone['log'][0]['song_id'] === 7
        && $standalone['log'][0]['title'] === 'Song' && $standalone['history'][47] === $receiptAt + 3.5,
    'Playback can be recorded when both the reservation and track-start event are missing.'
);
$oldModule = Planner::apply(['plans' => ['91' => $plan(48)]], $start('91', 'scheduled'));
unset($oldModule['plans']['91']);
$oldModule = Planner::apply($oldModule, ['event' => 'played', 'token' => '91', 'at' => $receiptAt]);
check(
    $oldModule['log'][0]['result'] === 'played' && $oldModule['history'][48] === $receiptAt
        && $oldModule['log'][0]['offset'] === 3.5,
    'Older playback events recover from the identity stored at track start.'
);
$unknown = Planner::apply([], $start('92', 'scheduled'));
$unknown = Planner::apply($unknown, ['event' => 'played', 'token' => '92']);
check(
    $unknown['log'][0]['result'] === 'played' && $unknown['log'][0]['jingle_id'] === null && empty($unknown['history']),
    'An older playback confirmation is not discarded when its sweeper identity is unavailable.'
);
$backlog = $recovered;
$backlog['log'][0]['result'] = 'scheduled';
$backlog['log'] = [...array_fill(0, 25, ['token' => '100', 'result' => 'after_sweeper']), ...$backlog['log']];
$backlog['history'][47] = $receiptAt + 100;
$backlog = Planner::apply($backlog, $receipt);
check(
    count($backlog['log']) === 26 && $backlog['log'][25]['result'] === 'played'
        && $backlog['history'][47] === $receiptAt + 100,
    'A long buffered backlog updates the existing song without moving repetition history backwards.'
);
check(Planner::apply($backlog, $receipt) === $backlog, 'Long-backlog playback retries do not duplicate entries.');
foreach ([
    ['jingle_id' => '47'], ['jingle_id' => -1], ['offset' => -1], ['offset' => INF], ['offset' => '3.5'],
    ['offset' => null],
] as $invalid) {
    rejects(static fn() => Planner::apply([], $invalid + $receipt));
}
$unconfirmedRows = \Plugin\AzuracastSweepers\Service\History::rows(
    [['at' => $receiptAt, 'result' => 'scheduled', 'offset' => 3.5]],
    []
);
check($unconfirmedRows[0]['offset'] === null, 'A planned offset is not presented as confirmed playback.');
$moved = Planner::apply(['moved' => ['13' => ['at' => 1, 'before' => 9]]], $start('13', 'none'));
check($moved['log'][0]['moved_before'] === 9 && !isset($moved['moved']['13']), 'A moved song is marked when it starts.');
$unmoved = Planner::apply(['unmoved' => ['14' => ['at' => 1, 'reason' => 'move_none']]], $start('14', 'none'));
check(
    $unmoved['log'][0]['unmoved'] === 'move_none' && !isset($unmoved['unmoved']['14']),
    'A song that could not be moved forward records why.'
);
check(Settings::fromArray([])->sweeperGap === 1, 'At least one other sweeper plays before a repeat by default.');
check(Settings::fromArray(['sweeper_gap' => 0])->sweeperGap === 0, 'Repeats can be allowed.');
rejects(static fn() => Settings::fromArray(['sweeper_gap' => -1]));
rejects(static fn() => Settings::fromArray(['sweeper_gap' => '2']));
$history = ['log' => [['jingle_id' => 5], ['jingle_id' => 6], ['jingle_id' => 7]]];
check(Selection::unavailable($history, 0, 4) === [], 'Gap 0 blocks nothing that is not reserved.');
check(Selection::unavailable($history, 1, 4) === [5], 'The last played sweeper waits for one other.');
check(Selection::unavailable($history, 2, 4) === [5, 6], 'A gap of two blocks the last two sweepers.');
check(Selection::unavailable($history, 1, 1) === [], 'A single sweeper can always repeat.');
check(Selection::unavailable($history, 5, 3) === [5, 6], 'The gap never exceeds the number of other sweepers.');
$timeline = ['log' => [
    ['jingle_id' => null, 'result' => 'no_intro'], ['jingle_id' => 44, 'result' => 'skipped'],
    ['jingle_id' => 5, 'result' => 'played'], ['jingle_id' => 6],
]];
check(
    Selection::unavailable($timeline, 2, 4) === [5, 6],
    'Only sweepers that actually played count; tracks without one do not.'
);
$pending = ['plans' => ['9' => ['jingle_id' => 8, 'played' => false], '10' => ['jingle_id' => 5, 'played' => true]]] + $history;
check(
    Selection::unavailable($pending, 1, 4) === [8] && Selection::unavailable($pending, 2, 4) === [8, 5],
    'A sweeper reserved for an upcoming song plays first and counts towards the gap.'
);
check(
    Selection::unavailable($pending, 1, 4, []) === [8, 5] && Selection::unavailable($pending, 1, 4, ['9']) === [8],
    'Only reservations that will play relax the repeat protection; dropped ones stay blocked.'
);
$prefetched = [$song(20, true, extra: ['planned' => true]), $song(23, true), $song(21)];
check(
    Arrangement::playing($prefetched, $due, $gapSettings) === ['20']
        && Arrangement::playing($prefetched, $fresh, $gapSettings) === [],
    'A sent song keeps its reservation only when the spacing rules let its sweeper play.'
);
$reverbDefaults = Settings::fromArray([]);
check(
    !$reverbDefaults->reverb && $reverbDefaults->reverbIntensity === 25.0 && $reverbDefaults->reverbLevel() === 0.0,
    'Reverb is off by default with a gentle 25% intensity ready.'
);
$withReverb = new Settings(margin: 0.3, reverb: true, reverbIntensity: 40);
check(abs($withReverb->reverbLevel() - 0.4) < 0.0001, 'Reverb level follows the intensity.');
check((new Settings(reverb: true, reverbIntensity: 0))->reverbLevel() === 0.0, 'Intensity 0 adds no reverb.');
$tight = Timing::fromArray(['cue_in' => 0, 'cue_out' => 3, 'cross_start_next' => 3], 3);
check(
    $tight->fit(10, 0, 10, new Settings(margin: 0.3)) == $tight->fit(10, 0, 10, $withReverb),
    'The reverb tail does not change which sweepers fit or their timing.'
);
rejects(static fn() => Settings::fromArray(['reverb_intensity' => 101]));
rejects(static fn() => Settings::fromArray(['reverb' => 1]));
check(Settings::fromArray(['swap_for_intro' => true])->swapForIntro, 'Moving songs forward can be switched on.');
rejects(static fn() => Settings::fromArray(['swap_for_intro' => 'yes']));
check(!Settings::fromArray([])->swapFromPlaylist, 'Same-playlist replacement is off by default.');
$replacementOnly = Settings::fromArray(['swap_from_playlist' => true]);
check(
    $replacementOnly->swapFromPlaylist && !$replacementOnly->swapForIntro
        && Settings::fromArray($replacementOnly->toArray())->swapFromPlaylist
        && $replacementOnly->revision() !== Settings::fromArray([])->revision(),
    'Replacement is independent, persists and refreshes the runtime revision.'
);
rejects(static fn() => Settings::fromArray(['swap_from_playlist' => 'yes']));
check(Settings::fromArray([])->replacementLimit === 2, 'The replacement limit defaults to two.');
foreach ([0, 1, 2, 1000] as $limit) {
    $limitedSettings = Settings::fromArray(['replacement_limit' => $limit]);
    check(
        $limitedSettings->replacementLimit === $limit
            && Settings::fromArray($limitedSettings->toArray())->replacementLimit === $limit,
        'The replacement limit persists including zero for unlimited.'
    );
}
foreach ([-1, 1001, 1.5, '2', true] as $invalid) {
    rejects(static fn() => Settings::fromArray(['replacement_limit' => $invalid]));
}
check(
    (new Settings(replacementLimit: 3))->revision() !== (new Settings())->revision(),
    'Replacement limit changes refresh the settings revision.'
);
check(
    Arrangement::replacement([$song(21), $song(22)], $due, $replacementOnly, 3, $intros())['id'] === 21,
    'Only the next unsent song is proposed for replacement.'
);
foreach ([
    ['request_id' => 3], ['playlist_id' => null], ['planned' => true],
    ['playlist_order' => 'sequential'], ['excluded' => true], ['is_jingle' => true],
] as $extra) {
    check(
        Arrangement::replacement([$song(21, extra: $extra)], $due, $replacementOnly, 3, $intros()) === null,
        'Protected entries cannot be replaced: ' . json_encode($extra)
    );
}
check(
    Arrangement::replacement([$song(21, extra: $sequential)], $due, $withSequential, 3, $intros())['id'] === 21,
    'The shared sequential opt-in also allows replacement.'
);
check(
    Arrangement::replacement([$song(21)], $fresh, $gapSettings, 3, $intros()) === null
        && Arrangement::replacement([$song(21)], $due, $gapSettings, 3, $intros(21)) === null,
    'Replacement respects spacing and leaves an already usable intro alone.'
);
check(
    Arrangement::replacement(
        [$song(21), $song(22, extra: ['is_jingle' => true])],
        $due,
        new Settings(songsBeforeJingle: 1),
        3,
        $intros(),
        $blocked
    ) === null && $blocked === 'move_jingle',
    'Replacement cannot bypass the before-jingle spacing rule.'
);
$replaced = Planner::apply(
    ['moved' => ['13' => ['at' => 1, 'before' => 9, 'replacement' => true]]],
    $start('13', 'none')
);
check(
    $replaced['log'][0]['replaced_before'] === 9 && !isset($replaced['log'][0]['moved_before'])
        && !isset($replaced['moved']['13']),
    'The replacement is distinguished from a forward move only when the song actually starts.'
);

$directory = sys_get_temp_dir() . '/sweepers-test-' . bin2hex(random_bytes(6));
mkdir($directory);
$state = new State();
try {
    check($state->read($directory) === [], 'Empty state.');
    $state->update($directory, static fn() => ['history' => ['42' => 100]]);
    check($state->read($directory)['history'][42] === 100, 'State persists.');
    try {
        $state->update($directory, static fn() => throw new RuntimeException('Interrupted update.'));
    } catch (RuntimeException) {
    }
    check($state->read($directory)['history'][42] === 100, 'An interrupted update preserves the previous state.');
    check(glob($directory . '/sweepers-*') === [], 'No abandoned temporary state.');
    file_put_contents($directory . '/sweepers.json', json_encode(['history' => ['42' => 100], 'log' => [['at' => 5.5]]]));
    check($state->read($directory)['log'] === [['at' => 5.5]], 'An existing timeline is still read.');
    check(
        json_decode(file_get_contents($directory . '/sweepers-history.json'), true) === [['at' => 5.5]]
            && json_decode(file_get_contents($directory . '/sweepers.json'), true) === ['history' => ['42' => 100]],
        'An existing timeline moves into its own file.'
    );
    $state->update($directory, static fn(array $data) => ['history' => ['42' => 200]] + $data);
    check(
        $state->read($directory)['log'] === [['at' => 5.5]] && $state->read($directory)['history'][42] === 200,
        'State changes keep the timeline.'
    );
    $state->update($directory, static function (array $data): array {
        unset($data['log']);

        return $data;
    });
    check(!isset($state->read($directory)['log']), 'A cleared timeline stays cleared.');
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $user = posix_getpwnam('nobody');
        check($user !== false, 'A non-root account is available for ownership checks.');
        chown($directory, $user['uid']);
        chgrp($directory, $user['gid']);
        $state->update($directory, static fn(array $data) => [
            'history' => ['42' => 300], 'log' => [['at' => 6.5]],
        ] + $data);
        clearstatcache();
        foreach (['sweepers.json', 'sweepers-history.json'] as $name) {
            check(fileowner($directory . '/' . $name) === $user['uid'], 'Root maintenance keeps the directory owner.');
            check(filegroup($directory . '/' . $name) === $user['gid'], 'Root maintenance keeps the directory group.');
            check((fileperms($directory . '/' . $name) & 0777) === 0600, 'State files stay private.');
        }
        check(fileowner($directory . '/sweepers.lock') === $user['uid'], 'Root maintenance keeps the lock owner.');
        check(filegroup($directory . '/sweepers.lock') === $user['gid'], 'Root maintenance keeps the lock group.');
    }
} finally {
    foreach (glob($directory . '/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
}

echo $checks . " checks passed.\n";
