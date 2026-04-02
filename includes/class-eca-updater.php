<?php
/**
 * ECA_Updater
 *
 * Provides automatic updates from a public GitHub Release using the
 * WordPress 5.8+ Update URI / update_plugins_{hostname} pattern.
 *
 * How it works:
 *   1. The plugin header contains:  Update URI: https://github.com/adamheckle0-cmyk/apex-seo-plugin
 *   2. WordPress fires the filter   update_plugins_github.com  during its periodic update check.
 *   3. This class hits the GitHub Releases API, compares versions, and returns the update object.
 *   4. WordPress handles the download, extraction, and installation natively.
 *
 * GitHub release requirements:
 *   - Tag releases as  v2.4.0  (semver with leading "v").
 *   - Attach a zip named  apex-seo.zip  as a release asset.
 *   - Zip must contain the plugin folder at root:
 *       elementor-content-api/elementor-content-api.php
 *   - Release body is shown as changelog in the WordPress "View Details" popup.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ECA_Updater {

    /** GitHub owner and repo slug — must match the Update URI header. */
    const GITHUB_OWNER = 'adamheckle0-cmyk';
    const GITHUB_REPO  = 'apex-seo-plugin';

    /** Filename of the zip asset attached to every GitHub release. */
    const ZIP_NAME     = 'apex-seo.zip';

    /** Transient key for caching the GitHub API response. */
    const TRANSIENT    = 'eca_update_cache';

    /** WordPress plugin file slug (folder/main-file.php). */
    const PLUGIN_SLUG  = 'elementor-content-api/elementor-content-api.php';

    // -------------------------------------------------------------------------
    // Bootstrap
    // -------------------------------------------------------------------------

    public static function init() {
        $instance = new self();

        // WordPress 5.8+ update check filter (fires per Update URI hostname)
        add_filter( 'update_plugins_github.com',  [ $instance, 'check_for_update' ], 10, 4 );

        // Powers the "View Details" popup in WP Admin > Updates
        add_filter( 'plugins_api',                [ $instance, 'plugins_api_handler' ], 10, 3 );

        // Rename extracted folder to match plugin slug before WordPress copies it
        add_filter( 'upgrader_source_selection',  [ $instance, 'fix_source_dir' ], 10, 4 );

        // Clear cache after any plugin update completes
        add_action( 'upgrader_process_complete',  [ $instance, 'clear_cache' ], 10, 2 );

        // Clear cache when admin clicks "Check Again" on the Updates screen
        add_action( 'load-update-core.php',        [ $instance, 'maybe_clear_cache_on_check_again' ] );
    }

    // -------------------------------------------------------------------------
    // GitHub API
    // -------------------------------------------------------------------------

    /**
     * Fetch the latest release from GitHub, with transient caching.
     *
     * Successes are cached for 12 hours.
     * Failures (network errors, non-200 responses) are cached for 5 minutes
     * to avoid hammering the API after a transient outage or rate-limit.
     *
     * @return stdClass|WP_Error  Release object on success, WP_Error on failure.
     */
    private function fetch_release_data() {
        $cached = get_transient( self::TRANSIENT );
        if ( false !== $cached ) {
            return $cached;
        }

        $url  = sprintf(
            'https://api.github.com/repos/%s/%s/releases/latest',
            self::GITHUB_OWNER,
            self::GITHUB_REPO
        );

        $response = wp_remote_get( $url, [
            'timeout'    => 10,
            'user-agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url(),
            'headers'    => [ 'Accept' => 'application/vnd.github+json' ],
        ] );

        if ( is_wp_error( $response ) ) {
            set_transient( self::TRANSIENT, $response, 5 * MINUTE_IN_SECONDS );
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( 200 !== $code ) {
            $error = new WP_Error(
                'eca_github_api_error',
                sprintf( 'GitHub API returned HTTP %d', $code )
            );
            set_transient( self::TRANSIENT, $error, 5 * MINUTE_IN_SECONDS );
            return $error;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ) );
        if ( empty( $body ) || ! isset( $body->tag_name ) ) {
            $error = new WP_Error( 'eca_github_bad_response', 'Unexpected GitHub API response.' );
            set_transient( self::TRANSIENT, $error, 5 * MINUTE_IN_SECONDS );
            return $error;
        }

        set_transient( self::TRANSIENT, $body, 12 * HOUR_IN_SECONDS );
        return $body;
    }

    /**
     * Find the download URL for the named release asset.
     * Falls back to the auto-generated zipball if the asset is not attached.
     *
     * @param  stdClass $release
     * @return string|null
     */
    private function find_asset_url( stdClass $release ) {
        if ( ! empty( $release->assets ) && is_array( $release->assets ) ) {
            foreach ( $release->assets as $asset ) {
                if ( isset( $asset->name ) && $asset->name === self::ZIP_NAME ) {
                    return $asset->browser_download_url;
                }
            }
        }

        // Fallback: auto-generated source zip (triggers folder rename in fix_source_dir)
        return $release->zipball_url ?? null;
    }

    // -------------------------------------------------------------------------
    // WordPress update filters
    // -------------------------------------------------------------------------

    /**
     * Called by WordPress during its update check (via update_plugins_github.com).
     * Returns an update object if a newer version is available, otherwise $update unchanged.
     *
     * @param  array|false $update      Existing update data (false if none).
     * @param  array       $plugin_data Plugin file headers.
     * @param  string      $plugin_file Plugin slug (folder/file.php).
     * @param  array       $locales     Requested locale codes.
     * @return stdClass|false
     */
    public function check_for_update( $update, array $plugin_data, string $plugin_file, $locales ) {
        if ( self::PLUGIN_SLUG !== $plugin_file ) {
            return $update;
        }

        $release = $this->fetch_release_data();
        if ( is_wp_error( $release ) ) {
            return $update;
        }

        // Tags are "v2.4.0" — strip the leading "v" before comparing
        $remote_version = ltrim( $release->tag_name, 'v' );

        if ( ! version_compare( $remote_version, ECA_VERSION, '>' ) ) {
            return $update;
        }

        $download_url = $this->find_asset_url( $release );
        if ( ! $download_url ) {
            return $update;
        }

        $obj                = new stdClass();
        $obj->slug          = 'elementor-content-api';
        $obj->plugin        = self::PLUGIN_SLUG;
        $obj->new_version   = $remote_version;
        $obj->url           = $release->html_url;
        $obj->package       = $download_url;
        $obj->icons         = [];
        $obj->banners       = [];
        $obj->banners_rtl   = [];
        $obj->tested        = get_bloginfo( 'version' );
        $obj->requires_php  = '7.4';
        $obj->compatibility = new stdClass();

        return $obj;
    }

    /**
     * Supplies plugin info for the "View Details" popup in the Updates screen.
     *
     * @param  false|object|array $result  Default: false.
     * @param  string             $action  Requested info type.
     * @param  stdClass           $args    Request arguments (slug, etc.).
     * @return false|stdClass
     */
    public function plugins_api_handler( $result, $action, $args ) {
        if ( 'plugin_information' !== $action ) {
            return $result;
        }
        if ( ! isset( $args->slug ) || 'elementor-content-api' !== $args->slug ) {
            return $result;
        }

        $release = $this->fetch_release_data();
        if ( is_wp_error( $release ) ) {
            return $result;
        }

        $remote_version = ltrim( $release->tag_name, 'v' );
        $changelog_html = $this->markdown_to_basic_html( $release->body ?? '' );

        $info                = new stdClass();
        $info->name          = 'Apex SEO';
        $info->slug          = 'elementor-content-api';
        $info->version       = $remote_version;
        $info->author        = '<a href="https://github.com/' . esc_attr( self::GITHUB_OWNER ) . '">Your Name</a>';
        $info->homepage      = 'https://github.com/' . self::GITHUB_OWNER . '/' . self::GITHUB_REPO;
        $info->requires      = '5.8';
        $info->tested        = get_bloginfo( 'version' );
        $info->requires_php  = '7.4';
        $info->last_updated  = $release->published_at ?? '';
        $info->sections      = [
            'description' => 'Exposes Elementor page data via the WordPress REST API for external apps. Supports reading, updating, and creating Elementor pages programmatically with cache management, plus a UK GDPR/PECR-compliant cookie consent module.',
            'changelog'   => $changelog_html,
        ];
        $info->download_link = $this->find_asset_url( $release );

        return $info;
    }

    /**
     * Renames the extracted plugin folder to match the plugin slug.
     *
     * GitHub zips extract as "owner-repo-{sha}/" or "repo-tag/".
     * WordPress requires the folder to be "elementor-content-api/".
     *
     * @param  string      $source         Path to the extracted source folder.
     * @param  string      $remote_source  Path to the temp working directory.
     * @param  WP_Upgrader $upgrader       Upgrader instance.
     * @param  array       $hook_extra     Extra data (includes 'plugin' key).
     * @return string|WP_Error
     */
    public function fix_source_dir( $source, $remote_source, $upgrader, $hook_extra ) {
        if ( ! isset( $hook_extra['plugin'] ) || self::PLUGIN_SLUG !== $hook_extra['plugin'] ) {
            return $source;
        }

        global $wp_filesystem;

        $correct_dir = trailingslashit( $remote_source ) . 'elementor-content-api/';

        if ( $source === $correct_dir ) {
            return $source;
        }

        if ( ! $wp_filesystem->is_dir( $source ) ) {
            return $source;
        }

        if ( $wp_filesystem->move( $source, $correct_dir, true ) ) {
            return $correct_dir;
        }

        return new WP_Error(
            'eca_rename_failed',
            'Could not rename plugin folder during update. Please rename manually.'
        );
    }

    // -------------------------------------------------------------------------
    // Cache management
    // -------------------------------------------------------------------------

    /**
     * Clear the update cache after any plugin upgrade completes.
     *
     * @param  WP_Upgrader $upgrader
     * @param  array       $hook_extra
     */
    public function clear_cache( $upgrader, array $hook_extra ) {
        if (
            isset( $hook_extra['action'], $hook_extra['type'] ) &&
            'update' === $hook_extra['action'] &&
            'plugin' === $hook_extra['type']
        ) {
            delete_transient( self::TRANSIENT );
        }
    }

    /**
     * Clear the update cache when admin clicks "Check Again" on the Updates screen.
     * WordPress appends ?force-check=1 to the URL in that case.
     */
    public function maybe_clear_cache_on_check_again() {
        if ( isset( $_GET['force-check'] ) && '1' === $_GET['force-check'] ) {
            delete_transient( self::TRANSIENT );
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Convert Markdown to minimal HTML for the changelog popup.
     * Handles headings (##, ###), bold (**), and unordered lists (-).
     *
     * @param  string $md  Markdown text.
     * @return string      Safe HTML string.
     */
    private function markdown_to_basic_html( string $md ): string {
        $html = esc_html( $md );
        $html = preg_replace( '/^### (.+)$/m',     '<h4>$1</h4>',          $html );
        $html = preg_replace( '/^## (.+)$/m',      '<h3>$1</h3>',          $html );
        $html = preg_replace( '/^# (.+)$/m',       '<h2>$1</h2>',          $html );
        $html = preg_replace( '/\*\*(.+?)\*\*/',   '<strong>$1</strong>',  $html );
        $html = preg_replace( '/^- (.+)$/m',       '<li>$1</li>',          $html );
        $html = preg_replace( '/(<li>(?:.|\n)*?<\/li>)+/', '<ul>$0</ul>', $html );
        return nl2br( $html );
    }
}
