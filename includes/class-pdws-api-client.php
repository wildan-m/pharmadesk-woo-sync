<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * HTTP client for the PharmaDesk wholesale distribution REST API.
 *
 * Responsibilities:
 *  - sign every request with the bearer token from the options table
 *  - batch stock fetches using the distributor-side cursor pagination
 *  - translate HTTP/transport errors into a uniform PDWS_Api_Exception so
 *    callers never have to inspect wp_error or raw response codes
 *  - cache the health endpoint briefly so the admin "Test connection" button
 *    does not hammer the server while an admin is clicking it repeatedly
 */
class PDWS_Api_Client {

    /** @var string */
    private $base_url;

    /** @var string */
    private $api_key;

    /** @var int */
    private $timeout;

    public function __construct( $settings ) {
        $this->base_url = isset( $settings['api_base_url'] ) ? rtrim( $settings['api_base_url'], '/' ) : '';
        $this->api_key  = isset( $settings['api_key'] ) ? $settings['api_key'] : '';
        $this->timeout  = isset( $settings['timeout'] ) ? (int) $settings['timeout'] : 30;
    }

    /**
     * Paged stock fetch. The distributor API returns a cursor in the Link
     * header; we walk it until exhausted or until we hit $max_pages, which
     * exists so a runaway cron cannot pin the WP request lifetime.
     */
    public function fetch_stock_delta( $since_iso, $batch_size = 500, $max_pages = 20 ) {
        $cursor = null;
        $pages  = 0;
        $items  = [];

        do {
            $query = [
                'updated_since' => $since_iso,
                'limit'         => $batch_size,
            ];
            if ( $cursor ) {
                $query['cursor'] = $cursor;
            }

            $response = $this->request( 'GET', '/v2/inventory/stock', $query );
            $items    = array_merge( $items, (array) ( $response['data'] ?? [] ) );
            $cursor   = $response['meta']['next_cursor'] ?? null;
            $pages++;
        } while ( $cursor && $pages < $max_pages );

        return $items;
    }

    /**
     * Push an order payload to PharmaDesk. Returns the distributor's order id
     * on success, which we persist on the WC order for the admin indicator.
     */
    public function push_order( array $payload ) {
        $response = $this->request( 'POST', '/v2/orders', [], $payload );
        if ( empty( $response['order_id'] ) ) {
            throw new PDWS_Api_Exception( 'PharmaDesk did not return an order_id' );
        }
        return $response['order_id'];
    }

    /**
     * Health check used by the admin "Test connection" button. Cached for 30
     * seconds because admins tend to double-click and the endpoint is slow.
     */
    public function ping() {
        $cached = get_transient( 'pdws_ping' );
        if ( false !== $cached ) {
            return $cached;
        }
        $result = $this->request( 'GET', '/v2/health' );
        set_transient( 'pdws_ping', $result, 30 );
        return $result;
    }

    private function request( $method, $path, $query = [], $body = null ) {
        if ( empty( $this->base_url ) || empty( $this->api_key ) ) {
            throw new PDWS_Api_Exception( 'PharmaDesk API credentials are not configured' );
        }

        $url  = $this->base_url . $path;
        if ( ! empty( $query ) ) {
            $url = add_query_arg( $query, $url );
        }

        $args = [
            'method'  => $method,
            'timeout' => $this->timeout,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_key,
                'Accept'        => 'application/json',
                'User-Agent'    => 'pharmadesk-woo-sync/' . PDWS_VERSION,
            ],
        ];

        if ( null !== $body ) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body']                    = wp_json_encode( $body );
        }

        $response = wp_remote_request( $url, $args );

        if ( is_wp_error( $response ) ) {
            throw new PDWS_Api_Exception( 'Transport error: ' . $response->get_error_message() );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $raw  = wp_remote_retrieve_body( $response );
        $data = json_decode( $raw, true );

        if ( $code >= 400 ) {
            $msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
            throw new PDWS_Api_Exception( $msg, $code );
        }

        return is_array( $data ) ? $data : [];
    }
}

class PDWS_Api_Exception extends Exception {}
