<?php

declare(strict_types=1);

namespace {
    $autoload = getenv('SWEEPER_AZURACAST_AUTOLOAD') ?: '/var/azuracast/www/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Run this test in the pinned AzuraCast image with an isolated sweepers_test database.');
    }
    require $autoload;
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Plugin\\AzuracastSweepers\\';
        if (str_starts_with($class, $prefix)) {
            require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        }
    });
}

namespace App\Doctrine {
    use Doctrine\ORM\EntityManagerInterface;

    abstract class Repository
    {
        public EntityManagerInterface $em;
    }
}

namespace App\Entity\Repository {
    abstract class AbstractStationBasedRepository extends \App\Doctrine\Repository
    {
    }

    final class StationPlaylistRepository
    {
    }
}

namespace App\Entity {
    use App\Entity\Enums\PlaylistOrders;
    use App\Entity\Enums\PlaylistSources;
    use Doctrine\Common\Collections\ArrayCollection;
    use Doctrine\Common\Collections\Collection;
    use Doctrine\ORM\Mapping as ORM;

    #[ORM\Entity, ORM\Table(name: 'replacement_station')]
    final class Station
    {
        #[ORM\Id, ORM\Column]
        public int $id = 1;

        public string $short_name = 'replacement_test';

        public string $radio_config_dir = '';

        public object $backend_config;

        public object $media_storage_location;

        public function getRadioConfigDir(): string
        {
            return $this->radio_config_dir;
        }
    }

    #[ORM\Entity, ORM\Table(name: 'replacement_playlist')]
    final class StationPlaylist
    {
        #[ORM\Id, ORM\Column]
        public int $id = 1;

        #[ORM\ManyToOne]
        public Station $station;

        #[ORM\Column]
        public string $name = 'Music';

        #[ORM\Column]
        public bool $is_enabled = true;

        #[ORM\Column]
        public bool $is_jingle = false;

        #[ORM\Column]
        public bool $avoid_duplicates = false;

        #[ORM\Column]
        public bool $merge = false;

        #[ORM\Column(name: 'playback_order', enumType: PlaylistOrders::class)]
        public PlaylistOrders $order = PlaylistOrders::Shuffle;

        #[ORM\Column(enumType: PlaylistSources::class)]
        public PlaylistSources $source = PlaylistSources::Songs;

        #[ORM\OneToMany(mappedBy: 'playlist', targetEntity: StationPlaylistMedia::class)]
        public Collection $media_items;

        public function __construct(Station $station)
        {
            $this->station = $station;
            $this->media_items = new ArrayCollection();
        }

        public function backendMerge(): bool
        {
            return $this->merge;
        }
    }

    #[ORM\Entity, ORM\Table(name: 'replacement_media')]
    final class StationMedia implements Interfaces\SongInterface
    {
        use Traits\HasSongFields;

        #[ORM\Id, ORM\Column]
        public int $id;

        #[ORM\Column]
        public int $storage_location_id;

        #[ORM\Column]
        public float $length = 180.0;

        #[ORM\OneToMany(mappedBy: 'media', targetEntity: StationPlaylistMedia::class)]
        public Collection $playlists;

        public function __construct(Station $station, int $id)
        {
            $this->storage_location_id = $station->media_storage_location->id;
            $this->id = $id;
            $this->title = 'Title ' . $id;
            $this->artist = 'Artist ' . $id;
            $this->updateMetaFields();
            $this->playlists = new ArrayCollection();
        }

        public function getCalculatedLength(): float
        {
            return $this->length;
        }
    }

    #[ORM\Entity, ORM\Table(name: 'replacement_request')]
    final class StationRequest
    {
        #[ORM\Id, ORM\Column]
        public int $id;
    }

    #[ORM\Entity, ORM\Table(name: 'replacement_folder')]
    final class StationPlaylistFolder
    {
        #[ORM\Id, ORM\Column]
        public int $id;

        #[ORM\OneToMany(mappedBy: 'folder', targetEntity: StationPlaylistMedia::class)]
        public Collection $media_items;
    }
}

namespace {
    use App\Entity\Enums\PlaylistOrders;
    use App\Entity\Enums\PlaylistSources;
    use App\Entity\Repository\CustomFieldRepository;
    use App\Entity\Repository\StationPlaylistMediaRepository;
    use App\Entity\Repository\StationPlaylistRepository;
    use App\Entity\Repository\StationQueueRepository;
    use App\Entity\Station;
    use App\Entity\StationMedia;
    use App\Entity\StationPlaylist;
    use App\Entity\StationPlaylistFolder;
    use App\Entity\StationPlaylistMedia;
    use App\Entity\StationQueue;
    use App\Entity\StationRequest;
    use App\Lock\LockFactory;
    use App\Radio\AutoDJ\DuplicatePrevention;
    use Doctrine\DBAL\DriverManager;
    use Doctrine\ORM\EntityManager;
    use Doctrine\ORM\ORMSetup;
    use Doctrine\ORM\Tools\SchemaTool;
    use DoctrineExtensions\Query\Mysql\Rand;
    use Plugin\AzuracastSweepers\Service\LinkSync;
    use Plugin\AzuracastSweepers\Service\Media;
    use Plugin\AzuracastSweepers\Service\PlaylistReplacement;
    use Plugin\AzuracastSweepers\Service\State;
    use Plugin\AzuracastSweepers\ValueObject\Links;
    use Plugin\AzuracastSweepers\ValueObject\Settings;
    use Symfony\Component\EventDispatcher\EventDispatcher;
    use Symfony\Component\Lock\Store\FlockStore;

    $connection = DriverManager::getConnection([
        'driver' => 'pdo_mysql',
        'host' => getenv('SWEEPER_TEST_DB_HOST') ?: '127.0.0.1',
        'user' => 'root',
        'password' => getenv('SWEEPER_TEST_DB_PASSWORD') ?: '',
        'dbname' => 'sweepers_test',
    ]);
    $configuration = ORMSetup::createAttributeMetadataConfiguration([], true);
    $configuration->enableNativeLazyObjects(true);
    $configuration->addCustomNumericFunction('RAND', Rand::class);
    $em = new EntityManager($connection, $configuration);
    $entities = [
        Station::class, StationPlaylist::class, StationMedia::class, StationPlaylistFolder::class,
        StationRequest::class, StationQueue::class, StationPlaylistMedia::class,
    ];
    $metadata = array_map($em->getClassMetadata(...), $entities);
    $schema = new SchemaTool($em);
    $schema->dropSchema($metadata);
    $schema->createSchema($metadata);

    $playlists = new StationPlaylistRepository();
    $queue = new StationQueueRepository($playlists);
    $queue->em = $em;
    // Older AzuraCast releases take only the queue repository and ignore the extra argument.
    $playlistMedia = new StationPlaylistMediaRepository($queue, $playlists);
    $playlistMedia->em = $em;
    $duplicates = new DuplicatePrevention();
    $duplicates->setLogger(new \Monolog\Logger('replacement-test'));
    $locks = new LockFactory(new FlockStore(), new \Monolog\Logger('replacement-lock-test'));
    $library = new Media($em, new CustomFieldRepository(), new EventDispatcher());
    $replacement = new PlaylistReplacement($em, $playlistMedia, $queue, $duplicates, $locks, $library);
    $station = new Station();
    $station->media_storage_location = (object)['id' => 1];
    $station->backend_config = new class {
        public int $duplicate_prevention_time_range = 30;

        public function getDuplicatePreventionArtistTimeRange(): int
        {
            return 60;
        }
    };
    $playlist = new StationPlaylist($station);
    $group = new StationPlaylist($station);
    $group->id = 2;
    $group->name = 'Rotation';
    $em->persist($station);
    $em->persist($playlist);
    $em->persist($group);
    $media = [];
    $slots = [];
    foreach (range(1, 7) as $id) {
        $media[$id] = new StationMedia($station, $id);
        $media[$id]->length += $id;
        $slots[$id] = new StationPlaylistMedia($playlist, $media[$id]);
        $slots[$id]->weight = $id * 10;
        $em->persist($media[$id]);
        $em->persist($slots[$id]);
    }
    $slots[1]->played(100);
    $slots[2]->played(200);
    $slots[5]->played(500);
    $slots[7]->played(700);
    $current = StationQueue::fromMedia($station, $media[2]);
    $current->playlist = $playlist;
    $current->is_played = true;
    $current->timestamp_played = new DateTimeImmutable('-1 minute');
    $target = StationQueue::fromMedia($station, $media[1]);
    $target->playlist = $playlist;
    $target->playlist_chain = ['Rotation', 'Music'];
    $target->timestamp_played = new DateTimeImmutable('+3 minutes');
    $upcoming = StationQueue::fromMedia($station, $media[5]);
    $upcoming->playlist = $playlist;
    $upcoming->timestamp_played = new DateTimeImmutable('+6 minutes');
    foreach ([$current, $target, $upcoming] as $entity) {
        $em->persist($entity);
    }
    $em->flush();
    $checks = 0;
    $check = static function (bool $valid, string $message) use (&$checks): void {
        $checks++;
        if (!$valid) {
            throw new RuntimeException($message);
        }
    };
    $check($library->trackCounts([1, 2]) === [1 => 7], 'Files are counted per playlist; empty playlists are left out.');
    $check($library->trackCounts([]) === [], 'Without playlists nothing is counted.');
    $settings = new Settings(swapFromPlaylist: true);
    $snapshot = static fn(): array => [
        'id' => $target->id, 'playlist_id' => $playlist->id, 'media_id' => $target->media_id,
        'playlist_chain' => $target->playlist_chain,
    ];
    $replace = static function (callable $usable, ?Settings $options = null) use (
        $replacement, $station, $snapshot, $current, $settings, &$reason
    ): ?int {
        return $replacement->replace($station, $snapshot(), (string)$current->id, $options ?? $settings, $usable, $reason);
    };
    $flags = static fn(): array => $connection->fetchAllAssociative(
        'SELECT id, weight, is_queued, last_played FROM station_playlist_media ORDER BY id'
    );

    $before = $flags();
    $nativeLock = $locks->createLock('nowplaying_' . $station->short_name, 60);
    $nativeLock->acquire();
    $started = hrtime(true);
    $check(
        $replace(static fn(): bool => true) === null && $reason === 'replace_busy',
        'The native NowPlaying queue-builder lock prevents concurrent rotation selection.'
    );
    $check(hrtime(true) - $started >= 300_000_000, 'A held lock is retried until the budget nearly expires.');
    $nativeLock->release();
    if (function_exists('pcntl_fork') && function_exists('posix_kill')) {
        $holder = pcntl_fork();
        if ($holder === 0) {
            $briefLock = $locks->createLock('nowplaying_' . $station->short_name, 60);
            $briefLock->acquire();
            usleep(150_000);
            $briefLock->release();
            // A regular exit would close the database connection shared with the parent.
            posix_kill(posix_getpid(), SIGKILL);
        }
        usleep(30_000);
        $check(
            $replace(static fn(): bool => false) === null && $reason === 'replace_none',
            'A queue build that finishes within the budget does not block replacement.'
        );
        pcntl_waitpid($holder, $status);
    } else {
        echo "pcntl unavailable; lock release retry not exercised.\n";
    }
    $check($replace(static function (): bool {
        usleep(510_000);

        return true;
    }) === null && $reason === 'replace_timeout', 'An expired scan never commits a late replacement.');
    $check($flags() === $before, 'Busy or timed-out selection consumes nothing.');
    $check($replace(static fn(): bool => false) === null && $reason === 'replace_none', 'No match is a no-op.');
    $check($flags() === $before, 'Unmatched candidates are not consumed.');
    $check($replace(static fn(int $id): bool => in_array($id, [1, 2, 5], true)) === null, 'Current and queued excluded.');
    $target->autodj_custom_uri = 'custom:protected';
    $em->flush();
    $check($replace(static fn(): bool => true) === null, 'Custom URI queue entries are never overwritten.');
    $target->autodj_custom_uri = null;
    $request = new StationRequest();
    $request->id = 1;
    $em->persist($request);
    $target->request = $request;
    $em->flush();
    $check($replace(static fn(): bool => true) === null, 'Listener requests are never replaced.');
    $target->request = null;
    $media[4]->storage_location_id = 99;
    $em->flush();
    $check($replace(static fn(int $id): bool => $id === 4) === null, 'Foreign storage is rejected by the media helper.');
    $media[4]->storage_location_id = 1;
    $em->flush();
    $urgent = StationQueue::fromMedia($station, $media[2]);
    $urgent->playlist = $playlist;
    $urgent->timestamp_cued = $target->timestamp_cued->modify('-1 minute');
    $urgent->timestamp_played = $target->timestamp_played;
    $check($replace(static function (int $id) use ($em, $urgent): bool {
        $em->persist($urgent);
        $em->flush();

        return $id === 3;
    }) === null && $reason === 'replace_changed', 'A newly inserted earlier queue entry invalidates the target.');
    $em->remove($urgent);
    $em->flush();
    $playlist->order = PlaylistOrders::Sequential;
    $em->flush();
    $check($replace(static fn(): bool => true) === null && $reason === 'replace_ineligible', 'Sequential needs opt-in.');
    $check(
        $replace(static fn(int $id): bool => $id >= 3, new Settings(swapSequential: true)) === 3,
        'Native sequential order chooses the first eligible rotation slot.'
    );
    $em->refresh($target);
    foreach ($slots as $slot) {
        $em->refresh($slot);
    }
    $check($target->media_id === 3 && $target->song_id === $media[3]->song_id, 'Native song identity is replaced.');
    $check($target->duration === 183.0 && $target->title === 'Title 3', 'Native duration and metadata are replaced.');
    $check($target->playlist_chain === ['Rotation', 'Music'] && !$target->sent_to_autodj, 'Slot and chain stay intact.');
    $check(
        $slots[1]->is_queued && $slots[1]->weight === 10 && $slots[1]->last_played === 100,
        'Displaced membership is restored without changing its weight or historical selection timestamp.'
    );
    $check(
        !$slots[3]->is_queued && $slots[3]->last_played === $target->timestamp_played->getTimestamp(),
        'Selected membership is consumed once at the target play time.'
    );
    $check($replace(static fn(int $id): bool => $id === 1, new Settings(swapSequential: true)) === 1, 'Restored returns.');
    $em->refresh($target);
    $check($replace(static fn(int $id): bool => $id === 3, new Settings(swapSequential: true)) === 3, 'No per-song cap.');
    $em->refresh($target);

    $playlist->order = PlaylistOrders::Shuffle;
    $group->avoid_duplicates = true;
    $media[4]->artist = $media[2]->artist;
    $media[4]->text = null;
    $media[4]->updateMetaFields();
    $media[6]->artist = $media[3]->artist;
    $media[6]->text = null;
    $media[6]->updateMetaFields();
    $em->flush();
    $before = $flags();
    $check(
        $replace(static fn(int $id): bool => $id === 4) === null && $reason === 'replace_duplicates',
        'Actual native duplicate prevention honors the group artist rule.'
    );
    $check($flags() === $before, 'Rejected repetition leaves both rotation entries unchanged.');
    $check(
        $replace(static fn(int $id): bool => in_array($id, [4, 6], true)) === 6,
        'The next fitting nonduplicate wins; the displaced artist is not mistaken for actual playback history.'
    );
    $em->refresh($target);
    $group->avoid_duplicates = false;
    $playlist->avoid_duplicates = true;
    $em->flush();
    $check($replace(static fn(int $id): bool => $id === 4) === null, 'Leaf duplicate prevention also applies.');
    $playlist->avoid_duplicates = false;
    $em->flush();
    $check($replace(static fn(int $id): bool => $id === 4) === 4, 'Disabled duplicate prevention is not forced on.');
    $em->refresh($target);

    $playlist->order = PlaylistOrders::Random;
    $em->flush();
    $check($replace(static fn(int $id): bool => $id === 7) === 7, 'Native random includes consumed rotation slots.');
    $em->refresh($target);
    $group->merge = true;
    $em->flush();
    $check($replace(static fn(): bool => true) === null && $reason === 'replace_ineligible', 'Merged group skipped.');
    $group->merge = false;
    $playlist->merge = true;
    $em->flush();
    $check($replace(static fn(): bool => true) === null, 'Merged playlist skipped.');
    $playlist->merge = false;
    $playlist->source = PlaylistSources::RemoteUrl;
    $em->flush();
    $check($replace(static fn(): bool => true) === null, 'Remote playlists skipped.');
    $playlist->source = PlaylistSources::Songs;
    $em->flush();

    $before = $flags();
    $check($replace(static function (int $id) use ($connection, $target): bool {
        $connection->executeStatement('UPDATE station_queue SET sent_to_autodj = 1 WHERE id = ?', [$target->id]);

        return $id === 1;
    }) === null && $reason === 'replace_changed', 'Concurrent send refuses replacement.');
    $check($flags() === $before && $em->isOpen(), 'Send race preserves rotation and a usable entity manager.');
    $connection->executeStatement('UPDATE station_queue SET sent_to_autodj = 0 WHERE id = ?', [$target->id]);
    $check($replace(static function (int $id) use ($connection, $slots): bool {
        $connection->executeStatement(
            'UPDATE station_playlist_media SET is_queued = 0 WHERE id = ?',
            [$slots[1]->id]
        );

        return $id === 1;
    }, new Settings(swapSequential: true)) === 1, 'Random selection does not require the queued flag.');
    $em->refresh($target);
    $playlist->order = PlaylistOrders::Shuffle;
    $slots[3]->is_queued = true;
    $em->persist($slots[3]);
    $em->flush();
    $before = $flags();
    $check($replace(static function (int $id) use ($connection, $slots): bool {
        $connection->executeStatement(
            'UPDATE station_playlist_media SET is_queued = 0 WHERE id = ?',
            [$slots[3]->id]
        );

        return $id === 3;
    }) === null && $reason === 'replace_changed', 'Concurrent rotation consumption is refused.');
    $check($em->isOpen(), 'Rotation race leaves the entity manager usable.');
    $connection->executeStatement(
        <<<'SQL'
            CREATE TRIGGER replacement_abort BEFORE UPDATE ON station_playlist_media
            FOR EACH ROW BEGIN
                IF NEW.media_id = 6 AND NEW.is_queued = 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected rotation failure';
                END IF;
            END
        SQL
    );
    $before = $flags();
    $failed = false;
    try {
        $replace(static fn(int $id): bool => $id === 6);
    } catch (\Doctrine\DBAL\Exception\DriverException $exception) {
        if (!str_contains($exception->getMessage(), 'injected rotation failure')) {
            throw $exception;
        }
        $failed = true;
    } finally {
        $connection->executeStatement('DROP TRIGGER replacement_abort');
    }
    $check($failed, 'Database errors surface rather than pretending a replacement succeeded.');
    $check(
        $flags() === $before && (int)$connection->fetchOne(
            'SELECT media_id FROM station_queue WHERE id = ?',
            [$target->id]
        ) === $target->media_id && $em->isOpen(),
        'Queue identity and both rotation slots roll back together after a late database failure.'
    );
    $em->refresh($target);
    $connection->executeStatement('UPDATE station_playlist_media SET is_queued = (media_id = 6)');
    $check($replace(static fn(): bool => true) === 6, 'The remaining round is used before songs already played.');
    $em->refresh($target);
    $connection->executeStatement('UPDATE station_playlist_media SET is_queued = 0');
    $weights = array_column($flags(), 'weight', 'id');
    $oldest = (int)$connection->fetchOne(
        'SELECT media_id FROM station_playlist_media WHERE media_id NOT IN (?, 2, 5) ORDER BY last_played, weight LIMIT 1',
        [$target->media_id]
    );
    $check(
        $replace(static fn(): bool => true) === $oldest,
        'An exhausted round continues with the song played longest ago, without reshuffling.'
    );
    $check(
        (int)$connection->fetchOne('SELECT COUNT(*) FROM station_playlist_media WHERE is_queued = 1') === 1
            && array_column($flags(), 'weight', 'id') === $weights,
        'Only the displaced song returns to the round; AzuraCast still resets and reshuffles it.'
    );
    $em->refresh($target);
    $connection->executeStatement('UPDATE station_playlist_media SET is_queued = 0');
    $before = $flags();
    $check(
        $replace(static fn(int $id): bool => in_array($id, [2, 5], true)) === null && $reason === 'replace_none'
            && $flags() === $before,
        'Queued and current songs stay excluded when the round wraps.'
    );

    $jinglePlaylist = new StationPlaylist($station);
    $jinglePlaylist->id = 3;
    $jinglePlaylist->name = 'Jingles';
    $jinglePlaylist->is_jingle = true;
    $jinglePlaylist->order = PlaylistOrders::Sequential;
    $em->persist($jinglePlaylist);
    foreach ([11, 12, 13, 14] as $position => $id) {
        $media[$id] = new StationMedia($station, $id);
        $jingleSlot = new StationPlaylistMedia($jinglePlaylist, $media[$id]);
        $jingleSlot->weight = $position + 1;
        $em->persist($media[$id]);
        $em->persist($jingleSlot);
    }
    $connection->executeStatement('UPDATE station_queue SET sent_to_autodj = 1, is_played = 1');
    $directory = sys_get_temp_dir() . '/sweepers-links-' . getmypid();
    mkdir($directory);
    $station->radio_config_dir = $directory;
    $state = new State();
    $linkSync = new LinkSync($em, $locks, $replacement, $state);
    $linkSettings = new Settings(links: new Links(array_map(
        static fn(int $id): array => ['name' => 'Dropin ' . $id, 'media_ids' => [$id + 10, $id]],
        [11, 12, 13, 14]
    )));
    $round = static fn(): array => array_map('boolval', $connection->fetchAllKeyValue(
        'SELECT media_id, is_queued FROM station_playlist_media WHERE playlist_id = 3 ORDER BY weight'
    ));
    $setRound = static fn(array $queued) => $connection->executeStatement(
        'UPDATE station_playlist_media SET is_queued = media_id IN (' . implode(',', [0, ...$queued]) . ')'
            . ' WHERE playlist_id = 3'
    );
    $now = time();
    $queueJingle = static function (int $id, int $at, bool $sent) use ($em, $station, $media, $jinglePlaylist): void {
        $entry = StationQueue::fromMedia($station, $media[$id]);
        $entry->playlist = $jinglePlaylist;
        $entry->timestamp_played = new DateTimeImmutable('@' . $at);
        $entry->sent_to_autodj = $sent;
        $entry->is_played = $sent;
        $em->persist($entry);
        $em->flush();
    };
    $send = static function (array $data) use ($state, $directory, $linkSync, $station, $linkSettings, $connection): int {
        $state->update($directory, static fn(): array => $data);
        $linkSync->beforeSend($station, $linkSettings, $linkSettings->links, hrtime(true) + 1_000_000_000);
        $next = (int)$connection->fetchOne(
            'SELECT media_id FROM station_queue WHERE sent_to_autodj = 0 ORDER BY timestamp_cued, id LIMIT 1'
        );
        $connection->executeStatement('UPDATE station_queue SET sent_to_autodj = 1, is_played = 1');

        return $next;
    };

    $queueJingle(11, $now - 600, true);
    $queueJingle(11, $now + 120, false);
    $setRound([12, 13, 14]);
    $heard = [11 => $now - 600.0, 21 => $now - 2000.0, 22 => $now - 200.0, 23 => $now - 300.0, 24 => $now - 5000.0];
    $check(
        $send(['history' => $heard]) === 14 && $round() === [11 => true, 12 => true, 13 => true, 14 => false],
        'A restarted round gives the jingle that just played to the least recently heard free group.'
    );
    $heard[14] = $now + 120.0;
    $queueJingle(11, $now + 300, false);
    $setRound([12, 13]);
    $check(
        $send(['history' => $heard]) === 11 && $round() === [11 => false, 12 => true, 13 => true, 14 => false],
        'The least recently heard group keeps AzuraCast\'s choice.'
    );
    $heard[11] = $now + 300.0;
    $queueJingle(12, $now + 600, false);
    $setRound([13]);
    $check(
        $send(['history' => $heard + [22 => $now + 400.0]]) === 13
            && $round() === [11 => false, 12 => true, 13 => false, 14 => false],
        'A jingle whose sweeper was heard since the last jingle gives way.'
    );
    $queueJingle(12, $now + 900, false);
    $setRound([14]);
    $check(
        $send([
            'history' => $heard,
            'plans' => ['planned' => ['jingle_id' => 24, 'played' => false, 'expires_at' => time() + 60]],
        ]) === 12,
        'When the rest of the round is held back too, AzuraCast\'s choice stands.'
    );
    $queueJingle(13, $now + 1200, false);
    $setRound([]);
    $check($send(['history' => $heard + [23 => $now + 1100.0]]) === 13, 'Entries outside the round never take over.');

    $state->update($directory, static fn(): array => ['link_marks' => [
        12 => ['token' => 'old', 'at' => 4242, 'slots' => [
            (int)$connection->fetchOne('SELECT id FROM station_playlist_media WHERE media_id = 12') => [
                'queued' => true, 'last' => 77,
            ],
        ]],
    ], 'link_finalised' => ['old' => 1]]);
    $connection->executeStatement('UPDATE station_playlist_media SET is_queued = 0, last_played = 4242 WHERE media_id = 12');
    $em->clear();
    $linkSync->releaseMarks($station, hrtime(true) + 1_000_000_000);
    $check(
        $connection->fetchAssociative('SELECT is_queued, last_played FROM station_playlist_media WHERE media_id = 12')
            == ['is_queued' => 1, 'last_played' => 77]
            && !array_key_exists('link_marks', $state->read($directory))
            && !array_key_exists('link_finalised', $state->read($directory)),
        'Marks left by an earlier version return their jingles once.'
    );
    array_map(unlink(...), glob($directory . '/*') ?: []);
    rmdir($directory);
    echo $checks . " replacement checks passed using native AzuraCast repositories, entities and duplicate prevention.\n";
}
