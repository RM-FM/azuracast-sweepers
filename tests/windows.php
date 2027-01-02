<?php

declare(strict_types=1);

// Mirrors AzuraCast's schedule items for the local tests; tests/schedule.php compares it with the real scheduler.
final readonly class Window
{
    /**
     * @param int $start Station time as HHMM, like AzuraCast stores it.
     * @param list<int> $days ISO weekdays; empty means every day.
     */
    public function __construct(
        public int $start,
        public int $end,
        public array $days = [],
        public ?string $startDate = null,
        public ?string $endDate = null
    ) {
    }

    public function contains(DateTimeImmutable $time, DateTimeZone $timezone): bool
    {
        $local = $time->setTimezone($timezone);
        $day = $local->format('Y-m-d');

        return ($this->days === [] || in_array((int)$local->format('N'), $this->days, true))
            && ($this->startDate === null || $day >= $this->startDate)
            && ($this->endDate === null || $day <= $this->endDate)
            && $local >= self::at($local, $this->start) && $local <= self::at($local, $this->end);
    }

    private static function at(DateTimeImmutable $day, int $time): DateTimeImmutable
    {
        return $day->setTime(intdiv($time, 100), $time % 100);
    }
}
