<?php

/**
 * Tests for automatic resync scheduling.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use DateTimeImmutable;
use FoldSnap\Core\Bootstrap;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\RecalculationScheduleService;
use WP_UnitTestCase;

class RecalculationScheduleServiceTests extends WP_UnitTestCase
{
    private RecalculationScheduleService $service;

    /**
     * Isolate pending cron events and site settings.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->service = new RecalculationScheduleService();
        wp_clear_scheduled_hook(CountersRecalculator::CRON_ACTION);
        wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
        delete_option(RecalculationScheduleService::OPTION);
        delete_option(RecalculationScheduleService::OPTION . '_signature');
        update_option('timezone_string', 'Asia/Kathmandu');
    }

    /**
     * The WordPress test transaction restores options; clear cron caches too.
     *
     * @return void
     */
    public function tearDown(): void
    {
        wp_clear_scheduled_hook(CountersRecalculator::CRON_ACTION);
        wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
        parent::tearDown();
    }

    /**
     * Daily runs use the selected local time, including fractional UTC offsets.
     *
     * @return void
     */
    public function test_daily_schedule_uses_site_wall_time(): void
    {
        $this->service->save('daily', '15:45', 1);
        $event = wp_get_scheduled_event(CountersRecalculator::RECURRING_CRON_ACTION);
        $this->assertNotFalse($event);
        $this->assertFalse($event->schedule);
        $local = (new DateTimeImmutable('@' . $event->timestamp))->setTimezone(wp_timezone());
        $this->assertSame('15:45 +05:45', $local->format('H:i P'));
        $this->service->ensureScheduled();
        $this->assertSame($event->timestamp, wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION));
    }

    /**
     * Saving the same schedule leaves an overdue automatic recount pending.
     *
     * @return void
     */
    public function test_saving_an_unchanged_schedule_keeps_an_overdue_event(): void
    {
        $this->service->save('weekly', '06:20', 5);
        wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
        $due = time() - MINUTE_IN_SECONDS;
        $this->assertTrue(wp_schedule_single_event($due, CountersRecalculator::RECURRING_CRON_ACTION));

        $this->service->save('weekly', '06:20', 5);

        $this->assertSame($due, wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION));
    }

    /**
     * Weekly runs honor the selected weekday and local time.
     *
     * @return void
     */
    public function test_weekly_schedule_uses_selected_weekday(): void
    {
        $this->service->save('weekly', '06:20', 5);
        $event = wp_get_scheduled_event(CountersRecalculator::RECURRING_CRON_ACTION);
        $this->assertNotFalse($event);
        $local = (new DateTimeImmutable('@' . $event->timestamp))->setTimezone(wp_timezone());
        $this->assertSame('5 06:20', $local->format('w H:i'));
    }

    /**
     * Disabling resync removes its event but preserves in-progress chunks.
     *
     * @return void
     */
    public function test_disabling_schedule_preserves_pending_chunk(): void
    {
        $this->service->save('daily', '15:45', 1);
        wp_schedule_single_event(time() + 30, CountersRecalculator::CRON_ACTION);
        $chunk = wp_next_scheduled(CountersRecalculator::CRON_ACTION);
        $this->service->save('disabled', '15:45', 1);
        $this->assertFalse(wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION));
        Bootstrap::runRecurringRecalculate();
        $this->assertFalse(wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION));
        $this->assertSame($chunk, wp_next_scheduled(CountersRecalculator::CRON_ACTION));
    }

    /**
     * Legacy fixed-interval events become calendar-based single events.
     *
     * @return void
     */
    public function test_legacy_recurring_event_is_replaced(): void
    {
        wp_schedule_event(time() + DAY_IN_SECONDS, 'weekly', CountersRecalculator::RECURRING_CRON_ACTION);
        $this->service->ensureScheduled();
        $event = wp_get_scheduled_event(CountersRecalculator::RECURRING_CRON_ACTION);
        $this->assertNotFalse($event);
        $this->assertFalse($event->schedule);
        $local = (new DateTimeImmutable('@' . $event->timestamp))->setTimezone(wp_timezone());
        $this->assertSame('1 03:00', $local->format('w H:i'));
    }

    /**
     * Both saved settings and a timezone change replace the old occurrence.
     *
     * @return void
     */
    public function test_schedule_tracks_settings_and_timezone_changes(): void
    {
        $this->service->save('daily', '15:45', 1);
        $this->service->save('weekly', '06:20', 5);
        update_option('timezone_string', 'America/New_York');
        $this->service->ensureScheduled();
        $event = wp_get_scheduled_event(CountersRecalculator::RECURRING_CRON_ACTION);
        $this->assertNotFalse($event);
        $local = (new DateTimeImmutable('@' . $event->timestamp))->setTimezone(wp_timezone());
        $this->assertSame('5 06:20', $local->format('w H:i'));
        $this->assertSame(['weekly', '06:20', 5, 'America/New_York'], get_option(RecalculationScheduleService::OPTION . '_signature'));
    }

    /**
     * A consumed occurrence schedules its successor even while a chunk runs.
     *
     * @return void
     */
    public function test_recurring_callback_schedules_next_occurrence(): void
    {
        $this->service->save('daily', '15:45', 1);
        wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
        wp_schedule_single_event(time() + 30, CountersRecalculator::CRON_ACTION);
        $chunk = wp_next_scheduled(CountersRecalculator::CRON_ACTION);
        Bootstrap::runRecurringRecalculate();
        $event = wp_get_scheduled_event(CountersRecalculator::RECURRING_CRON_ACTION);
        $this->assertNotFalse($event);
        $this->assertFalse($event->schedule);
        $local = (new DateTimeImmutable('@' . $event->timestamp))->setTimezone(wp_timezone());
        $this->assertSame('15:45', $local->format('H:i'));
        $this->assertSame($chunk, wp_next_scheduled(CountersRecalculator::CRON_ACTION));
    }
}
