<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * One-way stock sync: PharmaDesk is the source of truth, WooCommerce is the
 * mirror. The algorithm:
 *
 *   1. Ask PharmaDesk for everything that changed since the last successful
 *      sync timestamp (stored in a site option so batches are incremental).
 *   2. For each row, resolve it to a WooCommerce product or variation using
 *      the product map table; if there is no mapping yet, fall back to SKU
 *      then to product name.
 *   3. Update the WC stock quantity via the REST-friendly setters on the
 *      product object so all the usual cache/index hooks fire.
 *   4. Record a single log entry per batch plus one per discrepancy that a
 *      human will need to resolve.
 */
class PDWS_Stock_Sync {

    /** @var PDWS_Api_Client */
    private $client;

    public function __construct( PDWS_Api_Client $client ) {
        $this->client = $client;
    }

    public function run_batch() {
        $settings  = get_option( 'pdws_settings', [] );
        $batch_size = isset( $settings['batch_size'] ) ? (int) $settings['batch_size'] : 500;
        $since     = get_option( 'pdws_last_stock_sync', gmdate( 'c', strtotime( '-2 hours' ) ) );
        $started   = time();

        try {
            $items = $this->client->fetch_stock_delta( $since, $batch_size );
        } catch ( PDWS_Api_Exception $e ) {
            PDWS_Logger::write( PDWS_Logger::EVENT_API_ERROR, 'error', 'Stock fetch failed: ' . $e->getMessage() );
            return;
        }

        $updated      = 0;
        $unmatched    = 0;
        $discrepancies = [];

        foreach ( $items as $row ) {
            $resolved = $this->resolve_product( $row );
            if ( ! $resolved ) {
                $unmatched++;
                $discrepancies[] = sprintf( 'Unmatched NDC %s (%s)', $row['ndc'] ?? '?', $row['name'] ?? '?' );
                continue;
            }

            $this->apply_stock( $resolved, (int) ( $row['qty_on_hand'] ?? 0 ), $row );
            $updated++;
        }

        update_option( 'pdws_last_stock_sync', gmdate( 'c', $started ), false );

        PDWS_Logger::write(
            PDWS_Logger::EVENT_STOCK_BATCH,
            $unmatched === 0 ? 'ok' : 'partial',
            sprintf( 'Updated %d products, %d unmatched. %s', $updated, $unmatched, implode( '; ', array_slice( $discrepancies, 0, 5 ) ) )
        );
    }

    /**
     * Resolve a distributor stock row to a WC product/variation. Order of
     * precedence mirrors what most pharmacy wholesalers expect:
     * NDC code → SKU → exact name match. Anything else is flagged as a
     * discrepancy for a human to triage.
     */
    private function resolve_product( array $row ) {
        global $wpdb;
        $ndc = isset( $row['ndc'] ) ? $row['ndc'] : '';
        $sku = isset( $row['sku'] ) ? $row['sku'] : '';

        if ( $ndc ) {
            $map = $wpdb->get_row( $wpdb->prepare(
                "SELECT product_id, variation_id FROM {$wpdb->prefix}pdws_ndc_map WHERE ndc_code = %s LIMIT 1",
                $ndc
            ) );
            if ( $map ) {
                $id = $map->variation_id ? $map->variation_id : $map->product_id;
                return wc_get_product( $id );
            }
        }

        if ( $sku ) {
            $product_id = wc_get_product_id_by_sku( $sku );
            if ( $product_id ) {
                $product = wc_get_product( $product_id );
                $this->remember_mapping( $product, $row, 'sku' );
                return $product;
            }
        }

        if ( ! empty( $row['name'] ) ) {
            $post = get_page_by_title( wp_strip_all_tags( $row['name'] ), OBJECT, 'product' );
            if ( $post ) {
                $product = wc_get_product( $post->ID );
                $this->remember_mapping( $product, $row, 'name' );
                return $product;
            }
        }

        return null;
    }

    private function remember_mapping( $product, array $row, $strategy ) {
        if ( ! $product || empty( $row['ndc'] ) ) {
            return;
        }
        global $wpdb;
        $wpdb->replace(
            $wpdb->prefix . 'pdws_ndc_map',
            [
                'product_id'     => $product->get_parent_id() ?: $product->get_id(),
                'variation_id'   => $product->is_type( 'variation' ) ? $product->get_id() : 0,
                'ndc_code'       => $row['ndc'],
                'lot_number'     => $row['lot'] ?? null,
                'expiry_date'    => $row['expiry'] ?? null,
                'last_synced_at' => current_time( 'mysql' ),
                'match_strategy' => $strategy,
            ],
            [ '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
        );
    }

    private function apply_stock( $product, $qty, array $row ) {
        // Set via the public API so WooCommerce emits the usual cache/index
        // invalidations (Action Scheduler, object cache, search index, etc).
        $product->set_manage_stock( true );
        $product->set_stock_quantity( $qty );
        $product->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
        $product->save();

        if ( ! empty( $row['lot'] ) ) {
            update_post_meta( $product->get_id(), '_pdws_lot', sanitize_text_field( $row['lot'] ) );
        }
        if ( ! empty( $row['expiry'] ) ) {
            update_post_meta( $product->get_id(), '_pdws_expiry', sanitize_text_field( $row['expiry'] ) );
        }
    }
}
