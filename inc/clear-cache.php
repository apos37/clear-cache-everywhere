<?php 
/**
 * Plugin settings
 */


/**
 * Define Namespaces
 */
namespace Apos37\ClearCache;
use Apos37\ClearCache\Settings;


/**
 * Exit if accessed directly.
 */
if ( ! defined( 'ABSPATH' ) ) exit;


/**
 * Instantiate the class
 */
add_action( 'init', function() {
    (new Clear())->init();
} );


/**
 * The class
 */
class Clear {

    /**
     * Nonce
     *
     * @var string
     */
    private $nonce = 'cceverywhere_nonce';


    /**
     * The query string parameter to call the action for clearing the cache
     *
     * @var string
     */
    public $action_param = 'clear-cache-now';


    /**
     * Option key for storing the last cache-clearing results
     *
     * @var string
     */
    public $option_key = 'clear_cache_everywhere_last_results';


    /**
     * Cache for clearing actions to avoid repeated option lookups
     *
     * @var array|null
     */
    private $clearing_actions_cache = null;


    /**
     * Key of the AJAX action currently running, for fatal error capture
     *
     * @var string|null
     */
    private $active_key = null;


    /**
     * Load on init
     */
    public function init() {

        // On wp_loaded
        add_action( 'wp_loaded', [ $this, 'clear_all' ] );

        // Register AJAX hooks
        add_action( 'wp_ajax_cceverywhere_clear_ajax_action', [ $this, 'ajax_clear_action' ] );
        add_action( 'wp_ajax_cceverywhere_run_page_actions', [ $this, 'ajax_run_page_actions' ] );
        add_action( 'wp_ajax_cceverywhere_run_single_page_action', [ $this, 'ajax_run_single_page_action' ] );
        add_action( 'wp_ajax_cceverywhere_log_client_error', [ $this, 'ajax_log_client_error' ] );

        // Enqueue script
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_scripts' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_scripts' ] );

    } // End init()


    /**
     * Clear all caches if the correct query parameters are present or if forced.
     *
     * @param bool $force Optional. If true, forces cache clearing without checking query parameters. Default false.
     * @param bool $log_results Optional. If true, logs the results of each clearing action. Default false.
     * @return array|null Returns an array of results if $force is true, otherwise null.
     */
    public function clear_all( $force = false, $log_results = false ) {
        if ( ! $force &&
            ( ! isset( $_GET[ $this->action_param ] ) || absint( wp_unslash( $_GET[ $this->action_param ] ) ) !== 1 ||
            ! isset( $_GET[ '_wpnonce' ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET[ '_wpnonce' ] ) ), $this->nonce ) )
        ) {
            return;
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        // Run each action
        $clearing_actions = $this->get_clearing_actions();

        foreach ( $clearing_actions as $action ) {
            if ( ! $action[ 'enabled' ] ) {
                $this->update_clear_action( $action[ 'key' ], [
                    'start'         => microtime( true ),
                    'end'           => microtime( true ),
                    'status'        => 'skipped',
                    'error_message' => __( 'Action disabled in settings.', 'clear-cache-everywhere' )
                ] );
                continue;
            }

            $key = $action[ 'key' ];
            $dev_callback = $action[ 'callback' ];

            // Determine the callback
            if ( ! empty( $dev_callback ) ) {
                if ( is_callable( $dev_callback ) ) {
                    $callback = $dev_callback;
                } else {
                    $this->update_clear_action( $key, [
                        'start'         => microtime( true ),
                        'end'           => microtime( true ),
                        'status'        => 'skipped',
                        'error_message' => __( 'Provided callback is not callable.', 'clear-cache-everywhere' )
                    ] );
                    continue;
                }
            } else {
                $method = 'clear_' . $key;
                if ( ! method_exists( $this, $method ) ) {
                    $this->update_clear_action( $key, [
                        'start'         => microtime( true ),
                        'end'           => microtime( true ),
                        'status'        => 'skipped',
                        'error_message' => __( 'Method does not exist.', 'clear-cache-everywhere' )
                    ] );
                    continue;
                }
                $callback = [ $this, $method ];
            }

            // Mark as running
            $this->update_clear_action( $key, [
                'start'         => microtime( true ),
                'status'        => 'running',
                'error_message' => null
            ] );

            // Before Hook
            unset( $action[ 'run_context' ], $action[ 'enabled' ] );
            do_action( 'cceverywhere_before_clear', $action );

            // Execute the callback with try/catch
            try {
                $result = call_user_func( $callback );

                $status = $result[ 'status' ] ?? 'fail';
                $error  = $result[ 'error_message' ] ?? null;
            } catch ( \Throwable $e ) {
                $status = 'fail';
                $error  = $this->format_throwable( $e );
            }

            // Update action with final result
            $this->update_clear_action( $key, [
                'end'           => microtime( true ),
                'status'        => $status,
                'error_message' => $error
            ] );

            // After Hook
            do_action( 'cceverywhere_after_clear', $action, $status, $error );
        }

        // Log the results
        if ( $log_results ) {
            $results = get_option( $this->option_key, [] );
            error_log( 'Clear Cache Everywhere results: ' . print_r( $results, true ) );
        }

        // If this was a page request, redirect to remove nonce/action
        if ( ! $force ) {
            wp_safe_redirect( remove_query_arg( [ $this->action_param, '_wpnonce' ] ) );
            exit;
        }
    } // End clear_all()


    /**
     * Return only actionable fields with run_context and enabled status.
     *
     * @return array List of actions with keys: key, title, run_context, enabled.
     */
    public function get_clearing_actions() {
        if ( $this->clearing_actions_cache !== null ) {
            return $this->clearing_actions_cache;
        }

        $fields = ( new Settings() )->get_settings_fields();
        $actions = [];

        foreach ( $fields as $field ) {
            if ( empty( $field[ 'run_context' ] ) ) {
                continue;
            }

            $enabled = (bool) get_option( CCEVERYWHERE__TEXTDOMAIN . '_' . $field[ 'key' ], $field[ 'default' ] ?? false );

            $actions[] = [
                'key'         => $field[ 'key' ],
                'title'       => $field[ 'title' ],
                'run_context' => $field[ 'run_context' ],
                'callback'    => $field[ 'callback' ] ?? null,
                'enabled'     => $enabled
            ];
        }

        $actions = apply_filters( 'cceverywhere_clearing_actions', $actions );

        $this->clearing_actions_cache = $actions;
        return $this->clearing_actions_cache;
    } // End get_clearing_actions()


    /**
     * Get the text to display when the cache has been cleared.
     *
     * @return string
     */
    public function get_cache_cleared_text() {
        $page_context_titles = [];
        foreach ( $this->get_clearing_actions() as $action ) {
            if ( $action[ 'enabled' ] && $action[ 'run_context' ] === 'page' ) {
                $page_context_titles[] = $action[ 'title' ];
            }
        }

        if ( empty( $page_context_titles ) ) {
            return __( 'All done. Reloading page now...', 'clear-cache-everywhere' );
        }

        return sprintf( __( 'Reloading page now to clear %s...', 'clear-cache-everywhere' ), implode( ', ', $page_context_titles ) );
    } // End get_cache_cleared_text()


    /**
     * Update the status of a clear action in the options table.
     *
     * @param string $key The key of the clear action (e.g., 'rewrite_rules').
     * @param array $data An associative array containing the data to update (e.g., ['status' => 'success', 'error_message' => null]).
     */
    private function update_clear_action( $key, $data ) {
        // Retrieve current results
        $results = get_option( $this->option_key, [] );

        // Ensure the action exists
        if ( ! isset( $results[ $key ] ) ) {
            $results[ $key ] = [
                'start'         => null,
                'end'           => null,
                'status'        => 'skipped',
                'error_message' => null,
            ];
        }

        // Update only the keys provided in $data
        foreach ( $data as $k => $v ) {
            $results[ $key ][ $k ] = $v;
        }

        // Save back to the option
        update_option( $this->option_key, $results );

        // Log finished results
        if ( isset( $data[ 'end' ] ) && 'running' !== $results[ $key ][ 'status' ] ) {
            $titles = wp_list_pluck( $this->get_clearing_actions(), 'title', 'key' );
            Logs::add( $key, $titles[ $key ] ?? $key, $results[ $key ] );
        }
    } // End update_clear_action()


    /**
     * Format an exception with its class, file and line
     *
     * @param \Throwable $e
     * @return string
     */
    private function format_throwable( $e ) {
        return sprintf( '%s: %s in %s on line %d', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() );
    } // End format_throwable()


    /**
     * Clear rewrite rules
     *
     * @return array
     */
    public function clear_rewrite_rules() {
        if ( ! delete_option( 'rewrite_rules' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Failed to delete rewrite_rules option.' ];
        }

        flush_rewrite_rules();
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_rewrite_rules()


    /**
     * Clear WordPress Object Cache
     *
     * @return array
     */
    public function clear_wp_cache_flush() {
        if ( wp_cache_flush() ) {
            return [ 'status' => 'success', 'error_message' => null ];
        }

        return [ 'status' => 'fail', 'error_message' => 'wp_cache_flush() returned false.' ];
    } // End clear_wp_cache_flush()


    /**
     * Clear transients
     *
     * @return array
     */
    public function clear_transients() {
        global $wpdb;

        $deleted = $wpdb->query(
            "DELETE FROM {$wpdb->options}
            WHERE option_name LIKE '\_transient\_%'
            OR option_name LIKE '\_site\_transient\_%'"
        );

        if ( false === $deleted ) {
            return [ 'status' => 'fail', 'error_message' => 'Failed to delete transients from database.' ];
        }

        wp_cache_flush();

        // $transients = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '_transient_%'" ); // phpcs:ignore 

        // if ( !empty( $transients ) ) {
        //     foreach ( $transients as $transient ) {
        //         $name = str_replace( '_transient_', '', $transient );
        //         delete_transient( $name );
        //     }
        //     $results[ 'transients' ][ 'result' ] = 'success';
        // } else {
        //     $results[ 'transients' ][ 'result' ] = 'fail';
        // }
        
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_transients()

    
    /**
     * Clear PHP sessions
     *
     * @return array
     */
    public function clear_opcache_reset() {
        if ( ! function_exists( 'opcache_reset' ) ) {
            return [ 'status' => 'info', 'error_message' => 'OPcache not available.' ];
        }

        if ( opcache_reset() ) {
            return [ 'status' => 'success', 'error_message' => null ];
        }

        return [ 'status' => 'fail', 'error_message' => 'opcache_reset() failed.' ];
    } // End clear_opcache_reset()


    /**
     * Clear APCu cache
     *
     * @return array
     */
    public function clear_apcu() {
        if ( ! extension_loaded( 'apcu' ) ) {
            return [ 'status' => 'info', 'error_message' => 'APCu extension not loaded.' ];
        }

        if ( ! ini_get( 'apc.enabled' ) ) {
            return [ 'status' => 'info', 'error_message' => 'APCu is loaded but not enabled (apc.enabled is off).' ];
        }

        if ( ! function_exists( 'apcu_clear_cache' ) ) {
            return [ 'status' => 'info', 'error_message' => 'apcu_clear_cache() function not available.' ];
        }

        if ( apcu_clear_cache() ) {
            return [ 'status' => 'success', 'error_message' => null ];
        }

        return [ 'status' => 'fail', 'error_message' => 'apcu_clear_cache() returned false.' ];
    } // End clear_apcu()


    /**
     * Clear Varnish cache
     *
     * @return array
     */
    public function clear_varnish() {
        $home_url = home_url();
        $host = wp_parse_url( $home_url, PHP_URL_HOST );

        $response = wp_remote_head( $home_url );
        if ( is_wp_error( $response ) ) {
            return [ 'status' => 'info', 'error_message' => 'Unable to detect Varnish headers.' ];
        }

        $headers = wp_remote_retrieve_headers( $response );

        $has_varnish =
            isset( $headers[ 'x-varnish' ] ) ||
            (
                isset( $headers[ 'via' ] ) &&
                strpos( strtolower( $headers[ 'via' ] ), 'varnish' ) !== false
            );

        if ( ! $has_varnish ) {
            return [ 'status' => 'info', 'error_message' => 'Varnish not detected.' ];
        }

        $purge_response = wp_remote_request(
            $home_url,
            [
                'method'  => 'PURGE',
                'headers' => [
                    'Host' => $host,
                ],
            ]
        );

        if ( is_wp_error( $purge_response ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Varnish PURGE request failed.' ];
        }

        $status_code = wp_remote_retrieve_response_code( $purge_response );

        if ( ! in_array( $status_code, [ 200, 204 ], true ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Unexpected Varnish response code: ' . $status_code ];
        }

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_varnish()


    /**
     * Clear Redis/Memcached
     *
     * @return array
     */
    public function clear_redis_memcached() {
        global $wp_object_cache;

        // Redis
        if ( class_exists( 'Redis' ) && method_exists( $wp_object_cache, 'redis_instance' ) ) {
            $redis = $wp_object_cache->redis_instance();
            if ( $redis instanceof \Redis ) {
                if ( $redis->flushAll() ) {
                    return [ 'status' => 'success', 'error_message' => null ];
                }

                return [ 'status' => 'fail', 'error_message' => 'Redis flushAll() failed.' ];
            }
        }

        // Memcached
        if ( class_exists( 'Memcached' ) && isset( $wp_object_cache->m ) ) {
            if ( $wp_object_cache->m instanceof \Memcached ) {
                if ( $wp_object_cache->m->flush() ) {
                    return [ 'status' => 'success', 'error_message' => null ];
                }

                return [ 'status' => 'fail', 'error_message' => 'Memcached flush() failed.' ];
            }
        }

        // Memcache (legacy)
        if ( class_exists( 'Memcache' ) && isset( $wp_object_cache->m ) ) {
            if ( $wp_object_cache->m instanceof \Memcache ) {
                if ( $wp_object_cache->m->flush() ) {
                    return [ 'status' => 'success', 'error_message' => null ];
                }

                return [ 'status' => 'fail', 'error_message' => 'Memcache flush() failed.' ];
            }
        }

        // Fallback
        if ( wp_cache_flush() ) {
            return [ 'status' => 'success', 'error_message' => null ];
        }

        return [ 'status' => 'fail', 'error_message' => 'No persistent cache backend flushed.' ];
    } // End clear_redis_memcached()


    /**
     * Clear Fragment Cache
     *
     * @return array
     */
    public function clear_fragment_cache() {
        global $wpdb;

        return $this->delete_options_like( [ '%' . $wpdb->esc_like( '_fragment_' ) . '%' ] );
    } // End clear_fragment_cache()


    /**
     * Clear REST API Cache
     *
     * @return array
     */
    public function clear_rest_api_cache() {
        global $wpdb;

        return $this->delete_options_like( [ '%' . $wpdb->esc_like( 'rest_cache' ) . '%', '%' . $wpdb->esc_like( 'api_cache' ) . '%' ] );
    } // End clear_rest_api_cache()


    /**
     * Clear hosting-level cache via purge URL
     *
     * @return array
     */
    public function clear_hosting_cache() {
        $purge_url = get_option( CCEVERYWHERE__TEXTDOMAIN . '_hosting_purge_url' );

        if ( empty( $purge_url ) ) {
            return [ 'status' => 'skipped', 'error_message' => 'No hosting purge URL configured.' ];
        }

        $response = wp_remote_get( sanitize_url( $purge_url ) );

        if ( is_wp_error( $response ) ) {
            return [ 'status' => 'fail', 'error_message' => $response->get_error_message() ];
        }

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_hosting_cache()


    /**
     * Clear the Nginx page cache for the current page or the whole site
     *
     * @return array
     */
    public function clear_nginx_cache() {
        $url = Nginx::get_admin_bar_page_url();
        if ( '' === $url ) {
            return [ 'status' => 'info', 'error_message' => 'This content is not published, so there is no cached page to clear.' ];
        }

        $result = Nginx::purge( $url ?? home_url( '/*' ) );
        if ( $url && 'success' === $result[ 'status' ] ) {
            $result[ 'error_message' ] = 'Cleared ' . $url;
        }
        return $result;
    } // End clear_nginx_cache()


    /**
     * Clear generic CDN cache via purge URL and optional API key
     *
     * @return array
     */
    public function clear_cdn_generic_cache() {
        $purge_url = sanitize_url( get_option( CCEVERYWHERE__TEXTDOMAIN . '_cdn_purge_url' ) );
        $api_key = trim( get_option( CCEVERYWHERE__TEXTDOMAIN . '_cdn_api_key' ) );

        if ( empty( $purge_url ) ) {
            return [ 'status' => 'skipped', 'error_message' => 'No CDN purge endpoint configured.' ];
        }

        $args = [
            'method'   => 'POST',
            'blocking' => true,
            'timeout'  => 45,
        ];

        if ( ! empty( $api_key ) ) {
            $args[ 'headers' ] = [ 'Authorization' => 'Bearer ' . $api_key ];
        }

        $response = wp_remote_request( $purge_url, $args );

        if ( is_wp_error( $response ) ) {
            return [ 'status' => 'fail', 'error_message' => $response->get_error_message() ];
        }

        $status_code = wp_remote_retrieve_response_code( $response );

        if ( $status_code < 200 || $status_code >= 300 ) {
            return [ 'status' => 'fail', 'error_message' => 'Unexpected CDN response code: ' . $status_code ];
        }

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_cdn_generic_cache()


    /**
     * Clear Cloudflare cache via zone ID
     *
     * @return array
     */
    public function clear_cloudflare_cache() {
        // Sanitize when retrieving from the database
        $zone_id   = sanitize_text_field( get_option( CCEVERYWHERE__TEXTDOMAIN . '_cloudflare_zone_id' ) );

        // For tokens/passwords, trim whitespace. 
        // We avoid heavy sanitation here to prevent corrupting the key format.
        $api_token = trim( get_option( CCEVERYWHERE__TEXTDOMAIN . '_cloudflare_api_token' ) );

        // 1. Validation
        if ( empty( $zone_id ) || empty( $api_token ) ) {
            return [ 
                'status' => 'skipped', 
                'error_message' => 'Cloudflare Zone ID or API Token not configured.' 
            ];
        }

        $url = "https://api.cloudflare.com/client/v4/zones/" . sanitize_text_field( $zone_id ) . "/purge_cache";

        // 2. Prepare the Request
        $args = [
            'method'      => 'POST',
            'blocking'    => true,
            'headers'     => [
                'Authorization' => 'Bearer ' . $api_token,
                'Content-Type'  => 'application/json',
            ],
            'body'        => json_encode([
                'purge_everything' => true 
            ]),
            'timeout'     => 45,
        ];

        // 3. Execute the Request
        $response = wp_remote_post( $url, $args );

        // 4. Handle Errors
        if ( is_wp_error( $response ) ) {
            return [ 'status' => 'fail', 'error_message' => $response->get_error_message() ];
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        // Cloudflare returns a 200 OK even if 'success' is false (with an error array)
        if ( empty( $body[ 'success' ] ) ) {
            $error = ! empty( $body[ 'errors' ][0][ 'message' ] ) ? $body[ 'errors' ][0][ 'message' ] : 'Unknown Cloudflare Error';
            return [ 'status' => 'fail', 'error_message' => $error ];
        }

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_cloudflare_cache()


    /**
     * Clear PHP sessions
     *
     * @return array
     */
    public function clear_sessions() {
        if ( session_status() === PHP_SESSION_NONE ) {
            return [ 'status' => 'success', 'error_message' => null ];
        }

        session_unset();
        session_destroy();
        $_SESSION = [];

        if ( empty( $_SESSION ) ) {
            return [ 'status' => 'success', 'error_message' => null ];
        }

        return [ 'status' => 'fail', 'error_message' => 'Session data still present after destroy.' ];
    } // End clear_sessions()


    /**
     * Clear cookies
     *
     * @return array
     */
    public function clear_cookies() {
        if ( empty( $_COOKIE ) ) {
            return [ 'status' => 'success', 'error_message' => null ];
        }

        $sanitized_cookies = filter_var_array( $_COOKIE, FILTER_SANITIZE_FULL_SPECIAL_CHARS );

        foreach ( $sanitized_cookies as $cookie_name => $cookie_value ) {
            $cookie_name = preg_replace( '/[^a-zA-Z0-9_\-]/', '', $cookie_name );

            if ( strpos( $cookie_name, 'wordpress_logged_in_' ) !== false ||
                strpos( $cookie_name, 'wordpress_sec_' ) !== false ||
                strpos( $cookie_name, 'wp-settings-' ) !== false ) {
                continue;
            }

            setcookie( $cookie_name, '', time() - 3600, '/' );
            unset( $_COOKIE[ $cookie_name ] );
        }

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_cookies()


    /**
     * Clear browser cache
     *
     * @return array
     */
    public function clear_browser_cache() {
        if ( headers_sent() ) {
            return [ 'status' => 'fail', 'error_message' => 'Headers already sent.' ];
        }

        header( 'Cache-Control: no-cache, no-store, must-revalidate', true );
        header( 'Pragma: no-cache', true );
        header( 'Expires: 0', true );

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_browser_cache()


    /**
     * Clear Cornerstone cache
     *
     * @return array
     */
    public function clear_cornerstone() {
        do_action( 'cs_purge_tmp' );
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_cornerstone()


    /**
     * Clear Elementor cache
     *
     * @return array
     */
    public function clear_elementor() {
        if ( class_exists( '\Elementor\Plugin' ) ) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'Elementor class not found.' ];
    } // End clear_elementor()


    /**
     * Clear WP Super Cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_wp_super_cache() {
        if ( function_exists( 'wp_cache_clear_cache' ) ) {
            wp_cache_clear_cache();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'Function wp_cache_clear_cache() not available.' ];
    } // End clear_wp_super_cache()


    /**
     * Clear W3 Total Cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_w3_total_cache() {
        if ( function_exists( 'w3tc_flush_all' ) ) {
            w3tc_flush_all();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'Function w3tc_flush_all() not available.' ];
    } // End clear_w3_total_cache()


    /**
     * Clear WP Rocket cache
     *
     * @return array
     */
    public function clear_wp_rocket() {
        if ( function_exists( 'rocket_clean_domain' ) ) {
            rocket_clean_domain();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'Function rocket_clean_domain() not available.' ];
    } // End clear_wp_rocket()


    /**
     * Clear LiteSpeed Cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_litespeed_cache() {
        do_action( 'litespeed_purge_all' );
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_litespeed_cache()


    /**
     * Clear SG Optimizer cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_sg_optimizer() {
        if ( class_exists( 'SG_CachePress_Supercacher' ) ) {
            \SG_CachePress_Supercacher::purge_cache();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'SG_CachePress_Supercacher class not found.' ];
    } // End clear_sg_optimizer()


    /**
     * Clear Cloudflare cache
     * 
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_cloudflare() {
        if ( class_exists( 'CF\WordPress\Hooks' ) ) {
            \CF\WordPress\Hooks::purgeCacheEverything();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'Cloudflare Hooks class not found.' ];
    } // End clear_cloudflare()


    /**
     * Clear Autoptimize cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_autoptimize() {
        if ( class_exists( 'autoptimizeCache' ) ) {
            $autoptimize_cache = new autoptimizeCache();
            $autoptimize_cache->clearall();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'autoptimizeCache class not found.' ];
    } // End clear_autoptimize()


    /**
     * Clear Swift Performance cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_swift_performance() {
        if ( function_exists( 'swift_performance_cache_clear' ) ) {
            swift_performance_cache_clear();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'Function swift_performance_cache_clear() not available.' ];
    } // End clear_swift_performance()


    /**
     * Clear Comet Cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_comet_cache() {
        if ( function_exists( 'comet_cache_clear_cache' ) ) {
            comet_cache_clear_cache();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'Function comet_cache_clear_cache() not available.' ];
    } // End clear_comet_cache()


    /**
     * Clear WP Fastest Cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_wp_fastest_cache() {
        if ( function_exists( 'wpfc_clear_cache' ) ) {
            wpfc_clear_cache();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'Function wpfc_clear_cache() not available.' ];
    } // End clear_wp_fastest_cache()


    /**
     * Clear Hummingbird Cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_hummingbird_cache() {
        if ( ! method_exists( '\Hummingbird\Cache', 'clear_all_cache' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Hummingbird\Cache::clear_all_cache() not available.' ];
        }

        \Hummingbird\Cache::clear_all_cache();
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_hummingbird_cache()


    /**
     * Clear Nginx Helper cache for the current page or the whole site
     *
     * @return array
     */
    public function clear_nginx_helper() {
        global $nginx_purger;

        $url = Nginx::get_admin_bar_page_url();
        if ( '' === $url ) {
            return [ 'status' => 'info', 'error_message' => 'This content is not published, so there is no cached page to clear.' ];
        }

        if ( $url ) {
            if ( ! is_object( $nginx_purger ) || ! method_exists( $nginx_purger, 'purge_url' ) ) {
                return [ 'status' => 'info', 'error_message' => 'Nginx Helper page purge is not available.' ];
            }
            $nginx_purger->purge_url( $url );
            return [ 'status' => 'success', 'error_message' => 'Purge requested for ' . $url ];
        }

        if ( ! has_action( 'rt_nginx_helper_purge_all' ) ) {
            return [ 'status' => 'info', 'error_message' => 'Nginx Helper purge hook not registered.' ];
        }

        do_action( 'rt_nginx_helper_purge_all' );
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_nginx_helper()


    /**
     * Clear WP Optimize cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_wp_optimize() {
        if ( function_exists( 'wp_optimize_clear_cache' ) ) {
            wp_optimize_clear_cache();
            return [ 'status' => 'success', 'error_message' => null ];
        }
        return [ 'status' => 'fail', 'error_message' => 'Function wp_optimize_clear_cache() not available.' ];
    } // End clear_wp_optimize()


    /**
     * Clear Breeze cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_breeze() {
        if ( ! has_action( 'breeze_clear_all_cache' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Breeze clear cache hook not registered.' ];
        }

        do_action( 'breeze_clear_all_cache' );
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_breeze()


    /**
     * Clear WP Engine cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_wp_engine() {
        if ( ! method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
            return [ 'status' => 'info', 'error_message' => 'WP Engine cache function not available.' ];
        }

        \WpeCommon::purge_varnish_cache();

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_wp_engine()


    /**
     * Clear Kinsta cache via purge URL
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_kinsta() {
        if ( ! defined( 'KINSTAMU_VERSION' ) ) {
            return [ 'status' => 'info', 'error_message' => 'Kinsta MU plugin not detected.' ];
        }

        $response = wp_remote_get( 'https://localhost/kinsta-clear-cache-all', [
            'sslverify' => false,
            'timeout'   => 5
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'status' => 'fail', 'error_message' => $response->get_error_message() ];
        }

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_kinsta()


    /**
     * Clear NitroPack cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_nitropack() {
        if ( ! function_exists( 'nitropack_sdk_purge' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'NitroPack SDK not available.' ];
        }

        nitropack_sdk_purge();
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_nitropack()


    /**
     * Clear Pantheon cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_pantheon() {
        if ( ! function_exists( 'pantheon_wp_clear_edge_all' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Pantheon clear edge function not available.' ];
        }

        pantheon_wp_clear_edge_all();
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_pantheon()


    /**
     * Clear Cache Enabler cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_cache_enabler() {
        if ( ! function_exists( 'cache_enabler_clear_total_cache' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Function cache_enabler_clear_total_cache() not available.' ];
        }

        cache_enabler_clear_total_cache();
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_cache_enabler()


    /**
     * Clear SpinupWP cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_spinupwp() {
        if ( ! function_exists( 'spinupwp_purge_site_cache' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Function spinupwp_purge_site_cache() not available.' ];
        }

        spinupwp_purge_site_cache();
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_spinupwp()


    /**
     * Clear Cachify cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_cachify() {
        if ( ! has_action( 'cachify_flush_cache' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Cachify flush hook not registered.' ];
        }

        do_action( 'cachify_flush_cache' );
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_cachify()


    /**
     * Clear Powered Cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_powered_cache() {
        if ( ! function_exists( 'powered_cache_flush_cache' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Function powered_cache_flush_cache() not available.' ];
        }

        powered_cache_flush_cache();
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_powered_cache()


    /**
     * Clear Rocket.net cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_rocketnet() {
        if ( ! function_exists( 'rocketnet_purge_cache' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Function rocketnet_purge_cache() not available.' ];
        }

        rocketnet_purge_cache();
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_rocketnet()


    /**
     * Clear RedisCachePro cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_object_cache_pro() {
        if ( ! class_exists( '\RedisCachePro\Plugin' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'RedisCachePro\Plugin class not found.' ];
        }

        if ( function_exists( 'wp_cache_flush_runtime' ) ) {
            wp_cache_flush_runtime();
        } else {
            wp_cache_flush();
        }

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_object_cache_pro()


    /**
     * Clear WP Cloudflare Super Page Cache
     *
     * @unconfirmed Method not verified against plugin source
     * @return array
     */
    public function clear_wp_cloudflare_super_page_cache() {
        if ( ! has_action( 'switch_to_blog' ) && ! class_exists( '\SW_CLOUDFLARE_PAGECACHE' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'SW_CLOUDFLARE_PAGECACHE class not found.' ];
        }

        if ( ! class_exists( '\SW_CLOUDFLARE_PAGECACHE' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'SW_CLOUDFLARE_PAGECACHE class not found.' ];
        }

        do_action( 'switch_to_wp_cloudflare_super_page_cache_purge_all' );
        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_wp_cloudflare_super_page_cache()


    /**
     * Check if the Seraphinite Accelerator API is available
     *
     * @return bool
     */
    public function is_seraphinite_available() {
        return class_exists( 'seraph_accel\API' ) && method_exists( 'seraph_accel\API', 'OperateCache' ) && defined( 'seraph_accel\API::CACHE_OP_DEL' );
    } // End is_seraphinite_available()


    /**
     * Clear Seraphinite Accelerator cache
     *
     * @unconfirmed Wildcard scope not verified against a live install
     * @return array
     */
    public function clear_seraphinite_accelerator() {
        if ( ! $this->is_seraphinite_available() ) {
            return [ 'status' => 'fail', 'error_message' => 'seraph_accel\API::OperateCache() not available.' ];
        }

        foreach ( [ '/', '/*' ] as $scope ) {
            \seraph_accel\API::OperateCache( \seraph_accel\API::CACHE_OP_DEL, $scope );
        }

        return [ 'status' => 'success', 'error_message' => null ];
    } // End clear_seraphinite_accelerator()


    /**
     * Save fatal errors that kill an AJAX clearing action
     *
     * @return void
     */
    public function capture_fatal() {
        if ( ! $this->active_key ) {
            return;
        }

        $error = error_get_last();
        $fatal_types = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ];

        if ( ! $error || ! in_array( $error[ 'type' ], $fatal_types, true ) ) {
            return;
        }

        $message = sprintf( 'Fatal error: %s in %s on line %d', $error[ 'message' ], $error[ 'file' ], $error[ 'line' ] );

        try {
            $this->update_clear_action( $this->active_key, [
                'end'           => microtime( true ),
                'status'        => 'fail',
                'error_message' => $message
            ] );
        } catch ( \Throwable $e ) {
            unset( $e );
        }

        error_log( 'Clear Cache Everywhere [' . $this->active_key . ']: ' . $message );
    } // End capture_fatal()


    /**
     * Save an HTTP-level failure reported by the browser
     *
     * @return void
     */
    public function ajax_log_client_error() {
        check_ajax_referer( $this->nonce, 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'Unauthorized', 'clear-cache-everywhere' ) );
        }

        $key         = sanitize_text_field( wp_unslash( $_POST[ 'key' ] ?? '' ) );
        $http_status = absint( $_POST[ 'http_status' ] ?? 0 );
        $detail      = sanitize_text_field( wp_unslash( $_POST[ 'detail' ] ?? '' ) );
        $results     = get_option( $this->option_key, [] );
        $current     = $results[ $key ][ 'status' ] ?? '';

        if ( ! $key || 'fail' === $current ) {
            wp_send_json_success();
        }

        if ( in_array( $current, [ 'running', '' ], true ) ) {
            $message = sprintf( 'HTTP %d from admin-ajax.php (no PHP result saved). Response: %s', $http_status, $detail );
        } else {
            $message = sprintf( 'The action finished on the server and saved %s, but the response failed with HTTP %d. Something broke after it ran (often an object cache or a hook). Response: %s', strtoupper( $current ), $http_status, $detail );
        }

        $this->update_clear_action( $key, [
            'end'           => microtime( true ),
            'status'        => 'fail',
            'error_message' => $message
        ] );

        wp_send_json_success();
    } // End ajax_log_client_error()


    /**
     * Delete options matching LIKE patterns in batches, skipping this plugin's own options
     *
     * @param array $patterns LIKE patterns already passed through esc_like().
     * @return array
     */
    public function delete_options_like( $patterns ) {
        global $wpdb;

        $own_hyphen = $wpdb->esc_like( CCEVERYWHERE__TEXTDOMAIN . '_' ) . '%';
        $own_under  = $wpdb->esc_like( 'clear_cache_everywhere_' ) . '%';
        $sql        = "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT 500";

        foreach ( $patterns as $pattern ) {
            do {
                $deleted = $wpdb->query( $wpdb->prepare( $sql, $pattern, $own_hyphen, $own_under ) );

                if ( false === $deleted ) {
                    return [ 'status' => 'fail', 'error_message' => sprintf( 'Database error: %s | Pattern: %s', $wpdb->last_error ?: 'unknown', $pattern ) ];
                }
            } while ( 500 === $deleted );
        }

        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );

        return [ 'status' => 'success', 'error_message' => null ];
    } // End delete_options_like()


    /**
     * Run a single AJAX action
     */
    public function ajax_clear_action() {
        check_ajax_referer( $this->nonce, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'Unauthorized', 'clear-cache-everywhere' ) );
        }

        $key = sanitize_text_field( wp_unslash( $_POST[ 'key' ] ?? '' ) );
        if ( ! $key ) {
            wp_send_json_error( __( 'Missing action key.', 'clear-cache-everywhere' ) );
        }

        $clearing_actions = $this->get_clearing_actions();
        $action = null;
        foreach ( $clearing_actions as $a ) {
            if ( $a[ 'key' ] === $key && $a[ 'run_context' ] === 'ajax' ) {
                $action = $a;
                break;
            }
        }

        if ( ! $action ) {
            wp_send_json_error( __( 'Invalid or non-AJAX action.', 'clear-cache-everywhere' ) );
        }

        // Determine callback
        $dev_callback = $action[ 'callback' ];
        if ( ! empty( $dev_callback ) && is_callable( $dev_callback ) ) {
            $callback = $dev_callback;
        } else {
            $method = 'clear_' . $key;
            if ( ! method_exists( $this, $method ) ) {
                $this->update_clear_action( $key, [
                    'start'         => time(),
                    'end'           => time(),
                    'status'        => 'skipped',
                    'error_message' => __( 'Method does not exist.', 'clear-cache-everywhere' )
                ] );
                wp_send_json_error( __( 'Method does not exist.', 'clear-cache-everywhere' ) );
            }
            $callback = [ $this, $method ];
        }

        // Mark running
        $start_time = microtime( true );
        $this->update_clear_action( $key, [
            'start'         => $start_time,
            'status'        => 'running',
            'error_message' => null
        ] );

        // Before Hook
        unset( $action[ 'run_context' ], $action[ 'enabled' ] );
        do_action( 'cceverywhere_before_clear', $action );

        // Execute
        $this->active_key = $key;
        register_shutdown_function( [ $this, 'capture_fatal' ] );

        try {
            $result = call_user_func( $callback );
            $status = $result[ 'status' ] ?? 'fail';
            $error  = $result[ 'error_message' ] ?? null;
        } catch ( \Throwable $e ) {
            $status = 'fail';
            $error  = $this->format_throwable( $e );
        }

        // Update final
        $end_time = microtime( true );
        $this->update_clear_action( $key, [
            'end'           => $end_time,
            'status'        => $status,
            'error_message' => $error
        ] );

        // After Hook
        do_action( 'cceverywhere_after_clear', $action, $status, $error );

        // Return result
        wp_send_json_success( [
            'key'           => $key,
            'status'        => $status,
            'error_message' => $error,
            'start'         => $start_time,
            'end'           => $end_time,
            'datetime'      => wp_date( 'F j, Y \a\t g:i a', (int) floor( $end_time ) )
        ] );
    } // End ajax_clear_action()


    /**
     * Run all page-context actions
     */
    public function ajax_run_page_actions() {
        check_ajax_referer( $this->nonce, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'Unauthorized', 'clear-cache-everywhere' ) );
        }

        $clearing_actions = $this->get_clearing_actions();
        $results = [];

        foreach ( $clearing_actions as $action ) {
            if ( $action[ 'enabled' ] !== true ) {
                continue;
            }

            $key = $action[ 'key' ] ?? null;
            $run_context = $action[ 'run_context' ] ?? null;

            if ( ! $key || ! $run_context || $run_context !== 'page' ) {
                continue;
            }

            if ( isset( $action[ 'callback' ] ) && is_callable( $action[ 'callback' ] ) ) {
                $callback = $action[ 'callback' ];
            } else {
                $method = 'clear_' . $key;
                if ( ! method_exists( $this, $method ) ) {
                    $time_now = microtime( true );
                    $this->update_clear_action( $key, [
                        'start'         => $time_now,
                        'end'           => $time_now,
                        'status'        => 'skipped',
                        'error_message' => __( 'Method does not exist.', 'clear-cache-everywhere' )
                    ] );
                    $results[ $key ] = [
                        'status'        => 'skipped',
                        'error_message' => __( 'Method does not exist.', 'clear-cache-everywhere' ),
                        'start'         => $time_now,
                        'end'           => $time_now,
                        'datetime'      => wp_date( 'F j, Y \a\t g:i a', (int) floor( $time_now ) )
                    ];
                    continue;
                }
                $callback = [ $this, $method ];
            }

            $start_time = microtime( true );
            $this->update_clear_action( $key, [
                'start'         => $start_time,
                'status'        => 'running',
                'error_message' => null
            ] );

            // Before Hook
            unset( $action[ 'run_context' ], $action[ 'enabled' ] );
            do_action( 'cceverywhere_before_clear', $action );

            try {
                $result = call_user_func( $callback );
                $status = $result[ 'status' ] ?? 'fail';
                $error  = $result[ 'error_message' ] ?? null;
            } catch ( \Throwable $e ) {
                $status = 'fail';
                $error  = $this->format_throwable( $e );
            }

            $end_time = microtime( true );
            $this->update_clear_action( $key, [
                'end'           => $end_time,
                'status'        => $status,
                'error_message' => $error
            ] );

            // After Hook
            do_action( 'cceverywhere_after_clear', $action, $status, $error );

            $results[ $key ] = [
                'status'        => $status,
                'error_message' => $error,
                'start'         => $start_time,
                'end'           => $end_time,
                'datetime'      => wp_date( 'F j, Y \a\t g:i a', (int) floor( $end_time ) )
            ];
        }

        wp_send_json_success( $results );
    } // End ajax_run_page_actions()


    /**
     * Run a single page or AJAX action
     */
    public function ajax_run_single_page_action() {
        check_ajax_referer( $this->nonce, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'Unauthorized', 'clear-cache-everywhere' ) );
        }

        $key = sanitize_text_field( wp_unslash( $_POST[ 'key' ] ?? '' ) );
        if ( ! $key ) {
            wp_send_json_error( __( 'Missing action key.', 'clear-cache-everywhere' ) );
        }

        $clearing_actions = $this->get_clearing_actions();
        $action = null;
        foreach ( $clearing_actions as $action_item ) {
            if ( $action_item[ 'key' ] === $key ) {
                $action = $action_item;
                break;
            }
        }

        if ( ! $action ) {
            wp_send_json_error( __( 'Invalid action key.', 'clear-cache-everywhere' ) );
        }

        // Determine callback
        $callback = null;
        if ( isset( $action[ 'callback' ] ) && is_callable( $action[ 'callback' ] ) ) {
            $callback = $action[ 'callback' ];
        } else {
            $method = 'clear_' . $key;
            if ( method_exists( $this, $method ) ) {
                $callback = [ $this, $method ];
            } else {
                $time_now = microtime( true );
                $this->update_clear_action( $key, [
                    'start'         => $time_now,
                    'end'           => $time_now,
                    'status'        => 'skipped',
                    'error_message' => __( 'Method does not exist.', 'clear-cache-everywhere' )
                ] );
                wp_send_json_error( __( 'Method does not exist.', 'clear-cache-everywhere' ) );
            }
        }

        // Mark running
        $start_time = microtime( true );
        $this->update_clear_action( $key, [
            'start'         => $start_time,
            'status'        => 'running',
            'error_message' => null
        ] );

        // Before Hook
        unset( $action[ 'run_context' ], $action[ 'enabled' ] );
        do_action( 'cceverywhere_before_clear', $action );

        // Execute
        try {
            $result = call_user_func( $callback );
            $status = $result[ 'status' ] ?? 'fail';
            $error  = $result[ 'error_message' ] ?? null;
        } catch ( \Throwable $e ) {
            $status = 'fail';
            $error  = $this->format_throwable( $e );
        }

        // Update final state
        $end_time = microtime( true );
        $this->update_clear_action( $key, [
            'end'           => $end_time,
            'status'        => $status,
            'error_message' => $error
        ] );

        // After Hook
        do_action( 'cceverywhere_after_clear', $action, $status, $error );

        wp_send_json_success( [
            'key'           => $key,
            'status'        => $status,
            'error_message' => $error,
            'start'         => $start_time,
            'end'           => $end_time,
            'datetime'      => wp_date( 'F j, Y \a\t g:i a', (int) floor( $end_time ) )
        ] );
    } // End ajax_run_single_page_action()


    /**
	 * Enqueue JQuery
	 *
	 * @return void
	 */
	public function enqueue_scripts( $hook = '' ) {
        wp_enqueue_script( 'jquery' );
        wp_enqueue_script( CCEVERYWHERE_TEXTDOMAIN . '-clear', CCEVERYWHERE_JS_PATH . 'clear-cache.js', [ 'jquery' ], CCEVERYWHERE_SCRIPT_VERSION, true );

        $cache_cleared_text = $this->get_cache_cleared_text();

        wp_localize_script( CCEVERYWHERE_TEXTDOMAIN . '-clear', 'cceverywhere_ajax', [
            'ajax_url'         => admin_url( 'admin-ajax.php' ),
            'nonce'            => wp_create_nonce( $this->nonce ),
            'is_settings_page' => ( is_admin() && $hook === CCEVERYWHERE_SETTINGS_SCREEN_ID && 'settings' === Settings::get_current_tab() ),
            'console_log'      => Logs::console_log(),
            'clearing_actions' => $this->get_clearing_actions(),
            'text'             => [
                'no_actions'     => __( 'No cache clearing actions configured. Please update your settings below.', 'clear-cache-everywhere' ),
                'clearing_cache' => __( 'Clearing', 'clear-cache-everywhere' ),
                'cache_cleared'  => $cache_cleared_text,
                'cache_failed'   => __( 'Cache clearing failed. Please try again.', 'clear-cache-everywhere' ),
                'page_reload'    => __( 'Reloading page to clear this action...', 'clear-cache-everywhere' ),
                'please_wait'    => __( 'Please do not navigate away or close the browser while cache clearing is in progress.', 'clear-cache-everywhere' ),
                'last_cleared'   => __( 'Last cleared on ', 'clear-cache-everywhere' ),
                'last_attempted' => __( 'Last attempted on ', 'clear-cache-everywhere' ),
                /* translators: 1: number of failed actions, 2: comma-separated action names */
                'completed_with' => __( 'Completed with %1$d failure(s): %2$s. See the Logs tab for details. Reloading...', 'clear-cache-everywhere' ),
                'no_result'      => __( 'No result returned. Check the Logs tab.', 'clear-cache-everywhere' ),
            ],
        ] );
    } // End enqueue_scripts()

}