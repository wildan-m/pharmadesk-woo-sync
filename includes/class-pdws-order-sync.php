<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Pushes a WooCommerce order to PharmaDesk the moment it is placed, and
 * records a status flag on the order meta so the admin column indicator
 * (green/red dot) can render without re-calling the API.
 *
 * Design notes:
 *  - woocommerce_checkout_order_processed fires on the front end and needs
 *    to return fast, so the actual push is deferred through Action Scheduler
 *    if it is available, with a synchronous fallback for stores that do not
 *    run AS (older installs, manual orders created in admin).
 *  - Retries use an exponential backoff capped at three attempts. Anything
 *    past that becomes a red dot with a manual resend button in admin.
 */
class PDWS_Order_Sync {

    /** @var PDWS_Api_Client */
    private $client;

    public function __construct( PDWS_Api_Client $client ) {
        $this->client = $client;
    }

    public function register_hooks() {
        add_action( 'woocommerce_checkout_order_processed', [ $this, 'schedule_push' ], 20, 1 );
        add_action( 'pdws_push_order_async', [ $this, 'push' ], 10, 2 );
    }

    public function schedule_push( $order_id ) {
        if ( function_exists( 'as_enqueue_async_action' ) ) {
            as_enqueue_async_action( 'pdws_push_order_async', [ $order_id, 0 ], 'pdws' );
            return;
        }
        // Fallback: run inline. Checkout is already done, so a slow API here
        // only delays the thank-you page a little and cannot fail the order.
        $this->push( $order_id, 0 );
    }

    public function push( $order_id, $attempt = 0 ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $payload = $this->build_payload( $order );

        try {
            $remote_id = $this->client->push_order( $payload );
            $order->update_meta_data( '_pdws_status', 'ok' );
            $order->update_meta_data( '_pdws_remote_id', $remote_id );
            $order->update_meta_data( '_pdws_last_attempt', current_time( 'mysql' ) );
            $order->delete_meta_data( '_pdws_last_error' );
            $order->save();
            PDWS_Logger::write( PDWS_Logger::EVENT_ORDER_PUSH, 'ok', 'Pushed order ' . $order_id, $remote_id );
        } catch ( PDWS_Api_Exception $e ) {
            $order->update_meta_data( '_pdws_status', 'failed' );
            $order->update_meta_data( '_pdws_last_error', $e->getMessage() );
            $order->update_meta_data( '_pdws_last_attempt', current_time( 'mysql' ) );
            $order->save();

            PDWS_Logger::write( PDWS_Logger::EVENT_ORDER_PUSH, 'error', 'Order ' . $order_id . ' failed: ' . $e->getMessage() );

            if ( $attempt < 3 && function_exists( 'as_schedule_single_action' ) ) {
                $delay = 60 * pow( 2, $attempt );
                as_schedule_single_action( time() + $delay, 'pdws_push_order_async', [ $order_id, $attempt + 1 ], 'pdws' );
            }
        }
    }

    /**
     * Shape the order into what the PharmaDesk order endpoint expects. The
     * keys here are intentionally explicit so a reader can line them up with
     * the API docs without digging through wc_*_to_array helpers.
     */
    private function build_payload( WC_Order $order ) {
        $items = [];
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            $items[] = [
                'ndc'      => $product ? get_post_meta( $product->get_id(), '_pdws_ndc', true ) : null,
                'sku'      => $product ? $product->get_sku() : null,
                'name'     => $item->get_name(),
                'quantity' => $item->get_quantity(),
                'price'    => wc_format_decimal( $order->get_item_total( $item, false ), 2 ),
                'total'    => wc_format_decimal( $item->get_total(), 2 ),
            ];
        }

        return [
            'external_id' => 'wc-' . $order->get_id(),
            'placed_at'   => $order->get_date_created()->date( 'c' ),
            'customer'    => [
                'name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
                'email' => $order->get_billing_email(),
                'phone' => $order->get_billing_phone(),
            ],
            'billing_address' => [
                'line1'    => $order->get_billing_address_1(),
                'line2'    => $order->get_billing_address_2(),
                'city'     => $order->get_billing_city(),
                'state'    => $order->get_billing_state(),
                'postcode' => $order->get_billing_postcode(),
                'country'  => $order->get_billing_country(),
            ],
            'shipping_address' => [
                'line1'    => $order->get_shipping_address_1(),
                'line2'    => $order->get_shipping_address_2(),
                'city'     => $order->get_shipping_city(),
                'state'    => $order->get_shipping_state(),
                'postcode' => $order->get_shipping_postcode(),
                'country'  => $order->get_shipping_country(),
            ],
            'items'     => $items,
            'totals'    => [
                'subtotal' => wc_format_decimal( $order->get_subtotal(), 2 ),
                'shipping' => wc_format_decimal( $order->get_shipping_total(), 2 ),
                'tax'      => wc_format_decimal( $order->get_total_tax(), 2 ),
                'total'    => wc_format_decimal( $order->get_total(), 2 ),
                'currency' => $order->get_currency(),
            ],
        ];
    }
}
