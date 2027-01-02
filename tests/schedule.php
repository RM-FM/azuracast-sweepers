<?php

declare(strict_types=1);

// Compares the time slots used by the local tests with AzuraCast's own scheduler; run inside an AzuraCast image.

use App\Entity\Station;
use App\Entity\StationPlaylist;
use App\Entity\StationSchedule;
use App\Radio\AutoDJ\Scheduler;
use Monolog\Handler\NullHandler;
use Monolog\Logger;

require (getenv('SWEEPER_AZURACAST_AUTOLOAD') ?: '/var/azuracast/www/vendor/autoload.php');
require __DIR__ . '/windows.php';

$scheduler = (new ReflectionClass(Scheduler::class))->newInstanceWithoutConstructor();
$scheduler->setLogger(new Logger('schedule-test', [new NullHandler()]));
$station = new Station();
$station->timezone = 'Europe/Berlin';
$timezone = new DateTimeZone('Europe/Berlin');
$weekdays = [1, 2, 3, 4, 5];
$windows = [
    'weekday mornings' => new Window(500, 900, $weekdays),
    'a playlist that ends' => new Window(0, 2359, endDate: '2027-01-08'),
    'a playlist that starts' => new Window(0, 2359, startDate: '2027-01-08'),
    'nights with a clock change' => new Window(130, 400),
    'Sundays' => new Window(600, 1200, [7]),
];
$checks = 0;
foreach ($windows as $name => $window) {
    $playlist = new StationPlaylist($station);
    $item = new StationSchedule($playlist);
    $item->start_time = $window->start;
    $item->end_time = $window->end;
    $item->days = $window->days;
    $item->start_date = $window->startDate;
    $item->end_date = $window->endDate;
    $playlist->schedule_items->add($item);
    $active = 0;
    foreach (['2027-01-07' => 5, '2027-03-26' => 4, '2027-10-29' => 4] as $from => $days) {
        $time = (new DateTimeImmutable($from, $timezone))->getTimestamp();
        for ($end = $time + $days * 86400; $time < $end; $time += 300) {
            $now = new DateTimeImmutable('@' . $time, new DateTimeZone('UTC'));
            $expected = $window->contains($now, $timezone);
            $active += $expected ? 1 : 0;
            ++$checks;
            if ($scheduler->isPlaylistScheduledToPlayNow($playlist, $now, true) !== $expected) {
                throw new RuntimeException('AzuraCast schedules ' . $name . ' differently at ' . $now->format('c'));
            }
        }
    }
    if ($active === 0) {
        throw new RuntimeException('The compared times never reach ' . $name . '.');
    }
}
echo $checks . " time slots match AzuraCast's scheduler.\n";
