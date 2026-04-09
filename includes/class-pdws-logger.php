<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Thin wrapper around the log table so other classes never touch $wpdb directly.
 * Keeping logging in one place means one format, one TTL, one query surface.
 */
class PDWS_Logger {

    const EVENT_STOCK_BATCH = 'stock_batch';
    const EVENT_ORDER_PUSH  = 'order_push';
    const EVENT_API_ERROR   = 'api_error';

    /**
     * Persist a structured log row. Messages are stored as plain text so the
     * admin dashboard can render them without any escaping surprises.
     */
    public static function write( $event_type, $status, $message, $reference_id = null ) {
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'pdws_sync_log',
            [
                'event_type'   => $event_type,
                'status'       => $status,
                'message'      => wp_strip_all_tags( $message ),
                'reference_id' => $reference_id,
                'created_at'   => current_time( 'mysql' ),
            ],
            [ '%s', '%s', '%s', '%s', '%s' ]
        );
    }

    /**
     * Recent logs for the dashboard widget. Capped at 200 to keep the admin
     * page responsive on stores that sync every 15 minutes.
     */
    public static function recent( $limit = 50 ) {
        global $wpdb;
        $limit = max( 1, min( 200, (int) $limit ) );
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}pdws_sync_log ORDER BY created_at DESC LIMIT %d",
                $limit
            )
        );
    }

    /**
     * Aggregate counts used by the dashboard "today / this week / this month"
     * cards. Computed in SQL rather than PHP so the plugin stays fast on
     * installs that have logged tens of thousands of rows.
     */
    public static function aggregate_counts() {
        global $wpdb;
        $table = $wpdb->prefix . 'pdws_sync_log';
        return [
            'today' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE DATE(created_at) = CURDATE()" ),
            'week'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)" ),
            'month' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)" ),
        ];
    }
}
