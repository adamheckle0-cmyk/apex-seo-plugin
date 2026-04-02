<?php
/**
 * Plugin Name: Apex SEO
 * Plugin URI:  https://github.com/adamheckle0-cmyk/apex-seo-plugin
 * Description: Exposes Elementor page data via the WordPress REST API for external apps (e.g. Next.js). Supports reading, updating, and creating Elementor pages programmatically with cache management.
 * Version:     2.5.1
 * Author:      Your Name
 * License:     GPL-2.0+
 * Text Domain: apex-seo
 * Update URI:  https://github.com/adamheckle0-cmyk/apex-seo-plugin
 *
 * == Changelog ==
 *
 * = 2.5.1 =
 * - Cookie consent: full-screen blocking modal overlay — users must accept/reject before accessing the site
 * - Cookie consent: Google Fonts selector for banner typography
 * - Cookie consent: improved modal styling, centred layout, scroll lock
 * - Auto-updates via GitHub Releases (WordPress 5.8+ Update URI pattern)
 *
 * = 2.4.1 =
 * - Fix: Renamed reserved keyword NAMESPACE constant to API_NAMESPACE (fixes fatal error on activation)
 *
 * = 2.4.0 =
 * - Google Analytics: enter a GA4 Measurement ID in Settings > Apex SEO to auto-inject gtag.js
 * - GA respects cookie consent — scripts are blocked until analytics consent when the banner is active
 *
 * = 2.3.0 =
 * - Added UK GDPR/PECR-compliant cookie consent module
 * - Cookie banner with Accept All, Reject All (equal prominence), and granular preferences
 * - Script blocking until consent is given (server-side + client-side MutationObserver)
 * - Consent logging to database with configurable retention (18+ months)
 * - [eca_cookie_policy] shortcode for cookie inventory disclosure
 * - REST endpoint POST /eca/v1/consent for consent recording
 * - Admin settings page under Settings > Apex SEO Cookie Consent
 * - Module disabled by default — enable in admin to show banner
 *
 * = 2.2.0 =
 * - Version bump (no functional changes from 2.1.0)
 *
 * = 2.1.0 =
 * - Added `parent` parameter to POST /pages for creating child pages (WordPress page hierarchy)
 * - Added body_class filter: pages with `_local_page_class` post meta get that class on the body tag
 *
 * = 2.0.0 =
 * - Added /eca/v1/media endpoint for uploading images via URL (media_sideload_image)
 * - Added post_meta support in update_page — allows setting arbitrary meta (e.g. Yoast SEO fields)
 * - Set _wp_attachment_image_alt on uploaded media for keyword-rich image alt text
 * - Added content param in update_page to populate post_content (required for Yoast text analysis)
 *
 * = 1.0.0 =
 * - Initial release
 * - Elementor page CRUD (create, read, update, delete)
 * - Health check endpoint (/eca/v1/health)
 * - Template listing and application
 * - Elementor cache flush on update
 * - API key authentication
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'ECA_VERSION',     '2.5.1' );
define( 'ECA_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'ECA_PLUGIN_FILE', __FILE__ );

require_once ECA_PLUGIN_DIR . 'includes/class-eca-auth.php';
require_once ECA_PLUGIN_DIR . 'includes/class-eca-elementor.php';
require_once ECA_PLUGIN_DIR . 'includes/class-eca-rest-controller.php';
require_once ECA_PLUGIN_DIR . 'includes/class-eca-cookie-consent.php';
require_once ECA_PLUGIN_DIR . 'includes/class-eca-google-analytics.php';
if ( ! class_exists( 'ECA_Updater' ) ) { require_once ECA_PLUGIN_DIR . 'includes/class-eca-updater.php'; }

/**
 * Bootstrap the plugin after all plugins have loaded.
 */
add_action( 'plugins_loaded', function () {
    if ( ! did_action( 'elementor/loaded' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-warning"><p><strong>Apex SEO:</strong> Elementor plugin is not active. Please activate Elementor for full functionality.</p></div>';
        } );
    }

    ECA_Auth::init();
    ECA_Updater::init();
    ECA_REST_Controller::init();
    ECA_Cookie_Consent::init();
    ECA_Google_Analytics::init();
} );

// Cookie consent module activation/deactivation hooks
register_activation_hook( ECA_PLUGIN_FILE, [ 'ECA_Cookie_Consent', 'on_activation' ] );
register_deactivation_hook( ECA_PLUGIN_FILE, [ 'ECA_Cookie_Consent', 'on_deactivation' ] );

/**
 * Register _elementor_data and related meta fields so they are
 * readable and writable through the standard WP REST API.
 */
add_action( 'init', function () {
    $meta_fields = [
        '_elementor_data'          => 'string',
        '_elementor_edit_mode'     => 'string',
        '_elementor_template_type' => 'string',
        '_elementor_version'       => 'string',
        '_elementor_page_settings' => 'string',
    ];

    $post_types = [ 'page', 'post', 'elementor_library' ];

    foreach ( $post_types as $post_type ) {
        foreach ( $meta_fields as $key => $type ) {
            register_post_meta( $post_type, $key, [
                'type'          => $type,
                'single'        => true,
                'show_in_rest'  => true,
                'auth_callback' => function () {
                    return current_user_can( 'edit_posts' );
                },
            ] );
        }
    }
} );

/**
 * Add custom body class from _local_page_class post meta.
 * Allows external apps to tag pages with a CSS class for theme styling.
 */
add_filter( 'body_class', function ( $classes ) {
    if ( is_singular() ) {
        $custom_class = get_post_meta( get_the_ID(), '_local_page_class', true );
        if ( $custom_class ) {
            $classes[] = sanitize_html_class( $custom_class );
        }
    }
    return $classes;
} );
