<?php
/**
 * Native Nginx page cache purging
 */


/**
 * Define Namespaces
 */
namespace Apos37\ClearCache;


/**
 * Exit if accessed directly.
 */
if ( ! defined( 'ABSPATH' ) ) exit;


/**
 * Instantiate the class
 */
add_action( 'init', function() {
    (new Nginx())->init();
} );


/**
 * The class
 */
class Nginx {


    /**
     * URLs waiting to be purged at the end of the request
     *
     * @var array
     */
    private $queue = [];


    /**
     * Load on init
     */
    public function init() {
        if ( ! self::is_available() || ! get_option( CCEVERYWHERE__TEXTDOMAIN . '_nginx_auto_purge' ) ) {
            return;
        }

        add_action( 'pre_post_update', [ $this, 'queue_post' ] );
        add_action( 'wp_after_insert_post', [ $this, 'queue_post' ] );
        add_action( 'before_delete_post', [ $this, 'queue_post' ] );
        add_action( 'wp_insert_comment', [ $this, 'queue_comment' ] );
        add_action( 'edit_comment', [ $this, 'queue_comment' ] );
        add_action( 'transition_comment_status', [ $this, 'queue_comment_transition' ], 10, 3 );
    } // End init()


    /**
     * Whether an Nginx page cache was detected. Detection refreshes on the settings page.
     *
     * @return bool
     */
    public static function is_available() {
        static $available = null;
        if ( null !== $available ) {
            return $available;
        }

        $detected = get_option( 'cceverywhere_nginx_detected' );
        $on_settings_page = is_admin() && ! wp_doing_ajax() && 'clear_cache_everywhere' === sanitize_key( wp_unslash( $_GET[ 'page' ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( $on_settings_page ) {
            $response = wp_remote_head( home_url( '/' ), [ 'timeout' => 5 ] );
            if ( ! is_wp_error( $response ) ) {
                $detected = wp_remote_retrieve_header( $response, 'x-cache-status' ) ? 'yes' : 'no';
                update_option( 'cceverywhere_nginx_detected', $detected );
            }
        }

        $available = (bool) apply_filters( 'cceverywhere_nginx_available', 'yes' === $detected );
        return $available;
    } // End is_available()


    /**
     * Settings fields for the Hosting section
     *
     * @return array
     */
    public static function get_fields() {
        if ( ! self::is_available() ) {
            return [];
        }

        return [
            [
                'key'         => 'nginx_cache',
                'title'       => __( 'Nginx Cache', 'clear-cache-everywhere' ),
                'type'        => 'checkbox',
                'sanitize'    => 'sanitize_checkbox',
                'section'     => 'hosting',
                'default'     => TRUE,
                'run_context' => 'ajax',
                'comments'    => __( 'Purges the entire Nginx page cache.', 'clear-cache-everywhere' ),
            ],
            [
                'key'      => 'nginx_auto_purge',
                'title'    => __( 'Auto Purge Updated Content', 'clear-cache-everywhere' ),
                'type'     => 'checkbox',
                'sanitize' => 'sanitize_checkbox',
                'section'  => 'hosting',
                'default'  => FALSE,
                'comments' => __( 'Purges only the affected post or page from the Nginx cache when it or its comments change.', 'clear-cache-everywhere' ),
            ],
        ];
    } // End get_fields()


    /**
     * Purge through the Nginx /purge/ address. End the URL with * to purge everything under it.
     *
     * @param string $url
     * @return array
     */
    public static function purge( $url ) {
        $parts = wp_parse_url( $url );
        $purge_url = $parts[ 'scheme' ] . '://' . $parts[ 'host' ] . '/purge' . ( $parts[ 'path' ] ?? '/' );
        $response = wp_remote_get( $purge_url, [ 'timeout' => 10, 'redirection' => 0 ] );
        if ( is_wp_error( $response ) ) {
            return [ 'status' => 'fail', 'error_message' => $response->get_error_message() ];
        }

        $body = wp_remote_retrieve_body( $response );
        if ( false !== strpos( $body, 'wp-content' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'The purge request reached WordPress instead of the Nginx cache.' ];
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( in_array( $code, [ 404, 412 ], true ) ) {
            return [ 'status' => 'info', 'error_message' => 'Nothing was cached for this URL.' ];
        }

        if ( 200 !== $code || false === strpos( $body, 'Successful purge' ) ) {
            return [ 'status' => 'fail', 'error_message' => 'Unexpected purge response code: ' . $code ];
        }

        return [ 'status' => 'success', 'error_message' => null ];
    } // End purge()


    /**
     * The page the admin bar button was clicked on
     *
     * @return string|null One page's URL, an empty string when there is no cached page, or null for the whole site
     */
    public static function get_admin_bar_page_url() {
        if ( 'admin_bar' !== sanitize_key( wp_unslash( $_POST[ 'source' ] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in the AJAX handler.
            return null;
        }

        $referer = wp_get_referer();
        if ( ! $referer ) {
            return null;
        }

        $parts = wp_parse_url( $referer );
        $path = $parts[ 'path' ] ?? '/';
        if ( 0 === strpos( $referer, admin_url() ) ) {
            parse_str( $parts[ 'query' ] ?? '', $query );
            $post_id = absint( $query[ 'post' ] ?? 0 );
            if ( 'post.php' !== basename( $path ) || ! $post_id ) {
                return null;
            }
            return 'publish' === get_post_status( $post_id ) && is_post_type_viewable( get_post_type( $post_id ) ) ? get_permalink( $post_id ) : '';
        }

        $home = wp_parse_url( home_url() );
        return ( $parts[ 'host' ] ?? '' ) === $home[ 'host' ] ? $home[ 'scheme' ] . '://' . $home[ 'host' ] . $path : null;
    } // End get_admin_bar_page_url()


    /**
     * Purge one URL and record the result
     *
     * @param string $url
     * @return string Status
     */
    private function purge_and_log( $url ) {
        $start = microtime( true );
        $result = self::purge( $url );
        Logs::add( 'nginx_page', __( 'Nginx Page Purge', 'clear-cache-everywhere' ), [
            'start'         => $start,
            'end'           => microtime( true ),
            'status'        => $result[ 'status' ],
            'error_message' => trim( $url . ' ' . $result[ 'error_message' ] ),
        ] );
        return $result[ 'status' ];
    } // End purge_and_log()


    /**
     * Queue a published post
     *
     * @param int $post_id
     * @return void
     */
    public function queue_post( $post_id ) {
        if ( wp_is_post_revision( $post_id ) || 'publish' !== get_post_status( $post_id ) || ! is_post_type_viewable( get_post_type( $post_id ) ) ) {
            return;
        }

        if ( empty( $this->queue ) ) {
            add_action( 'shutdown', [ $this, 'purge_queue' ] );
        }

        $url = get_permalink( $post_id );
        $this->queue[ $url ] = $url;
    } // End queue_post()


    /**
     * Queue the post of an approved comment
     *
     * @param int $comment_id
     * @return void
     */
    public function queue_comment( $comment_id ) {
        $comment = get_comment( $comment_id );
        if ( $comment && '1' === (string) $comment->comment_approved ) {
            $this->queue_post( (int) $comment->comment_post_ID );
        }
    } // End queue_comment()


    /**
     * Queue the post when a comment is approved, unapproved or removed
     *
     * @param string $new_status
     * @param string $old_status
     * @param \WP_Comment $comment
     * @return void
     */
    public function queue_comment_transition( $new_status, $old_status, $comment ) {
        if ( 'approved' === $new_status || 'approved' === $old_status ) {
            $this->queue_post( (int) $comment->comment_post_ID );
        }
    } // End queue_comment_transition()


    /**
     * Purge everything queued during this request
     *
     * @return void
     */
    public function purge_queue() {
        foreach ( $this->queue as $url ) {
            $this->purge_and_log( $url );
        }
    } // End purge_queue()

}