<?php

/**
 * Site-wide folder resync schedule in the WordPress timezone.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use DateTimeImmutable;
use InvalidArgumentException;

final class RecalculationScheduleService
{
    public const OPTION = 'foldsnap_opt_resync_schedule';

    /**
     * Read the validated schedule, supplying defaults for existing sites.
     *
     * @return array{frequency:string,time:string,weekday:int}
     */
    public function get(): array
    {
        $value = get_option(self::OPTION, []);
        $value = is_array($value) ? $value : [];
        return [
            'frequency' => in_array($value['frequency'] ?? null, ['disabled', 'daily', 'weekly'], true) ? $value['frequency'] : 'weekly',
            'time'      => is_string($value['time'] ?? null) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value['time']) ? $value['time'] : '03:00',
            'weekday'   => is_int($value['weekday'] ?? null) && $value['weekday'] >= 0 && $value['weekday'] <= 6 ? $value['weekday'] : 1,
        ];
    }

    /**
     * Validate and save the schedule, then reconcile the pending automatic run.
     *
     * @param string $frequency Disabled, daily or weekly.
     * @param string $time      Local HH:MM.
     * @param int    $weekday   Sunday (0) through Saturday (6).
     *
     * @return void
     */
    public function save(string $frequency, string $time, int $weekday): void
    {
        if (
            ! in_array($frequency, ['disabled', 'daily', 'weekly'], true)
            || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)
            || $weekday < 0 || $weekday > 6
        ) {
            throw new InvalidArgumentException(esc_html__('Choose a valid resync frequency, time and weekday.', 'foldsnap'));
        }
        update_option(self::OPTION, ['frequency' => $frequency, 'time' => $time, 'weekday' => $weekday], false);
        $this->ensureScheduled();
    }

    /**
     * Schedule one local-calendar occurrence, preserving wall time across DST.
     *
     * @return void
     */
    public function ensureScheduled(): void
    {
        $settings = $this->get();
        $event    = wp_get_scheduled_event(CountersRecalculator::RECURRING_CRON_ACTION);
        if ('disabled' === $settings['frequency']) {
            if (false !== $event) {
                wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
            }
            return;
        }

        // Replace the legacy fixed-interval event on upgrade.
        $signature = [
            $settings['frequency'],
            $settings['time'],
            $settings['weekday'],
            wp_timezone_string(),
        ];
        if (false !== $event && (false !== $event->schedule || get_option(self::OPTION . '_signature', []) !== $signature)) {
            wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
            $event = false;
        }
        if (false !== $event) {
            return;
        }

        $now       = new DateTimeImmutable('now', wp_timezone());
        $parts     = explode(':', $settings['time']);
        $candidate = $now->setTime((int) $parts[0], (int) $parts[1]);
        if ('weekly' === $settings['frequency']) {
            $days      = ($settings['weekday'] - (int) $candidate->format('w') + 7) % 7;
            $candidate = $candidate->modify('+' . $days . ' days');
        }
        if ($candidate <= $now) {
            $candidate = $candidate->modify('weekly' === $settings['frequency'] ? '+1 week' : '+1 day');
        }
        if (wp_schedule_single_event($candidate->getTimestamp(), CountersRecalculator::RECURRING_CRON_ACTION)) {
            update_option(self::OPTION . '_signature', $signature, false);
        }
    }
}
