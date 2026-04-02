<?php
/**
 * ECA_REST_Controller
 *
 * Registers all REST API endpoints under /wp-json/eca/v1/
 *
 * Authentication: include header  X-ECA-API-Key: <your-key>
 * in every request from your Next.js app.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ECA_REST_Controller {

    const API_NAMESPACE = 'eca/v1';

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_routes() {
        $ns = self::API_NAMESPACE;

        // ── Pages ──────────────────────────────────────────────────────────

        // GET  /eca/v1/pages
        register_rest_route( $ns, '/pages', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'get_pages' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
            'args'                => [
                'per_page' => [ 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200 ],
                'status'   => [ 'type' => 'string',  'default' => 'any' ],
                'search'   => [ 'type' => 'string' ],
            ],
        ] );

        // POST /eca/v1/pages
        register_rest_route( $ns, '/pages', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'create_page' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
            'args'                => [
                'title'          => [ 'type' => 'string', 'required' => true ],
                'status'         => [ 'type' => 'string', 'default' => 'draft', 'enum' => [ 'publish', 'draft', 'pending', 'private' ] ],
                'slug'           => [ 'type' => 'string' ],
                'template_id'    => [ 'type' => 'integer' ],
                'parent'         => [ 'type' => 'integer', 'default' => 0 ],
                'elementor_data' => [],
            ],
        ] );

        // GET  /eca/v1/pages/{id}
        register_rest_route( $ns, '/pages/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'get_page' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
            'args'                => [
                'id' => [ 'type' => 'integer', 'required' => true ],
            ],
        ] );

        // PUT/PATCH  /eca/v1/pages/{id}
        register_rest_route( $ns, '/pages/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::EDITABLE,
            'callback'            => [ __CLASS__, 'update_page' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
            'args'                => [
                'id'             => [ 'type' => 'integer', 'required' => true ],
                'title'          => [ 'type' => 'string' ],
                'status'         => [ 'type' => 'string', 'enum' => [ 'publish', 'draft', 'pending', 'private' ] ],
                'content'        => [ 'type' => 'string' ],
                'elementor_data'     => [],
                'page_settings'      => [ 'type' => 'object' ],
                'featured_image_id'  => [ 'type' => 'integer' ],
                'post_meta'          => [ 'type' => 'object', 'default' => [] ],
            ],
        ] );

        // POST /eca/v1/pages/{id}/inject
        register_rest_route( $ns, '/pages/(?P<id>\d+)/inject', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'inject_content' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
            'args'                => [
                'id'         => [ 'type' => 'integer', 'required' => true ],
                'injections' => [ 'type' => 'array', 'required' => true ],
            ],
        ] );

        // POST /eca/v1/pages/{id}/flush-cache
        register_rest_route( $ns, '/pages/(?P<id>\d+)/flush-cache', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'flush_page_cache' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
            'args'                => [
                'id' => [ 'type' => 'integer', 'required' => true ],
            ],
        ] );

        // ── Templates ──────────────────────────────────────────────────────

        // GET  /eca/v1/templates
        register_rest_route( $ns, '/templates', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'get_templates' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
        ] );

        // GET  /eca/v1/templates/{id}
        register_rest_route( $ns, '/templates/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'get_template' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
            'args'                => [
                'id' => [ 'type' => 'integer', 'required' => true ],
            ],
        ] );

        // ── Media ─────────────────────────────────────────────────────────

        // POST /eca/v1/media
        register_rest_route( $ns, '/media', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'upload_media' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
            'args'                => [
                'image_url' => [ 'type' => 'string', 'required' => true ],
                'title'     => [ 'type' => 'string', 'default' => '' ],
            ],
        ] );

        // ── Global cache ───────────────────────────────────────────────────

        // POST /eca/v1/flush-cache
        register_rest_route( $ns, '/flush-cache', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'flush_global_cache' ],
            'permission_callback' => [ __CLASS__, 'check_auth' ],
        ] );

        // ── Health check (no auth) ─────────────────────────────────────────

        // GET  /eca/v1/health
        register_rest_route( $ns, '/health', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'health_check' ],
            'permission_callback' => '__return_true',
        ] );
    }

    // -------------------------------------------------------------------------
    // Handlers
    // -------------------------------------------------------------------------

    public static function get_pages( WP_REST_Request $request ) {
        $args = [];
        if ( $request->get_param( 'per_page' ) ) {
            $args['posts_per_page'] = (int) $request->get_param( 'per_page' );
        }
        if ( $request->get_param( 'status' ) && $request->get_param( 'status' ) !== 'any' ) {
            $args['post_status'] = $request->get_param( 'status' );
        }
        if ( $request->get_param( 'search' ) ) {
            $args['s'] = $request->get_param( 'search' );
        }
        $pages = ECA_Elementor::get_pages( $args );
        return self::success( $pages );
    }

    public static function get_page( WP_REST_Request $request ) {
        $result = ECA_Elementor::get_page( (int) $request['id'] );
        return self::maybe_error( $result );
    }

    public static function create_page( WP_REST_Request $request ) {
        $result = ECA_Elementor::create_page( $request->get_json_params() ?? [] );
        return self::maybe_error( $result, 201 );
    }

    public static function update_page( WP_REST_Request $request ) {
        $params         = $request->get_json_params() ?? [];
        $params['id']   = (int) $request['id'];
        $result         = ECA_Elementor::update_page( (int) $request['id'], $params );
        return self::maybe_error( $result );
    }

    public static function inject_content( WP_REST_Request $request ) {
        $injections = $request->get_json_params()['injections'] ?? [];
        $result     = ECA_Elementor::inject_content( (int) $request['id'], $injections );
        return self::maybe_error( $result );
    }

    public static function flush_page_cache( WP_REST_Request $request ) {
        $result = ECA_Elementor::flush_page_cache( (int) $request['id'] );
        return self::success( $result );
    }

    public static function get_templates( WP_REST_Request $request ) {
        return self::success( ECA_Elementor::get_templates() );
    }

    public static function get_template( WP_REST_Request $request ) {
        $result = ECA_Elementor::get_template( (int) $request['id'] );
        return self::maybe_error( $result );
    }

    public static function flush_global_cache( WP_REST_Request $request ) {
        return self::success( ECA_Elementor::flush_global_cache() );
    }

    public static function upload_media( WP_REST_Request $request ) {
        $image_url = esc_url_raw( $request->get_param( 'image_url' ) );
        $title     = sanitize_text_field( $request->get_param( 'title' ) );
        $alt_text  = sanitize_text_field( $request->get_param( 'alt_text' ) );

        if ( empty( $image_url ) ) {
            return new WP_REST_Response( [
                'success' => false,
                'message' => 'image_url is required.',
            ], 400 );
        }

        if ( ! function_exists( 'media_sideload_image' ) ) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $attachment_id = media_sideload_image( $image_url, 0, $title, 'id' );

        if ( is_wp_error( $attachment_id ) ) {
            return new WP_REST_Response( [
                'success' => false,
                'message' => $attachment_id->get_error_message(),
            ], 400 );
        }

        // Set alt text for SEO (Yoast checks this) — prefer explicit alt_text, fall back to title
        $final_alt = ! empty( $alt_text ) ? $alt_text : $title;
        if ( $final_alt ) {
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $final_alt ) );
        }

        return self::success( [
            'id'  => $attachment_id,
            'url' => wp_get_attachment_url( $attachment_id ),
        ] );
    }

    public static function health_check() {
        return self::success( [
            'status'            => 'ok',
            'plugin_version'    => ECA_VERSION,
            'elementor_active'  => did_action( 'elementor/loaded' ),
            'elementor_version' => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
            'wp_version'        => get_bloginfo( 'version' ),
            'timestamp'         => current_time( 'c' ),
        ] );
    }

    // -------------------------------------------------------------------------
    // Auth
    // -------------------------------------------------------------------------

    /**
     * Permission callback for all protected endpoints.
     * Accepts:
     *   1. X-ECA-API-Key header (primary — for Next.js / server-to-server)
     *   2. Standard WP Application Password (Basic Auth fallback)
     */
    public static function check_auth( WP_REST_Request $request ) {
        // 1. Custom API key header
        $api_key = $request->get_header( 'X-ECA-API-Key' );
        if ( $api_key && ECA_Auth::validate_key( $api_key ) ) {
            return true;
        }

        // 2. WP Application Password / cookie auth fallback
        if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
            return true;
        }

        return new WP_Error(
            'rest_forbidden',
            'A valid X-ECA-API-Key header is required.',
            [ 'status' => 401 ]
        );
    }

    // -------------------------------------------------------------------------
    // Response helpers
    // -------------------------------------------------------------------------

    private static function success( $data, $status = 200 ) {
        return new WP_REST_Response( [
            'success' => true,
            'data'    => $data,
        ], $status );
    }

    private static function maybe_error( $result, $success_status = 200 ) {
        if ( is_wp_error( $result ) ) {
            return new WP_REST_Response( [
                'success' => false,
                'code'    => $result->get_error_code(),
                'message' => $result->get_error_message(),
            ], $result->get_error_data( $result->get_error_code() )['status'] ?? 400 );
        }
        return self::success( $result, $success_status );
    }
}
