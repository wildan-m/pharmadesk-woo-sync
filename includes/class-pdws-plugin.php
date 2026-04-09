<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Composition root. Wiring every class up in one place makes the order of
 * operations obvious and keeps the individual services free of global state.
 */
class PDWS_Plugin {

    /** @var PDWS_Plugin */
    private static $instance;

    /** @var PDWS_Api_Client */
    private $client;

    /** @var PDWS_Stock_Sync */
    private $stock_sync;

    /** @var PDWS_Order_Sync */
    private $order_sync;

    public static function instance() {
        if ( ! self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function boot() {
        $settings         = get_option( 'pdws_settings', [] );
        $this->client     = new PDWS_Api_Client( $settings );
        $this->stock_sync = new PDWS_Stock_Sync( $this->client );
        $this->order_sync = new PDWS_Order_Sync( $this->client );

        $this->order_sync->register_hooks();
        PDWS_Cron::register_hooks();
        if ( is_admin() ) {
            PDWS_Admin::register_hooks();
        }
    }

    public function api_client()  { return $this->client; }
    public function stock_sync()  { return $this->stock_sync; }
    public function order_sync()  { return $this->order_sync; }
}
