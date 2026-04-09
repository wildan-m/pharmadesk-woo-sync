<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Creates custom tables and default options on activation.
 *
 * Two tables are used:
 *  - pdws_ndc_map: product mapping between the WooCommerce product id and the
 *    PharmaDesk NDC code (National Drug Code). NDC is the primary key from the
 *    distributor, SKU is fallback. LOT and EXP are tracked for traceability.
 *  - pdws_sync_log: a rolling log of stock sync batches, order pushes and
 *    errors, with enough context to resend or debug a failure.
 */
class PDWS_Installer {

    public static function activate() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();
        $map_table       = $wpdb->prefix . 'pdws_ndc_map';
        $log_table       = $wpdb->prefix . 'pdws_sync_log';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $map_sql = "CREATE TABLE $map_table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id BIGINT UNSIGNED NOT NULL,
            variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            ndc_code VARCHAR(32) NOT NULL,
            lot_number VARCHAR(32) DEFAULT NULL,
            expiry_date DATE DEFAULT NULL,
            last_synced_at DATETIME DEFAULT NULL,
            match_strategy VARCHAR(20) DEFAULT 'ndc',
            PRIMARY KEY (id),
            UNIQUE KEY ndc_code (ndc_code, variation_id),
            KEY product_id (product_id)
        ) $charset_collate;";

        $log_sql = "CREATE TABLE $log_table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_type VARCHAR(32) NOT NULL,
            reference_id VARCHAR(64) DEFAULT NULL,
            status VARCHAR(16) NOT NULL,
            message TEXT,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY event_type (event_type),
            KEY created_at (created_at)
        ) $charset_collate;";

        dbDelta( $map_sql );
        dbDelta( $log_sql );

        add_option( 'pdws_settings', [
            'api_base_url'   => '',
            'api_key'        => '',
            'sync_frequency' => 'hourly',
            'batch_size'     => 500,
            'match_fallback' => 'name',
        ] );

        // Schedule the default cron hook if none exists yet.
        if ( ! wp_next_scheduled( 'pdws_stock_sync_event' ) ) {
            wp_schedule_event( time() + 300, 'hourly', 'pdws_stock_sync_event' );
        }
    }

    public static function deactivate() {
        $timestamp = wp_next_scheduled( 'pdws_stock_sync_event' );
        if ( $timestamp ) {
            wp_unschedule_event( $timestamp, 'pdws_stock_sync_event' );
        }
    }
}
