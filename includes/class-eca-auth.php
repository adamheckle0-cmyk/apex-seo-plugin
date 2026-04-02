<?php
/**
 * ECA_Auth
 *
 * Manages API key generation, storage, and validation.
 * Keys are stored as a hashed list in wp_options.
 *
 * Usage from Next.js:
 *   Header: X-ECA-API-Key: <your-key>
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ECA_Auth {

    const OPTION_KEY = 'eca_api_keys';

    public static function init() {
        // Register settings page
        add_action( 'admin_menu', [ __CLASS__, 'add_admin_menu' ] );
        add_action( 'admin_post_eca_generate_key',   [ __CLASS__, 'handle_generate_key' ] );
        add_action( 'admin_post_eca_revoke_key',     [ __CLASS__, 'handle_revoke_key' ] );
        add_action( 'admin_post_eca_download_plugin', [ __CLASS__, 'handle_download_plugin' ] );
        add_action( 'admin_post_eca_save_ga_id',     [ __CLASS__, 'handle_save_ga_id' ] );
        add_action( 'admin_enqueue_scripts',         [ __CLASS__, 'enqueue_admin_styles' ] );
    }

    // -------------------------------------------------------------------------
    // Key management
    // -------------------------------------------------------------------------

    /**
     * Validate an incoming API key.
     *
     * @param  string $raw_key  The plain-text key from the request header.
     * @return bool
     */
    public static function validate_key( $raw_key ) {
        if ( empty( $raw_key ) ) {
            return false;
        }
        $keys = get_option( self::OPTION_KEY, [] );
        foreach ( $keys as $entry ) {
            if ( wp_check_password( $raw_key, $entry['hash'] ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Generate a new API key, store its hash, return the plain-text key once.
     *
     * @param  string $label  Human-readable label (e.g. "Next.js Production").
     * @return string         Plain-text key — shown only once.
     */
    public static function generate_key( $label = '' ) {
        $plain = 'eca_' . bin2hex( random_bytes( 24 ) );
        $hash  = wp_hash_password( $plain );
        $keys  = get_option( self::OPTION_KEY, [] );
        $keys[] = [
            'id'         => uniqid( 'key_', true ),
            'label'      => sanitize_text_field( $label ),
            'hash'       => $hash,
            'created_at' => current_time( 'mysql' ),
        ];
        update_option( self::OPTION_KEY, $keys );
        return $plain;
    }

    /**
     * Revoke a key by its ID.
     */
    public static function revoke_key( $key_id ) {
        $keys = get_option( self::OPTION_KEY, [] );
        $keys = array_filter( $keys, fn( $k ) => $k['id'] !== $key_id );
        update_option( self::OPTION_KEY, array_values( $keys ) );
    }

    /**
     * Return stored keys (without hashes) for display.
     */
    public static function get_keys_for_display() {
        $keys = get_option( self::OPTION_KEY, [] );
        return array_map( function ( $k ) {
            return [
                'id'         => $k['id'],
                'label'      => $k['label'],
                'created_at' => $k['created_at'],
            ];
        }, $keys );
    }

    // -------------------------------------------------------------------------
    // Admin UI
    // -------------------------------------------------------------------------

    public static function add_admin_menu() {
        add_options_page(
            'Apex SEO',
            'Apex SEO',
            'manage_options',
            'eca-settings',
            [ __CLASS__, 'render_settings_page' ]
        );
    }

    public static function enqueue_admin_styles( $hook ) {
        if ( $hook !== 'settings_page_eca-settings' ) {
            return;
        }
        // Inline styles — no extra file needed
        wp_add_inline_style( 'wp-admin', self::admin_css() );
    }

    public static function handle_generate_key() {
        if (
            ! current_user_can( 'manage_options' ) ||
            ! check_admin_referer( 'eca_generate_key' )
        ) {
            wp_die( 'Unauthorized', 403 );
        }
        $label = isset( $_POST['label'] ) ? sanitize_text_field( $_POST['label'] ) : 'API Key';
        $plain = self::generate_key( $label );
        set_transient( 'eca_new_key_' . get_current_user_id(), $plain, 60 );
        wp_redirect( add_query_arg( [ 'page' => 'eca-settings', 'new_key' => '1' ], admin_url( 'options-general.php' ) ) );
        exit;
    }

    public static function handle_download_plugin() {
        if (
            ! current_user_can( 'manage_options' ) ||
            ! check_admin_referer( 'eca_download_plugin' )
        ) {
            wp_die( 'Unauthorized', 403 );
        }

        if ( ! class_exists( 'ZipArchive' ) ) {
            wp_die( 'ZipArchive PHP extension is required but not available on this server.' );
        }

        $plugin_dir  = ECA_PLUGIN_DIR;
        $plugin_name = 'apex-seo';
        $zip_file    = sys_get_temp_dir() . '/' . $plugin_name . '-' . ECA_VERSION . '.zip';

        $zip = new ZipArchive();
        if ( $zip->open( $zip_file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
            wp_die( 'Could not create zip file.' );
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $plugin_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ( $files as $file ) {
            if ( ! $file->isFile() ) {
                continue;
            }
            $real_path     = $file->getRealPath();
            $relative_path = $plugin_name . '/' . substr( $real_path, strlen( $plugin_dir ) );
            $relative_path = str_replace( '\\', '/', $relative_path );
            $zip->addFile( $real_path, $relative_path );
        }

        $zip->close();

        header( 'Content-Type: application/zip' );
        header( 'Content-Disposition: attachment; filename="' . $plugin_name . '-' . ECA_VERSION . '.zip"' );
        header( 'Content-Length: ' . filesize( $zip_file ) );
        header( 'Pragma: no-cache' );
        readfile( $zip_file );
        unlink( $zip_file );
        exit;
    }

    public static function handle_revoke_key() {
        if (
            ! current_user_can( 'manage_options' ) ||
            ! check_admin_referer( 'eca_revoke_key' )
        ) {
            wp_die( 'Unauthorized', 403 );
        }
        $key_id = isset( $_POST['key_id'] ) ? sanitize_text_field( $_POST['key_id'] ) : '';
        self::revoke_key( $key_id );
        wp_redirect( add_query_arg( [ 'page' => 'eca-settings', 'revoked' => '1' ], admin_url( 'options-general.php' ) ) );
        exit;
    }

    public static function render_settings_page() {
        $new_key = null;
        if ( isset( $_GET['new_key'] ) ) {
            $new_key = get_transient( 'eca_new_key_' . get_current_user_id() );
            delete_transient( 'eca_new_key_' . get_current_user_id() );
        }
        $keys    = self::get_keys_for_display();
        $site_url = get_site_url();
        ?>
        <div class="wrap eca-wrap">
            <h1>🔌 Apex SEO</h1>
            <p class="eca-subtitle">Connect your Next.js app (or any external service) to Elementor pages via REST API.</p>

            <?php if ( isset( $_GET['revoked'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p>API key revoked successfully.</p></div>
            <?php endif; ?>

            <?php if ( $new_key ) : ?>
                <div class="eca-new-key-banner">
                    <h3>⚠️ Copy your new API key — it won't be shown again</h3>
                    <code id="eca-new-key"><?php echo esc_html( $new_key ); ?></code>
                    <button class="button button-secondary" onclick="navigator.clipboard.writeText('<?php echo esc_js( $new_key ); ?>'); this.textContent='Copied!'">Copy</button>
                    <p>Add this to your Next.js <code>.env</code>:<br><code>ECA_API_KEY=<?php echo esc_html( $new_key ); ?></code></p>
                </div>
            <?php endif; ?>

            <div class="eca-grid">

                <!-- Generate Key -->
                <div class="eca-card">
                    <h2>Generate New API Key</h2>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'eca_generate_key' ); ?>
                        <input type="hidden" name="action" value="eca_generate_key">
                        <label for="eca-label">Key Label</label>
                        <input type="text" id="eca-label" name="label" placeholder="e.g. Next.js Production" class="regular-text">
                        <button type="submit" class="button button-primary">Generate Key</button>
                    </form>
                </div>

                <!-- Active Keys -->
                <div class="eca-card">
                    <h2>Active API Keys</h2>
                    <?php if ( empty( $keys ) ) : ?>
                        <p class="eca-empty">No API keys yet. Generate one to get started.</p>
                    <?php else : ?>
                        <table class="widefat striped">
                            <thead><tr><th>Label</th><th>Created</th><th>Action</th></tr></thead>
                            <tbody>
                            <?php foreach ( $keys as $key ) : ?>
                                <tr>
                                    <td><?php echo esc_html( $key['label'] ); ?></td>
                                    <td><?php echo esc_html( $key['created_at'] ); ?></td>
                                    <td>
                                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
                                            <?php wp_nonce_field( 'eca_revoke_key' ); ?>
                                            <input type="hidden" name="action" value="eca_revoke_key">
                                            <input type="hidden" name="key_id" value="<?php echo esc_attr( $key['id'] ); ?>">
                                            <button type="submit" class="button button-link-delete" onclick="return confirm('Revoke this key?')">Revoke</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

            </div><!-- .eca-grid -->

            <!-- Google Analytics -->
            <?php
            $ga_id            = get_option( 'eca_ga_measurement_id', '' );
            $consent_settings = get_option( 'eca_cookie_settings', [] );
            $consent_active   = ! empty( $consent_settings['enabled'] );
            ?>
            <div class="eca-card eca-full-width" style="margin-bottom: 20px;">
                <h2>Google Analytics</h2>
                <p>Enter your GA4 Measurement ID to automatically inject the tracking script on this site.</p>

                <?php if ( isset( $_GET['ga_saved'] ) ) : ?>
                    <div class="notice notice-success inline" style="margin: 0 0 12px;"><p><?php echo esc_html( $ga_id ? 'Google Analytics ID saved.' : 'Google Analytics tracking removed.' ); ?></p></div>
                <?php endif; ?>

                <?php if ( $consent_active ) : ?>
                    <p style="background:#f0f6fc;border-left:3px solid #72aee6;padding:8px 12px;margin-bottom:12px;font-size:13px;">
                        <strong>Cookie consent is active.</strong> GA will only fire after the visitor accepts the analytics category in the consent banner.
                    </p>
                <?php endif; ?>

                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <?php wp_nonce_field( 'eca_save_ga_id' ); ?>
                    <input type="hidden" name="action" value="eca_save_ga_id">
                    <label for="eca-ga-id">Measurement ID</label>
                    <input type="text" id="eca-ga-id" name="ga_id" value="<?php echo esc_attr( $ga_id ); ?>" placeholder="G-XXXXXXXXXX" class="regular-text">
                    <button type="submit" class="button button-primary" style="margin-top:8px;">Save</button>
                </form>
            </div>

            <!-- Plugin Updates -->
            <div class="eca-card eca-full-width eca-updates-card">
                <h2>Plugin Updates</h2>
                <p>
                    Current version: <strong>v<?php echo esc_html( ECA_VERSION ); ?></strong>
                    &nbsp;&mdash;&nbsp;
                    <a href="<?php echo esc_url( admin_url( 'update-core.php?force-check=1' ) ); ?>">Check for Updates</a>
                </p>
                <p class="description">Updates are delivered automatically from GitHub. When a new version is released the update badge will appear in <strong>WP Admin &rarr; Dashboard &rarr; Updates</strong> — no manual re-upload needed.</p>
            </div>

            <!-- Download Plugin -->
            <div class="eca-card eca-full-width eca-download-card">
                <h2>Download Plugin</h2>
                <p>Download the latest version of the Apex SEO plugin (<strong>v<?php echo esc_html( ECA_VERSION ); ?></strong>) to install on another WordPress site.</p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <?php wp_nonce_field( 'eca_download_plugin' ); ?>
                    <input type="hidden" name="action" value="eca_download_plugin">
                    <button type="submit" class="button button-primary eca-download-btn">&#8595; Download apex-seo-<?php echo esc_html( ECA_VERSION ); ?>.zip</button>
                </form>
            </div>

            <!-- API Reference -->
            <div class="eca-card eca-full-width">
                <h2>API Reference</h2>
                <p>Base URL: <code><?php echo esc_html( $site_url ); ?>/wp-json/eca/v1</code></p>
                <p>All requests require the header: <code>X-ECA-API-Key: &lt;your-key&gt;</code></p>

                <table class="widefat striped eca-api-table">
                    <thead>
                        <tr><th>Method</th><th>Endpoint</th><th>Description</th></tr>
                    </thead>
                    <tbody>
                        <tr><td><span class="eca-method get">GET</span></td><td><code>/pages</code></td><td>List all Elementor-enabled pages</td></tr>
                        <tr><td><span class="eca-method get">GET</span></td><td><code>/pages/{id}</code></td><td>Get a page with full Elementor JSON</td></tr>
                        <tr><td><span class="eca-method post">POST</span></td><td><code>/pages</code></td><td>Create a new Elementor page</td></tr>
                        <tr><td><span class="eca-method put">PUT</span></td><td><code>/pages/{id}</code></td><td>Update page content / Elementor data</td></tr>
                        <tr><td><span class="eca-method post">POST</span></td><td><code>/pages/{id}/flush-cache</code></td><td>Clear Elementor CSS cache for a page</td></tr>
                        <tr><td><span class="eca-method get">GET</span></td><td><code>/templates</code></td><td>List saved Elementor templates</td></tr>
                        <tr><td><span class="eca-method get">GET</span></td><td><code>/templates/{id}</code></td><td>Get a template's Elementor JSON</td></tr>
                        <tr><td><span class="eca-method post">POST</span></td><td><code>/pages/{id}/inject</code></td><td>Inject content into specific widget(s) by type or ID</td></tr>
                    </tbody>
                </table>
            </div>

        </div><!-- .eca-wrap -->
        <?php
    }

    public static function handle_save_ga_id() {
        if (
            ! current_user_can( 'manage_options' ) ||
            ! check_admin_referer( 'eca_save_ga_id' )
        ) {
            wp_die( 'Unauthorized', 403 );
        }
        $ga_id = isset( $_POST['ga_id'] ) ? sanitize_text_field( $_POST['ga_id'] ) : '';
        if ( ! empty( $ga_id ) && ! preg_match( '/^G-[A-Z0-9]+$/i', $ga_id ) ) {
            wp_die( 'Invalid GA4 Measurement ID. Expected format: G-XXXXXXXXXX', 400 );
        }
        update_option( 'eca_ga_measurement_id', $ga_id );
        wp_redirect( add_query_arg( [ 'page' => 'eca-settings', 'ga_saved' => '1' ], admin_url( 'options-general.php' ) ) );
        exit;
    }

    private static function admin_css() {
        return '
        .eca-wrap { max-width: 1100px; }
        .eca-subtitle { color: #666; font-size: 14px; margin-top: -8px; margin-bottom: 20px; }
        .eca-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px; }
        .eca-card { background: #fff; border: 1px solid #ccd0d4; border-radius: 4px; padding: 20px; }
        .eca-card h2 { margin-top: 0; font-size: 16px; }
        .eca-card label { display: block; font-weight: 600; margin-bottom: 6px; }
        .eca-card input.regular-text { width: 100%; margin-bottom: 10px; }
        .eca-full-width { grid-column: 1 / -1; }
        .eca-new-key-banner { background: #fff8e1; border-left: 4px solid #ffb900; padding: 16px 20px; margin-bottom: 20px; border-radius: 2px; }
        .eca-new-key-banner code { display: block; font-size: 14px; background: #f0f0f0; padding: 10px; margin: 10px 0; word-break: break-all; }
        .eca-empty { color: #888; font-style: italic; }
        .eca-method { display: inline-block; padding: 2px 8px; border-radius: 3px; font-size: 11px; font-weight: 700; font-family: monospace; }
        .eca-method.get  { background: #d1fae5; color: #065f46; }
        .eca-method.post { background: #dbeafe; color: #1e40af; }
        .eca-method.put  { background: #fef3c7; color: #92400e; }
        .eca-api-table td { vertical-align: middle; }
        .eca-download-card { background: #f0f6fc; border-color: #b3d4f5; }
        .eca-download-btn { font-size: 14px !important; padding: 8px 20px !important; height: auto !important; }
        ';
    }
}
