<?php
/**
 * Google Analytics auto-injection module.
 *
 * Reads the GA4 Measurement ID stored in wp_options and outputs
 * the gtag.js snippet in wp_head. When the cookie consent module
 * is active the scripts are tagged as blocked (analytics category)
 * so they only fire after the visitor gives analytics consent.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ECA_Google_Analytics {

    const OPTION_KEY = 'eca_ga_measurement_id';

    public static function init() {
        add_action( 'wp_head', [ __CLASS__, 'inject_script' ], 1 );
    }

    /**
     * Output the GA4 gtag.js snippet.
     * Blocked by the cookie consent module when that module is enabled.
     */
    public static function inject_script() {
        $ga_id = get_option( self::OPTION_KEY, '' );

        if ( empty( $ga_id ) || ! preg_match( '/^G-[A-Z0-9]+$/i', $ga_id ) ) {
            return;
        }

        $consent_enabled = ! empty( get_option( 'eca_cookie_settings', [] )['enabled'] );
        $block_attr      = $consent_enabled
            ? ' type="text/eca-blocked" data-eca-category="analytics"'
            : '';

        $ga_id_esc = esc_attr( $ga_id );
        $ga_id_js  = esc_js( $ga_id );

        echo "\n<!-- Apex SEO: Google Analytics -->\n";
        // phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript
        echo "<script{$block_attr} async src=\"https://www.googletagmanager.com/gtag/js?id={$ga_id_esc}\"></script>\n";
        echo "<script{$block_attr}>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','{$ga_id_js}');</script>\n";
        // phpcs:enable
    }
}
