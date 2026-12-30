<?php

declare(strict_types=1);

namespace Plugin\AzuracastSweepers\ValueObject;

final readonly class Timing
{
    public const float MAX_PRE_ROLL_SECONDS = 60.0;

    public function __construct(
        public float $cueIn,
        public float $cueOut,
        public float $handover,
        public float $gainDb = 0.0
    ) {
    }

    public static function fromArray(array $data, float $duration): ?self
    {
        $cueIn = $data['cue_in'] ?? null;
        $cueOut = $data['cue_out'] ?? null;
        $fadeOut = $data['fade_out'] ?? 0.0;

        foreach ([$cueIn, $cueOut, $fadeOut, $duration] as $value) {
            if (!is_numeric($value) || !is_finite((float)$value)) {
                return null;
            }
        }

        $cueIn = (float)$cueIn;
        $cueOut = (float)$cueOut;
        if ($cueOut < 0) {
            $cueOut = $duration + $cueOut;
        }

        // AzuraCast can round AutoCue values to hundredths of a second, Liquidsoap to milliseconds.
        if ($cueOut > max($duration, round($duration, 2), round($duration, 3))) {
            return null;
        }
        $end = min($cueOut, $duration);
        $handover = $data['cross_start_next'] ?? ($end - (float)$fadeOut);
        $gain = str_replace(['dB', ' '], '', (string)($data['amplify'] ?? '0'));
        if (!is_numeric($handover) || !is_numeric($gain)) {
            return null;
        }

        $handover = (float)$handover;
        $gain = (float)$gain;
        if (
            !is_finite($handover) || !is_finite($gain)
            || $cueIn < 0 || $end <= $cueIn
            || (float)$fadeOut < 0 || $handover <= $cueIn || $handover > $cueOut || abs($gain) > 40
        ) {
            return null;
        }

        return new self($cueIn, $end, min($handover, $end), $gain);
    }

    // ReplayGain counts only where the station applies it to songs as well.
    public static function fromMetadata(array $metadata, float $duration, bool $replayGain = false): ?self
    {
        $value = static function (string $effective, string $cached) use ($metadata): mixed {
            $value = $metadata[$effective] ?? '';
            $value = $value !== '' ? $value : ($metadata[$cached] ?? null);

            return $value === '' ? null : $value;
        };
        $gainDb = self::decibels($metadata['liq_amplify'] ?? '');
        $trackGainDb = $replayGain ? self::decibels($metadata['liq_normalize_track_gain'] ?? '') : 0.0;
        if ($gainDb === null || $trackGainDb === null) {
            return null;
        }

        return self::fromArray([
            'cue_in' => $value('liq_cue_in', 'autocue_cue_in'),
            'cue_out' => $value('liq_cue_out', 'autocue_cue_out'),
            'cross_start_next' => $value('liq_cross_start_next', 'autocue_start_next'),
            'fade_out' => $value('liq_fade_out', 'autocue_fade_out') ?: 0.0,
            'amplify' => $gainDb + $trackGainDb,
        ], $duration);
    }

    // Liquidsoap reads gain metadata either as "<n> dB" or as a linear factor.
    private static function decibels(mixed $gain): ?float
    {
        $gain = trim((string)$gain);
        if ($gain === '') {
            return 0.0;
        }
        if (str_ends_with($gain, 'dB')) {
            $gain = trim(substr($gain, 0, -2));

            return is_numeric($gain) ? (float)$gain : null;
        }

        return is_numeric($gain) && (float)$gain > 0 ? 20 * log10((float)$gain) : null;
    }

    public function fit(float $introEnd, float $songCueIn, float $songCueOut, Settings $settings): ?array
    {
        foreach ([$introEnd, $songCueIn, $songCueOut] as $value) {
            if (!is_finite($value)) {
                return null;
            }
        }

        $body = $this->handover - $this->cueIn;
        $available = $introEnd - $songCueIn - $settings->margin;
        $offset = $available - $body;
        if ($settings->limitDelay && $offset > $settings->maxWait) {
            // Never later than the aligned start, so the body still fits.
            $offset = min($settings->earlyStart, $offset);
        }
        if (
            $songCueIn < 0 || $introEnd > $songCueOut || $offset < 0
            || $offset + $this->cueOut - $this->cueIn > $songCueOut - $songCueIn
        ) {
            return null;
        }

        return ['offset' => $offset, 'duck_duration' => $body];
    }

    public function fitWithPreRoll(
        ?float $introEnd,
        float $songCueIn,
        float $songCueOut,
        Settings $settings,
        bool $allowPreRoll
    ): ?array {
        if ($introEnd !== null && $introEnd > $songCueIn) {
            $fit = $this->fit($introEnd, $songCueIn, $songCueOut, $settings);
            if ($fit !== null) {
                return [...$fit, 'song_delay' => 0.0, 'pre_roll' => false];
            }
        }
        if (
            !$allowPreRoll || !is_finite($songCueIn) || !is_finite($songCueOut)
            || $songCueIn < 0 || $songCueOut <= $songCueIn
        ) {
            return null;
        }

        $body = $this->handover - $this->cueIn;
        $availableIntro = $introEnd !== null && is_finite($introEnd)
            && $introEnd > $songCueIn && $introEnd <= $songCueOut
            ? max(0.0, $introEnd - $songCueIn - $settings->margin)
            : 0.0;
        $songDelay = max(0.0, $body - $availableIntro);
        $remainingSweeper = $this->cueOut - $this->cueIn - $songDelay;
        if (
            $songDelay > self::MAX_PRE_ROLL_SECONDS
            || $remainingSweeper < 0 || $remainingSweeper > $songCueOut - $songCueIn
        ) {
            return null;
        }

        return [
            'offset' => 0.0,
            'duck_duration' => $body,
            'song_delay' => $songDelay,
            'pre_roll' => $songDelay > 0.0,
        ];
    }
}
