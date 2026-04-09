<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Admin UI: settings page, dashboard widget, order column indicator, and
 * the manual-sync AJAX endpoint. Kept in a single class so the whole admin
 * surface can be reviewed in one file during code review.
 */
class PDWS_Admin {

    public static function register_hooks() {
        add_action( 'admin_menu', [ __CLASS__, 'add_menu' ] );
        add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
        add_action( 'wp_ajax_pdws_manual_sync', [ __CLASS__, 'ajax_manual_sync' ] );
        add_action( 'wp_ajax_pdws_test_connection', [ __CLASS__, 'ajax_test_connection' ] );
        add_action( 'wp_ajax_pdws_resend_order', [ __CLASS__, 'ajax_resend_order' ] );

        add_filter( 'manage_edit-shop_order_columns', [ __CLASS__, 'add_order_column' ], 20 );
        add_action( 'manage_shop_order_posts_custom_column', [ __CLASS__, 'render_order_column' ], 10, 2 );
    }

    public static function add_menu() {
        add_menu_page(
            'PharmaDesk Sync',
            'PharmaDesk Sync',
            'manage_woocommerce',
            'pdws-dashboard',
            [ __CLASS__, 'render_dashboard' ],
            'dashicons-update',
            57
        );
        add_submenu_page(
            'pdws-dashboard',
            'Settings',
            'Settings',
            'manage_woocommerce',
            'pdws-settings',
            [ __CLASS__, 'render_settings' ]
        );
        add_submenu_page(
            'pdws-dashboard',
            'Logs',
            'Logs',
            'manage_woocommerce',
            'pdws-logs',
            [ __CLASS__, 'render_logs' ]
        );
    }

    public static function register_settings() {
        register_setting( 'pdws_settings_group', 'pdws_settings', [
            'type'              => 'array',
            'sanitize_callback' => [ __CLASS__, 'sanitize_settings' ],
            'default'           => [],
        ] );
    }

    public static function sanitize_settings( $input ) {
        $out = [];
        $out['api_base_url']   = isset( $input['api_base_url'] ) ? esc_url_raw( trim( $input['api_base_url'] ) ) : '';
        $out['api_key']        = isset( $input['api_key'] ) ? sanitize_text_field( $input['api_key'] ) : '';
        $out['sync_frequency'] = in_array( $input['sync_frequency'] ?? '', [ '15min', 'hourly', 'daily', 'weekly' ], true )
            ? $input['sync_frequency']
            : 'hourly';
        $out['batch_size']     = max( 50, min( 5000, (int) ( $input['batch_size'] ?? 500 ) ) );
        $out['match_fallback'] = in_array( $input['match_fallback'] ?? '', [ 'name', 'none' ], true )
            ? $input['match_fallback']
            : 'name';
        return $out;
    }

    public static function render_dashboard() {
        $counts     = PDWS_Logger::aggregate_counts();
        $last_sync  = get_option( 'pdws_last_stock_sync', 'never' );
        $wc_product_count = wp_count_posts( 'product' );
        ?>
        <div class="wrap">
            <h1>PharmaDesk Sync</h1>
            <div class="pdws-cards" style="display:flex;gap:16px;margin:20px 0;">
                <div class="card" style="padding:16px;"><strong>Products</strong><br><?php echo isset( $wc_product_count->publish ) ? (int) $wc_product_count->publish : 0; ?></div>
                <div class="card" style="padding:16px;"><strong>Last sync</strong><br><?php echo esc_html( $last_sync ); ?></div>
                <div class="card" style="padding:16px;"><strong>Today</strong><br><?php echo (int) $counts['today']; ?></div>
                <div class="card" style="padding:16px;"><strong>Last 7 days</strong><br><?php echo (int) $counts['week']; ?></div>
                <div class="card" style="padding:16px;"><strong>Last 30 days</strong><br><?php echo (int) $counts['month']; ?></div>
            </div>
            <p>
                <button class="button button-primary" id="pdws-manual-sync">Run stock sync now</button>
                <button class="button" id="pdws-test-connection">Test API connection</button>
                <span id="pdws-dashboard-msg"></span>
            </p>
        </div>
        <?php
    }

    public static function render_settings() {
        $settings = get_option( 'pdws_settings', [] );
        ?>
        <div class="wrap">
            <h1>PharmaDesk Sync Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields( 'pdws_settings_group' ); ?>
                <table class="form-table">
                    <tr>
                        <th><label for="pdws_api_base_url">API base URL</label></th>
                        <td><input type="url" id="pdws_api_base_url" name="pdws_settings[api_base_url]" class="regular-text" value="<?php echo esc_attr( $settings['api_base_url'] ?? '' ); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="pdws_api_key">API key</label></th>
                        <td><input type="password" id="pdws_api_key" name="pdws_settings[api_key]" class="regular-text" value="<?php echo esc_attr( $settings['api_key'] ?? '' ); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="pdws_sync_frequency">Sync frequency</label></th>
                        <td>
                            <select id="pdws_sync_frequency" name="pdws_settings[sync_frequency]">
                                <?php foreach ( [ '15min' => 'Every 15 minutes', 'hourly' => 'Hourly', 'daily' => 'Daily', 'weekly' => 'Weekly' ] as $k => $label ) : ?>
                                    <option value="<?php echo esc_attr( $k ); ?>" <?php selected( $settings['sync_frequency'] ?? 'hourly', $k ); ?>><?php echo esc_html( $label ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="pdws_batch_size">Batch size</label></th>
                        <td><input type="number" id="pdws_batch_size" name="pdws_settings[batch_size]" min="50" max="5000" value="<?php echo (int) ( $settings['batch_size'] ?? 500 ); ?>"></td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    public static function render_logs() {
        $rows = PDWS_Logger::recent( 100 );
        ?>
        <div class="wrap">
            <h1>PharmaDesk Sync Logs</h1>
            <table class="widefat striped">
                <thead><tr><th>Time</th><th>Event</th><th>Status</th><th>Reference</th><th>Message</th></tr></thead>
                <tbody>
                <?php foreach ( $rows as $row ) : ?>
                    <tr>
                        <td><?php echo esc_html( $row->created_at ); ?></td>
                        <td><?php echo esc_html( $row->event_type ); ?></td>
                        <td><?php echo esc_html( $row->status ); ?></td>
                        <td><?php echo esc_html( $row->reference_id ); ?></td>
                        <td><?php echo esc_html( $row->message ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public static function ajax_manual_sync() {
        check_ajax_referer( 'pdws', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'forbidden', 403 );
        }
        PDWS_Plugin::instance()->stock_sync()->run_batch();
        wp_send_json_success( [ 'message' => 'Stock sync batch complete' ] );
    }

    public static function ajax_test_connection() {
        check_ajax_referer( 'pdws', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'forbidden', 403 );
        }
        try {
            $result = PDWS_Plugin::instance()->api_client()->ping();
            wp_send_json_success( $result );
        } catch ( PDWS_Api_Exception $e ) {
            wp_send_json_error( [ 'message' => $e->getMessage() ] );
        }
    }

    public static function ajax_resend_order() {
        check_ajax_referer( 'pdws', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'forbidden', 403 );
        }
        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        PDWS_Plugin::instance()->order_sync()->push( $order_id, 0 );
        wp_send_json_success();
    }

    public static function add_order_column( $columns ) {
        $columns['pdws_status'] = 'PharmaDesk';
        return $columns;
    }

    public static function render_order_column( $column, $post_id ) {
        if ( $column !== 'pdws_status' ) {
            return;
        }
        $order = wc_get_order( $post_id );
        if ( ! $order ) {
            return;
        }
        $status = $order->get_meta( '_pdws_status' );
        $last   = $order->get_meta( '_pdws_last_attempt' );
        $err    = $order->get_meta( '_pdws_last_error' );
        if ( $status === 'ok' ) {
            echo '<span title="' . esc_attr( $last ) . '" style="color:#46b450;">&#x25CF; Sent</span>';
        } elseif ( $status === 'failed' ) {
            echo '<span title="' . esc_attr( $err ) . '" style="color:#dc3232;">&#x25CF; Failed</span>';
        } else {
            echo '<span style="color:#999;">&#x25CB; Pending</span>';
        }
    }
}
