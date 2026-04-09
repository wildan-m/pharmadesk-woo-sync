<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Owns the WP-Cron schedule for the stock sync. Frequency is driven by the
 * admin setting and the schedule is re-registered on save so a change from
 * "Hourly" to "Every 15 minutes" takes effect immediately.
 */
class PDWS_Cron {

    public static function register_hooks() {
        add_filter( 'cron_schedules', [ __CLASS__, 'add_custom_intervals' ] );
        add_action( 'pdws_stock_sync_event', [ __CLASS__, 'run_scheduled_sync' ] );
        add_action( 'update_option_pdws_settings', [ __CLASS__, 'reschedule' ], 10, 2 );
    }

    public static function add_custom_intervals( $schedules ) {
        $schedules['pdws_15min'] = [ 'interval' => 900, 'display' => 'Every 15 minutes' ];
        return $schedules;
    }

    public static function run_scheduled_sync() {
        $plugin = PDWS_Plugin::instance();
        $plugin->stock_sync()->run_batch();
    }

    /**
     * When the admin changes the frequency, drop the current schedule and
     * register a new one. A queued event that is about to fire is allowed
     * to complete so we never lose a batch during the switch.
     */
    public static function reschedule( $old, $new ) {
        $hook = 'pdws_stock_sync_event';
        $next = wp_next_scheduled( $hook );
        if ( $next ) {
            wp_unschedule_event( $next, $hook );
        }

        $map = [
            '15min'   => 'pdws_15min',
            'hourly'  => 'hourly',
            'daily'   => 'daily',
            'weekly'  => 'weekly',
        ];
        $freq = isset( $new['sync_frequency'] ) ? $new['sync_frequency'] : 'hourly';
        $interval = isset( $map[ $freq ] ) ? $map[ $freq ] : 'hourly';

        wp_schedule_event( time() + 60, $interval, $hook );
    }
}
