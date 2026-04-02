<?php
/**
 * ECA_Cookie_Consent
 *
 * UK GDPR/PECR-compliant cookie consent module.
 * Provides a frontend banner with granular category controls,
 * script blocking until consent, consent logging, and a cookie
 * policy shortcode.
 *
 * Complies with:
 *  - UK GDPR (General Data Protection Regulation)
 *  - PECR (Privacy and Electronic Communications Regulations)
 *  - ICO guidance (equal prominence for Reject All)
 *  - Data Use and Access Act 2025
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ECA_Cookie_Consent {

    const OPTION_KEY     = 'eca_cookie_settings';
    const CONSENT_TABLE  = 'eca_consent_log';
    const DB_VERSION_KEY = 'eca_consent_db_version';
    const DB_VERSION     = '1.0';
    const COOKIE_NAME    = 'eca_cookie_consent';
    const CRON_HOOK      = 'eca_purge_consent_logs';

    // -------------------------------------------------------------------------
    // Initialisation
    // -------------------------------------------------------------------------

    public static function init() {
        // Admin
        add_action( 'admin_menu',            [ __CLASS__, 'add_admin_menu' ] );
        add_action( 'admin_init',            [ __CLASS__, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_admin_assets' ] );
        add_action( 'admin_post_eca_export_consent_csv', [ __CLASS__, 'handle_export_csv' ] );

        // REST endpoint for consent logging
        add_action( 'rest_api_init', [ __CLASS__, 'register_consent_endpoint' ] );

        // Shortcode
        add_shortcode( 'eca_cookie_policy', [ __CLASS__, 'render_cookie_policy' ] );

        // Frontend (only if enabled)
        $settings = self::get_settings();
        if ( ! empty( $settings['enabled'] ) && ! is_admin() ) {
            add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_frontend_assets' ] );
            add_action( 'wp_head',            [ __CLASS__, 'render_script_blocker' ], 1 );
            add_action( 'wp_head',            [ __CLASS__, 'render_css_variables' ], 2 );
            add_filter( 'script_loader_tag',  [ __CLASS__, 'maybe_block_script' ], 10, 3 );
            add_action( 'wp_footer',          [ __CLASS__, 'render_banner' ], 99 );
        }

        // DB check
        self::check_db_version();

        // Cron
        add_action( self::CRON_HOOK, [ __CLASS__, 'purge_old_logs' ] );
    }

    // -------------------------------------------------------------------------
    // Activation / Deactivation
    // -------------------------------------------------------------------------

    public static function on_activation() {
        self::create_consent_table();
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time(), 'daily', self::CRON_HOOK );
        }
    }

    public static function on_deactivation() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
    }

    // -------------------------------------------------------------------------
    // Database
    // -------------------------------------------------------------------------

    public static function check_db_version() {
        if ( get_option( self::DB_VERSION_KEY ) !== self::DB_VERSION ) {
            self::create_consent_table();
        }
    }

    public static function create_consent_table() {
        global $wpdb;
        $table   = $wpdb->prefix . self::CONSENT_TABLE;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id             BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            visitor_hash   VARCHAR(64) NOT NULL DEFAULT '',
            ip_hash        VARCHAR(64) NOT NULL DEFAULT '',
            consent_data   TEXT NOT NULL,
            policy_version VARCHAR(20) NOT NULL DEFAULT '',
            action         VARCHAR(20) NOT NULL DEFAULT '',
            user_agent     VARCHAR(255) DEFAULT '',
            created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_visitor_hash (visitor_hash),
            KEY idx_created_at (created_at),
            KEY idx_policy_version (policy_version)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
        update_option( self::DB_VERSION_KEY, self::DB_VERSION );
    }

    public static function log_consent( $data ) {
        global $wpdb;
        $settings = self::get_settings();
        if ( empty( $settings['log_consent'] ) ) {
            return;
        }

        $table = $wpdb->prefix . self::CONSENT_TABLE;
        $wpdb->insert( $table, [
            'visitor_hash'   => sanitize_text_field( $data['visitor_hash'] ?? '' ),
            'ip_hash'        => hash( 'sha256', ( $_SERVER['REMOTE_ADDR'] ?? '' ) . wp_salt( 'auth' ) ),
            'consent_data'   => wp_json_encode( $data['consent'] ?? [] ),
            'policy_version' => sanitize_text_field( $data['policy_version'] ?? '' ),
            'action'         => sanitize_text_field( $data['action'] ?? '' ),
            'user_agent'     => substr( sanitize_text_field( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 255 ),
            'created_at'     => current_time( 'mysql' ),
        ], [ '%s', '%s', '%s', '%s', '%s', '%s', '%s' ] );
    }

    public static function purge_old_logs() {
        global $wpdb;
        $settings  = self::get_settings();
        $months    = max( 18, intval( $settings['log_retention_months'] ?? 24 ) );
        $table     = $wpdb->prefix . self::CONSENT_TABLE;
        $threshold = gmdate( 'Y-m-d H:i:s', strtotime( "-{$months} months" ) );
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $threshold ) );
    }

    // -------------------------------------------------------------------------
    // REST Endpoint
    // -------------------------------------------------------------------------

    public static function register_consent_endpoint() {
        register_rest_route( 'eca/v1', '/consent', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'handle_consent_submission' ],
            'permission_callback' => '__return_true',
            'args'                => [
                'consent'        => [ 'type' => 'object', 'required' => true ],
                'action'         => [ 'type' => 'string', 'required' => true ],
                'policy_version' => [ 'type' => 'string', 'required' => true ],
                'visitor_hash'   => [ 'type' => 'string', 'required' => false ],
            ],
        ] );
    }

    public static function handle_consent_submission( \WP_REST_Request $request ) {
        // Rate limit: 10 requests per minute per IP
        $ip        = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $transient = 'eca_consent_rate_' . md5( $ip );
        $count     = (int) get_transient( $transient );
        if ( $count >= 10 ) {
            return new \WP_REST_Response( [ 'error' => 'Rate limit exceeded' ], 429 );
        }
        set_transient( $transient, $count + 1, 60 );

        self::log_consent( [
            'visitor_hash'   => $request->get_param( 'visitor_hash' ) ?? '',
            'consent'        => $request->get_param( 'consent' ),
            'policy_version' => $request->get_param( 'policy_version' ),
            'action'         => $request->get_param( 'action' ),
        ] );

        return new \WP_REST_Response( [ 'success' => true ], 200 );
    }

    // -------------------------------------------------------------------------
    // Settings helpers
    // -------------------------------------------------------------------------

    public static function get_default_settings() {
        return [
            // General
            'enabled'              => false,
            'policy_version'       => '1.0',
            'cookie_expiry_days'   => 365,
            'reprompt_days'        => 180,
            // Banner content
            'banner_title'         => 'We use cookies',
            'banner_message'       => 'We use cookies to improve your experience on our website. You can choose which categories of cookies to allow below. Essential cookies are always active as they are necessary for the website to function.',
            'privacy_policy_url'   => '',
            'accept_all_text'      => 'Accept All',
            'reject_all_text'      => 'Reject All',
            'save_prefs_text'      => 'Save Preferences',
            'manage_text'          => 'Cookie Settings',
            // Appearance
            'position'             => 'center-modal',
            'primary_color'        => '#2563eb',
            'secondary_color'      => '#4b5563',
            'bg_color'             => '#ffffff',
            'text_color'           => '#1f2937',
            'border_radius'        => 8,
            'z_index'              => 999999,
            'google_font'          => '',
            // Categories
            'categories'           => [
                [
                    'slug'        => 'essential',
                    'label'       => 'Essential Cookies',
                    'description' => 'These cookies are strictly necessary for the website to function. They enable core features like security, page navigation, and access to secure areas. The website cannot work properly without them.',
                    'required'    => true,
                ],
                [
                    'slug'        => 'functional',
                    'label'       => 'Functional Cookies',
                    'description' => 'These cookies allow the website to remember choices you make (such as your language or region) and provide enhanced, personalised features.',
                    'required'    => false,
                ],
                [
                    'slug'        => 'analytics',
                    'label'       => 'Analytics Cookies',
                    'description' => 'These cookies help us understand how visitors interact with our website by collecting and reporting information anonymously. This helps us improve the site.',
                    'required'    => false,
                ],
                [
                    'slug'        => 'marketing',
                    'label'       => 'Marketing Cookies',
                    'description' => 'These cookies are used to track visitors across websites. They are set to display ads that are relevant and engaging for the individual user.',
                    'required'    => false,
                ],
            ],
            // Scripts per category
            'category_scripts'     => [
                'functional' => [],
                'analytics'  => [],
                'marketing'  => [],
            ],
            // Cookie inventory (for policy shortcode)
            'cookie_inventory'     => [
                [
                    'cookie_name' => 'eca_cookie_consent',
                    'provider'    => 'This website',
                    'purpose'     => 'Stores your cookie consent preferences',
                    'category'    => 'essential',
                    'duration'    => '1 year',
                    'type'        => 'First-party',
                ],
            ],
            // Consent logging
            'log_consent'          => true,
            'log_retention_months' => 24,
        ];
    }

    public static function get_settings() {
        $saved    = get_option( self::OPTION_KEY, [] );
        $defaults = self::get_default_settings();
        return wp_parse_args( $saved, $defaults );
    }

    // -------------------------------------------------------------------------
    // Admin UI
    // -------------------------------------------------------------------------

    public static function add_admin_menu() {
        add_options_page(
            'Apex SEO Cookie Consent',
            'Apex SEO Cookie Consent',
            'manage_options',
            'eca-cookie-consent',
            [ __CLASS__, 'render_settings_page' ]
        );
    }

    public static function register_settings() {
        register_setting( 'eca_cookie_group', self::OPTION_KEY, [
            'sanitize_callback' => [ __CLASS__, 'sanitize_settings' ],
        ] );
    }

    public static function sanitize_settings( $input ) {
        $clean = [];

        // General
        $clean['enabled']              = ! empty( $input['enabled'] );
        $clean['policy_version']       = sanitize_text_field( $input['policy_version'] ?? '1.0' );
        $clean['cookie_expiry_days']   = max( 1, intval( $input['cookie_expiry_days'] ?? 365 ) );
        $clean['reprompt_days']        = max( 1, intval( $input['reprompt_days'] ?? 180 ) );

        // Banner content
        $clean['banner_title']         = sanitize_text_field( $input['banner_title'] ?? '' );
        $clean['banner_message']       = wp_kses_post( $input['banner_message'] ?? '' );
        $clean['privacy_policy_url']   = esc_url_raw( $input['privacy_policy_url'] ?? '' );
        $clean['accept_all_text']      = sanitize_text_field( $input['accept_all_text'] ?? 'Accept All' );
        $clean['reject_all_text']      = sanitize_text_field( $input['reject_all_text'] ?? 'Reject All' );
        $clean['save_prefs_text']      = sanitize_text_field( $input['save_prefs_text'] ?? 'Save Preferences' );
        $clean['manage_text']          = sanitize_text_field( $input['manage_text'] ?? 'Cookie Settings' );

        // Appearance
        $clean['position']             = 'center-modal'; // always modal — field kept for back-compat
        $clean['primary_color']        = sanitize_hex_color( $input['primary_color'] ?? '#2563eb' ) ?: '#2563eb';
        $clean['secondary_color']      = sanitize_hex_color( $input['secondary_color'] ?? '#4b5563' ) ?: '#4b5563';
        $clean['bg_color']             = sanitize_hex_color( $input['bg_color'] ?? '#ffffff' ) ?: '#ffffff';
        $clean['text_color']           = sanitize_hex_color( $input['text_color'] ?? '#1f2937' ) ?: '#1f2937';
        $clean['border_radius']        = max( 0, intval( $input['border_radius'] ?? 8 ) );
        $clean['z_index']              = max( 1, intval( $input['z_index'] ?? 999999 ) );
        // Google Font: only allow letters, digits, spaces, + (for font weights), and colon
        $raw_font                      = sanitize_text_field( $input['google_font'] ?? '' );
        $clean['google_font']          = preg_match( '/^[A-Za-z0-9 +:]+$/', $raw_font ) ? $raw_font : '';

        // Categories
        $clean['categories'] = [];
        if ( ! empty( $input['categories'] ) && is_array( $input['categories'] ) ) {
            foreach ( $input['categories'] as $cat ) {
                $clean['categories'][] = [
                    'slug'        => sanitize_key( $cat['slug'] ?? '' ),
                    'label'       => sanitize_text_field( $cat['label'] ?? '' ),
                    'description' => wp_kses_post( $cat['description'] ?? '' ),
                    'required'    => ! empty( $cat['required'] ),
                ];
            }
        }
        // Ensure essential always exists
        $slugs = array_column( $clean['categories'], 'slug' );
        if ( ! in_array( 'essential', $slugs, true ) ) {
            array_unshift( $clean['categories'], self::get_default_settings()['categories'][0] );
        }

        // Scripts per category
        $clean['category_scripts'] = [];
        if ( ! empty( $input['category_scripts'] ) && is_array( $input['category_scripts'] ) ) {
            foreach ( $input['category_scripts'] as $cat_slug => $scripts ) {
                $cat_slug = sanitize_key( $cat_slug );
                $clean['category_scripts'][ $cat_slug ] = [];
                if ( is_array( $scripts ) ) {
                    foreach ( $scripts as $script ) {
                        $clean['category_scripts'][ $cat_slug ][] = [
                            'name'           => sanitize_text_field( $script['name'] ?? '' ),
                            'src_pattern'    => sanitize_text_field( $script['src_pattern'] ?? '' ),
                            'inline_snippet' => $script['inline_snippet'] ?? '',
                        ];
                    }
                }
            }
        }

        // Cookie inventory
        $clean['cookie_inventory'] = [];
        if ( ! empty( $input['cookie_inventory'] ) && is_array( $input['cookie_inventory'] ) ) {
            foreach ( $input['cookie_inventory'] as $cookie ) {
                $clean['cookie_inventory'][] = [
                    'cookie_name' => sanitize_text_field( $cookie['cookie_name'] ?? '' ),
                    'provider'    => sanitize_text_field( $cookie['provider'] ?? '' ),
                    'purpose'     => sanitize_text_field( $cookie['purpose'] ?? '' ),
                    'category'    => sanitize_key( $cookie['category'] ?? 'essential' ),
                    'duration'    => sanitize_text_field( $cookie['duration'] ?? '' ),
                    'type'        => in_array( $cookie['type'] ?? '', [ 'First-party', 'Third-party' ], true )
                                     ? $cookie['type'] : 'First-party',
                ];
            }
        }

        // Consent logging
        $clean['log_consent']          = ! empty( $input['log_consent'] );
        $clean['log_retention_months'] = max( 18, intval( $input['log_retention_months'] ?? 24 ) );

        return $clean;
    }

    public static function enqueue_admin_assets( $hook ) {
        if ( $hook !== 'settings_page_eca-cookie-consent' ) {
            return;
        }
        wp_enqueue_style( 'wp-color-picker' );
        wp_enqueue_script( 'wp-color-picker' );

        wp_enqueue_style(
            'eca-cookie-admin',
            plugins_url( 'assets/cookie-consent/eca-cookie-admin.css', ECA_PLUGIN_FILE ),
            [],
            ECA_VERSION
        );
        wp_enqueue_script(
            'eca-cookie-admin',
            plugins_url( 'assets/cookie-consent/eca-cookie-admin.js', ECA_PLUGIN_FILE ),
            [ 'jquery', 'wp-color-picker' ],
            ECA_VERSION,
            true
        );
    }

    public static function render_settings_page() {
        $settings   = self::get_settings();
        $categories = $settings['categories'];
        ?>
        <div class="wrap eca-cc-wrap">
            <h1>Apex SEO Cookie Consent</h1>
            <p class="description">UK GDPR / PECR-compliant cookie consent banner for your website.</p>

            <?php if ( isset( $_GET['settings-updated'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields( 'eca_cookie_group' ); ?>

                <!-- General -->
                <div class="eca-cc-card">
                    <h2>General</h2>
                    <table class="form-table">
                        <tr>
                            <th><label for="eca-enabled">Enable Cookie Banner</label></th>
                            <td>
                                <label>
                                    <input type="checkbox" id="eca-enabled" name="<?php echo self::OPTION_KEY; ?>[enabled]" value="1" <?php checked( $settings['enabled'] ); ?>>
                                    Show cookie consent banner on the frontend
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="eca-policy-version">Policy Version</label></th>
                            <td>
                                <input type="text" id="eca-policy-version" name="<?php echo self::OPTION_KEY; ?>[policy_version]" value="<?php echo esc_attr( $settings['policy_version'] ); ?>" class="small-text">
                                <p class="description">Incrementing this will re-prompt all visitors for consent.</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="eca-expiry">Cookie Expiry (days)</label></th>
                            <td>
                                <input type="number" id="eca-expiry" name="<?php echo self::OPTION_KEY; ?>[cookie_expiry_days]" value="<?php echo esc_attr( $settings['cookie_expiry_days'] ); ?>" class="small-text" min="1">
                            </td>
                        </tr>
                        <tr>
                            <th><label for="eca-reprompt">Re-prompt After (days)</label></th>
                            <td>
                                <input type="number" id="eca-reprompt" name="<?php echo self::OPTION_KEY; ?>[reprompt_days]" value="<?php echo esc_attr( $settings['reprompt_days'] ); ?>" class="small-text" min="1">
                                <p class="description">Show the banner again after this many days, even if consent was given.</p>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Banner Content -->
                <div class="eca-cc-card">
                    <h2>Banner Content</h2>
                    <table class="form-table">
                        <tr>
                            <th><label for="eca-title">Title</label></th>
                            <td><input type="text" id="eca-title" name="<?php echo self::OPTION_KEY; ?>[banner_title]" value="<?php echo esc_attr( $settings['banner_title'] ); ?>" class="regular-text"></td>
                        </tr>
                        <tr>
                            <th><label for="eca-message">Message</label></th>
                            <td><textarea id="eca-message" name="<?php echo self::OPTION_KEY; ?>[banner_message]" rows="3" class="large-text"><?php echo esc_textarea( $settings['banner_message'] ); ?></textarea></td>
                        </tr>
                        <tr>
                            <th><label for="eca-policy-url">Privacy Policy URL</label></th>
                            <td><input type="url" id="eca-policy-url" name="<?php echo self::OPTION_KEY; ?>[privacy_policy_url]" value="<?php echo esc_attr( $settings['privacy_policy_url'] ); ?>" class="regular-text"></td>
                        </tr>
                        <tr>
                            <th>Button Labels</th>
                            <td>
                                <label>Accept All: <input type="text" name="<?php echo self::OPTION_KEY; ?>[accept_all_text]" value="<?php echo esc_attr( $settings['accept_all_text'] ); ?>" class="regular-text"></label><br><br>
                                <label>Reject All: <input type="text" name="<?php echo self::OPTION_KEY; ?>[reject_all_text]" value="<?php echo esc_attr( $settings['reject_all_text'] ); ?>" class="regular-text"></label><br><br>
                                <label>Save Preferences: <input type="text" name="<?php echo self::OPTION_KEY; ?>[save_prefs_text]" value="<?php echo esc_attr( $settings['save_prefs_text'] ); ?>" class="regular-text"></label><br><br>
                                <label>Manage Button: <input type="text" name="<?php echo self::OPTION_KEY; ?>[manage_text]" value="<?php echo esc_attr( $settings['manage_text'] ); ?>" class="regular-text"></label>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Appearance -->
                <div class="eca-cc-card">
                    <h2>Appearance</h2>
                    <table class="form-table">
                        <tr>
                            <th><label for="eca-position">Position</label></th>
                            <td>
                                <select id="eca-position" name="<?php echo self::OPTION_KEY; ?>[position]">
                                    <option value="bottom-bar" <?php selected( $settings['position'], 'bottom-bar' ); ?>>Bottom Bar</option>
                                    <option value="top-bar" <?php selected( $settings['position'], 'top-bar' ); ?>>Top Bar</option>
                                    <option value="center-modal" <?php selected( $settings['position'], 'center-modal' ); ?>>Centre Modal</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th>Colours</th>
                            <td>
                                <label>Accept Button: <input type="text" name="<?php echo self::OPTION_KEY; ?>[primary_color]" value="<?php echo esc_attr( $settings['primary_color'] ); ?>" class="eca-color-picker"></label><br><br>
                                <label>Reject Button: <input type="text" name="<?php echo self::OPTION_KEY; ?>[secondary_color]" value="<?php echo esc_attr( $settings['secondary_color'] ); ?>" class="eca-color-picker"></label><br><br>
                                <label>Background: <input type="text" name="<?php echo self::OPTION_KEY; ?>[bg_color]" value="<?php echo esc_attr( $settings['bg_color'] ); ?>" class="eca-color-picker"></label><br><br>
                                <label>Text: <input type="text" name="<?php echo self::OPTION_KEY; ?>[text_color]" value="<?php echo esc_attr( $settings['text_color'] ); ?>" class="eca-color-picker"></label>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="eca-radius">Border Radius (px)</label></th>
                            <td><input type="number" id="eca-radius" name="<?php echo self::OPTION_KEY; ?>[border_radius]" value="<?php echo esc_attr( $settings['border_radius'] ); ?>" class="small-text" min="0"></td>
                        </tr>
                        <tr>
                            <th><label for="eca-zindex">Z-Index</label></th>
                            <td><input type="number" id="eca-zindex" name="<?php echo self::OPTION_KEY; ?>[z_index]" value="<?php echo esc_attr( $settings['z_index'] ); ?>" class="small-text" min="1"></td>
                        </tr>
                        <tr>
                            <th><label for="eca-google-font">Google Font</label></th>
                            <td>
                                <select id="eca-google-font" name="<?php echo self::OPTION_KEY; ?>[google_font]">
                                    <option value="" <?php selected( $settings['google_font'], '' ); ?>>— Use site font —</option>
                                    <?php
                                    $gf_options = [
                                        'Inter'           => 'Inter',
                                        'Roboto'          => 'Roboto',
                                        'Open Sans'       => 'Open Sans',
                                        'Lato'            => 'Lato',
                                        'Montserrat'      => 'Montserrat',
                                        'Poppins'         => 'Poppins',
                                        'Raleway'         => 'Raleway',
                                        'Nunito'          => 'Nunito',
                                        'Source Sans 3'   => 'Source Sans 3',
                                        'Playfair Display'=> 'Playfair Display',
                                        'Merriweather'    => 'Merriweather',
                                        'PT Sans'         => 'PT Sans',
                                        'DM Sans'         => 'DM Sans',
                                        'Syne'            => 'Syne',
                                        'Outfit'          => 'Outfit',
                                        'Figtree'         => 'Figtree',
                                    ];
                                    foreach ( $gf_options as $value => $label ) {
                                        echo '<option value="' . esc_attr( $value ) . '"' . selected( $settings['google_font'], $value, false ) . '>' . esc_html( $label ) . '</option>';
                                    }
                                    ?>
                                </select>
                                <p class="description">Choose a Google Font for the cookie banner text, or use the site's existing font.</p>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Cookie Categories -->
                <div class="eca-cc-card">
                    <h2>Cookie Categories</h2>
                    <p class="description">Define the categories visitors can consent to. "Essential" is always active and cannot be removed.</p>
                    <div id="eca-categories-repeater">
                        <?php foreach ( $categories as $i => $cat ) : ?>
                        <div class="eca-repeater-row" data-index="<?php echo $i; ?>">
                            <div class="eca-repeater-fields">
                                <input type="text" name="<?php echo self::OPTION_KEY; ?>[categories][<?php echo $i; ?>][slug]" value="<?php echo esc_attr( $cat['slug'] ); ?>" placeholder="slug" class="small-text" <?php echo $cat['slug'] === 'essential' ? 'readonly' : ''; ?>>
                                <input type="text" name="<?php echo self::OPTION_KEY; ?>[categories][<?php echo $i; ?>][label]" value="<?php echo esc_attr( $cat['label'] ); ?>" placeholder="Label" class="regular-text">
                                <label><input type="checkbox" name="<?php echo self::OPTION_KEY; ?>[categories][<?php echo $i; ?>][required]" value="1" <?php checked( $cat['required'] ); ?> <?php echo $cat['slug'] === 'essential' ? 'disabled checked' : ''; ?>> Required</label>
                                <?php if ( $cat['slug'] === 'essential' ) : ?>
                                    <input type="hidden" name="<?php echo self::OPTION_KEY; ?>[categories][<?php echo $i; ?>][required]" value="1">
                                <?php endif; ?>
                            </div>
                            <textarea name="<?php echo self::OPTION_KEY; ?>[categories][<?php echo $i; ?>][description]" rows="2" class="large-text" placeholder="Description shown to visitors"><?php echo esc_textarea( $cat['description'] ); ?></textarea>
                            <?php if ( $cat['slug'] !== 'essential' ) : ?>
                                <button type="button" class="button eca-remove-row">Remove</button>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="button" id="eca-add-category">Add Category</button>
                </div>

                <!-- Script Management -->
                <div class="eca-cc-card">
                    <h2>Script Management</h2>
                    <p class="description">Configure third-party scripts to block until consent is given for each category. Use URL patterns to match enqueued scripts, or paste inline code snippets to inject after consent.</p>
                    <?php
                    $non_essential = array_filter( $categories, fn( $c ) => $c['slug'] !== 'essential' );
                    foreach ( $non_essential as $cat ) :
                        $cat_scripts = $settings['category_scripts'][ $cat['slug'] ] ?? [];
                    ?>
                    <div class="eca-script-category">
                        <h3><?php echo esc_html( $cat['label'] ); ?> <code><?php echo esc_html( $cat['slug'] ); ?></code></h3>
                        <div class="eca-scripts-repeater" data-category="<?php echo esc_attr( $cat['slug'] ); ?>">
                            <?php foreach ( $cat_scripts as $j => $script ) : ?>
                            <div class="eca-repeater-row">
                                <input type="text" name="<?php echo self::OPTION_KEY; ?>[category_scripts][<?php echo esc_attr( $cat['slug'] ); ?>][<?php echo $j; ?>][name]" value="<?php echo esc_attr( $script['name'] ); ?>" placeholder="Script name" class="regular-text">
                                <input type="text" name="<?php echo self::OPTION_KEY; ?>[category_scripts][<?php echo esc_attr( $cat['slug'] ); ?>][<?php echo $j; ?>][src_pattern]" value="<?php echo esc_attr( $script['src_pattern'] ); ?>" placeholder="URL pattern (e.g. googletagmanager.com)" class="regular-text">
                                <textarea name="<?php echo self::OPTION_KEY; ?>[category_scripts][<?php echo esc_attr( $cat['slug'] ); ?>][<?php echo $j; ?>][inline_snippet]" rows="3" class="large-text code" placeholder="Inline JS snippet (injected after consent)"><?php echo esc_textarea( $script['inline_snippet'] ); ?></textarea>
                                <button type="button" class="button eca-remove-row">Remove</button>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <button type="button" class="button eca-add-script" data-category="<?php echo esc_attr( $cat['slug'] ); ?>">Add Script</button>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Cookie Inventory -->
                <div class="eca-cc-card">
                    <h2>Cookie Inventory</h2>
                    <p class="description">Document all cookies used on your site. This information is displayed by the <code>[eca_cookie_policy]</code> shortcode.</p>
                    <div id="eca-inventory-repeater">
                        <?php foreach ( $settings['cookie_inventory'] as $k => $cookie ) : ?>
                        <div class="eca-repeater-row">
                            <div class="eca-repeater-fields">
                                <input type="text" name="<?php echo self::OPTION_KEY; ?>[cookie_inventory][<?php echo $k; ?>][cookie_name]" value="<?php echo esc_attr( $cookie['cookie_name'] ); ?>" placeholder="Cookie name" class="regular-text">
                                <input type="text" name="<?php echo self::OPTION_KEY; ?>[cookie_inventory][<?php echo $k; ?>][provider]" value="<?php echo esc_attr( $cookie['provider'] ); ?>" placeholder="Provider" class="regular-text">
                                <input type="text" name="<?php echo self::OPTION_KEY; ?>[cookie_inventory][<?php echo $k; ?>][purpose]" value="<?php echo esc_attr( $cookie['purpose'] ); ?>" placeholder="Purpose" class="large-text">
                                <select name="<?php echo self::OPTION_KEY; ?>[cookie_inventory][<?php echo $k; ?>][category]">
                                    <?php foreach ( $categories as $cat ) : ?>
                                        <option value="<?php echo esc_attr( $cat['slug'] ); ?>" <?php selected( $cookie['category'], $cat['slug'] ); ?>><?php echo esc_html( $cat['label'] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="text" name="<?php echo self::OPTION_KEY; ?>[cookie_inventory][<?php echo $k; ?>][duration]" value="<?php echo esc_attr( $cookie['duration'] ); ?>" placeholder="Duration" class="small-text">
                                <select name="<?php echo self::OPTION_KEY; ?>[cookie_inventory][<?php echo $k; ?>][type]">
                                    <option value="First-party" <?php selected( $cookie['type'], 'First-party' ); ?>>First-party</option>
                                    <option value="Third-party" <?php selected( $cookie['type'], 'Third-party' ); ?>>Third-party</option>
                                </select>
                            </div>
                            <button type="button" class="button eca-remove-row">Remove</button>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="button" id="eca-add-cookie">Add Cookie</button>
                </div>

                <!-- Consent Logging -->
                <div class="eca-cc-card">
                    <h2>Consent Logging</h2>
                    <table class="form-table">
                        <tr>
                            <th><label for="eca-log">Enable Logging</label></th>
                            <td>
                                <label>
                                    <input type="checkbox" id="eca-log" name="<?php echo self::OPTION_KEY; ?>[log_consent]" value="1" <?php checked( $settings['log_consent'] ); ?>>
                                    Record consent actions to the database
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="eca-retention">Retention Period (months)</label></th>
                            <td>
                                <input type="number" id="eca-retention" name="<?php echo self::OPTION_KEY; ?>[log_retention_months]" value="<?php echo esc_attr( $settings['log_retention_months'] ); ?>" class="small-text" min="18">
                                <p class="description">Minimum 18 months per ICO guidance. Records older than this are automatically deleted.</p>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php submit_button( 'Save Settings' ); ?>
            </form>

            <!-- Consent Log Viewer -->
            <div class="eca-cc-card">
                <h2>Consent Log</h2>
                <?php self::render_consent_log_table(); ?>
            </div>
        </div>
        <?php
    }

    private static function render_consent_log_table() {
        global $wpdb;
        $table = $wpdb->prefix . self::CONSENT_TABLE;

        $table_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) );
        if ( ! $table_exists ) {
            echo '<p class="description">Consent log table not yet created. Save settings to initialise.</p>';
            return;
        }

        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
        $rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY created_at DESC LIMIT 50" );

        echo '<p>' . esc_html( $total ) . ' total record(s). Showing latest 50.</p>';

        if ( $total > 0 ) {
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
            wp_nonce_field( 'eca_export_consent_csv' );
            echo '<input type="hidden" name="action" value="eca_export_consent_csv">';
            echo '<button type="submit" class="button">Download CSV</button>';
            echo '</form><br>';
        }

        if ( empty( $rows ) ) {
            echo '<p class="description" style="font-style:italic;">No consent records yet.</p>';
            return;
        }

        echo '<table class="widefat striped">';
        echo '<thead><tr><th>Date</th><th>Action</th><th>Policy Ver.</th><th>Consent</th><th>Visitor Hash</th></tr></thead>';
        echo '<tbody>';
        foreach ( $rows as $row ) {
            $consent_data = json_decode( $row->consent_data, true );
            $consent_str  = '';
            if ( is_array( $consent_data ) ) {
                $parts = [];
                foreach ( $consent_data as $k => $v ) {
                    $parts[] = $k . ': ' . ( $v ? 'yes' : 'no' );
                }
                $consent_str = implode( ', ', $parts );
            }
            echo '<tr>';
            echo '<td>' . esc_html( $row->created_at ) . '</td>';
            echo '<td>' . esc_html( $row->action ) . '</td>';
            echo '<td>' . esc_html( $row->policy_version ) . '</td>';
            echo '<td><code>' . esc_html( $consent_str ) . '</code></td>';
            echo '<td><code>' . esc_html( substr( $row->visitor_hash, 0, 12 ) ) . '...</code></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    public static function handle_export_csv() {
        if (
            ! current_user_can( 'manage_options' ) ||
            ! check_admin_referer( 'eca_export_consent_csv' )
        ) {
            wp_die( 'Unauthorized', 403 );
        }

        global $wpdb;
        $table = $wpdb->prefix . self::CONSENT_TABLE;
        $rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY created_at DESC", ARRAY_A );

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=eca-consent-log-' . gmdate( 'Y-m-d' ) . '.csv' );

        $output = fopen( 'php://output', 'w' );
        if ( ! empty( $rows ) ) {
            fputcsv( $output, array_keys( $rows[0] ) );
            foreach ( $rows as $row ) {
                fputcsv( $output, $row );
            }
        }
        fclose( $output );
        exit;
    }

    // -------------------------------------------------------------------------
    // Frontend: Script Blocker
    // -------------------------------------------------------------------------

    public static function render_script_blocker() {
        $settings = self::get_settings();
        $patterns = [];

        foreach ( $settings['category_scripts'] as $cat_slug => $scripts ) {
            foreach ( $scripts as $script ) {
                if ( ! empty( $script['src_pattern'] ) ) {
                    $patterns[ $cat_slug ][] = $script['src_pattern'];
                }
            }
        }

        if ( empty( $patterns ) ) {
            return;
        }

        $patterns_json = wp_json_encode( $patterns );
        ?>
        <script>
        (function(){
            var COOKIE='<?php echo esc_js( self::COOKIE_NAME ); ?>';
            var patterns=<?php echo $patterns_json; ?>;
            var consent=null;
            try{
                var raw=document.cookie.split(';').find(function(c){return c.trim().indexOf(COOKIE+'=')===0;});
                if(raw){consent=JSON.parse(decodeURIComponent(raw.trim().substring(COOKIE.length+1)));}
            }catch(e){}
            window.__ecaConsentState=consent;
            window.__ecaBlockPatterns=patterns;
            var observer=new MutationObserver(function(mutations){
                mutations.forEach(function(m){
                    m.addedNodes.forEach(function(node){
                        if(node.tagName==='SCRIPT'&&node.src){
                            for(var cat in patterns){
                                if(consent&&consent.c&&consent.c[cat])continue;
                                for(var i=0;i<patterns[cat].length;i++){
                                    if(node.src.indexOf(patterns[cat][i])!==-1){
                                        node.type='text/eca-blocked';
                                        node.setAttribute('data-eca-category',cat);
                                        break;
                                    }
                                }
                            }
                        }
                    });
                });
            });
            observer.observe(document.documentElement,{childList:true,subtree:true});
            window.__ecaBlockerObserver=observer;
        })();
        </script>
        <?php
    }

    public static function maybe_block_script( $tag, $handle, $src ) {
        if ( is_admin() ) {
            return $tag;
        }

        $settings = self::get_settings();
        foreach ( $settings['category_scripts'] as $cat_slug => $scripts ) {
            foreach ( $scripts as $script ) {
                if ( ! empty( $script['src_pattern'] ) && strpos( $src, $script['src_pattern'] ) !== false ) {
                    $tag = preg_replace( '/type\s*=\s*["\']text\/javascript["\']/', '', $tag );
                    $tag = str_replace( '<script', '<script type="text/eca-blocked" data-eca-category="' . esc_attr( $cat_slug ) . '"', $tag );
                    return $tag;
                }
            }
        }

        return $tag;
    }

    // -------------------------------------------------------------------------
    // Frontend: CSS Variables
    // -------------------------------------------------------------------------

    public static function render_css_variables() {
        $s         = self::get_settings();
        $font_name = ! empty( $s['google_font'] ) ? $s['google_font'] : '';

        // Enqueue Google Font if configured
        if ( $font_name ) {
            $gf_url = 'https://fonts.googleapis.com/css2?family=' . rawurlencode( $font_name ) . ':wght@400;600;700&display=swap';
            echo '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n";
            echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
            echo '<link rel="stylesheet" href="' . esc_url( $gf_url ) . '">' . "\n";
        }

        $font_stack = $font_name ? "'" . esc_attr( $font_name ) . "', sans-serif" : 'inherit';
        ?>
        <style id="eca-cookie-vars">
            :root {
                --eca-cb-primary: <?php echo esc_attr( $s['primary_color'] ); ?>;
                --eca-cb-secondary: <?php echo esc_attr( $s['secondary_color'] ); ?>;
                --eca-cb-bg: <?php echo esc_attr( $s['bg_color'] ); ?>;
                --eca-cb-text: <?php echo esc_attr( $s['text_color'] ); ?>;
                --eca-cb-radius: <?php echo intval( $s['border_radius'] ); ?>px;
                --eca-cb-z: <?php echo intval( $s['z_index'] ); ?>;
                --eca-cb-font: <?php echo $font_stack; ?>;
            }
        </style>
        <?php
    }

    // -------------------------------------------------------------------------
    // Frontend: Assets
    // -------------------------------------------------------------------------

    public static function enqueue_frontend_assets() {
        $settings = self::get_settings();

        wp_enqueue_style(
            'eca-cookie-banner',
            plugins_url( 'assets/cookie-consent/eca-cookie-banner.css', ECA_PLUGIN_FILE ),
            [],
            ECA_VERSION
        );

        wp_enqueue_script(
            'eca-cookie-banner',
            plugins_url( 'assets/cookie-consent/eca-cookie-banner.js', ECA_PLUGIN_FILE ),
            [],
            ECA_VERSION,
            [ 'strategy' => 'defer', 'in_footer' => true ]
        );

        // Build category config for JS
        $js_categories = [];
        foreach ( $settings['categories'] as $cat ) {
            $js_categories[] = [
                'slug'     => $cat['slug'],
                'label'    => $cat['label'],
                'required' => (bool) $cat['required'],
            ];
        }

        // Build snippet config for JS
        $js_snippets = [];
        foreach ( $settings['category_scripts'] as $cat_slug => $scripts ) {
            foreach ( $scripts as $script ) {
                if ( ! empty( $script['inline_snippet'] ) ) {
                    $js_snippets[] = [
                        'category' => $cat_slug,
                        'snippet'  => $script['inline_snippet'],
                    ];
                }
            }
        }

        wp_localize_script( 'eca-cookie-banner', 'ecaCookieConfig', [
            'cookieName'     => self::COOKIE_NAME,
            'policyVersion'  => $settings['policy_version'],
            'expiryDays'     => (int) $settings['cookie_expiry_days'],
            'repromptDays'   => (int) $settings['reprompt_days'],
            'categories'     => $js_categories,
            'snippets'       => $js_snippets,
            'logEndpoint'    => rest_url( 'eca/v1/consent' ),
            'logEnabled'     => (bool) $settings['log_consent'],
            'position'       => $settings['position'],
        ] );
    }

    // -------------------------------------------------------------------------
    // Frontend: Banner HTML
    // -------------------------------------------------------------------------

    public static function render_banner() {
        $s          = self::get_settings();
        $categories = $s['categories'];
        ?>
        <!-- Apex SEO Cookie Consent Gate (blocks all interaction until consent) -->
        <div id="eca-consent-gate" class="eca-gate" aria-hidden="true" style="display:none">
        <div id="eca-cookie-banner" class="eca-cb" role="dialog" aria-modal="true" aria-label="Cookie consent" data-position="center-modal">
            <div class="eca-cb__inner">
                <div class="eca-cb__content">
                    <?php if ( ! empty( $s['banner_title'] ) ) : ?>
                        <p class="eca-cb__title"><?php echo esc_html( $s['banner_title'] ); ?></p>
                    <?php endif; ?>
                    <p class="eca-cb__message"><?php echo wp_kses_post( $s['banner_message'] ); ?></p>
                    <?php if ( ! empty( $s['privacy_policy_url'] ) ) : ?>
                        <a href="<?php echo esc_url( $s['privacy_policy_url'] ); ?>" class="eca-cb__link" target="_blank" rel="noopener">Cookie Policy</a>
                    <?php endif; ?>
                </div>
                <div class="eca-cb__actions">
                    <button type="button" class="eca-cb__btn eca-cb__btn--reject" data-eca-action="reject-all"><?php echo esc_html( $s['reject_all_text'] ); ?></button>
                    <button type="button" class="eca-cb__btn eca-cb__btn--manage" data-eca-action="manage"><?php echo esc_html( $s['manage_text'] ); ?></button>
                    <button type="button" class="eca-cb__btn eca-cb__btn--accept" data-eca-action="accept-all"><?php echo esc_html( $s['accept_all_text'] ); ?></button>
                </div>
            </div>
        </div>
        </div><!-- /#eca-consent-gate -->

        <!-- ECA Cookie Preferences Modal -->
        <div id="eca-cookie-prefs" class="eca-cp" role="dialog" aria-modal="true" aria-label="Cookie preferences" style="display:none">
            <div class="eca-cp__overlay" data-eca-action="close-prefs"></div>
            <div class="eca-cp__panel">
                <div class="eca-cp__header">
                    <h2><?php echo esc_html( $s['manage_text'] ); ?></h2>
                    <button type="button" class="eca-cp__close" data-eca-action="close-prefs" aria-label="Close">&times;</button>
                </div>
                <div class="eca-cp__body">
                    <?php foreach ( $categories as $cat ) : ?>
                    <div class="eca-cp__category" data-category="<?php echo esc_attr( $cat['slug'] ); ?>">
                        <div class="eca-cp__category-header">
                            <label class="eca-cp__toggle-label">
                                <span class="eca-cp__category-name"><?php echo esc_html( $cat['label'] ); ?></span>
                                <?php if ( $cat['required'] ) : ?>
                                    <span class="eca-cp__badge">Always Active</span>
                                    <input type="checkbox" class="eca-cp__toggle" data-category="<?php echo esc_attr( $cat['slug'] ); ?>" checked disabled>
                                <?php else : ?>
                                    <input type="checkbox" class="eca-cp__toggle" data-category="<?php echo esc_attr( $cat['slug'] ); ?>">
                                <?php endif; ?>
                            </label>
                        </div>
                        <p class="eca-cp__category-desc"><?php echo wp_kses_post( $cat['description'] ); ?></p>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="eca-cp__footer">
                    <button type="button" class="eca-cb__btn eca-cb__btn--reject" data-eca-action="reject-all"><?php echo esc_html( $s['reject_all_text'] ); ?></button>
                    <button type="button" class="eca-cb__btn eca-cb__btn--save" data-eca-action="save-prefs"><?php echo esc_html( $s['save_prefs_text'] ); ?></button>
                    <button type="button" class="eca-cb__btn eca-cb__btn--accept" data-eca-action="accept-all"><?php echo esc_html( $s['accept_all_text'] ); ?></button>
                </div>
            </div>
        </div>

        <!-- ECA Cookie Manage Button (shown after consent) -->
        <button type="button" id="eca-cookie-manage" class="eca-cm" data-eca-action="reopen" aria-label="<?php echo esc_attr( $s['manage_text'] ); ?>" style="display:none">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a10 10 0 1 0 10 10A10 10 0 0 0 12 2z"/><path d="M12 6v2"/><path d="M12 16v2"/><path d="M6 12h2"/><path d="M16 12h2"/></svg>
            <span><?php echo esc_html( $s['manage_text'] ); ?></span>
        </button>
        <?php
    }

    // -------------------------------------------------------------------------
    // Shortcode: [eca_cookie_policy]
    // -------------------------------------------------------------------------

    public static function render_cookie_policy( $atts ) {
        $atts = shortcode_atts( [
            'show_manage_button' => 'yes',
            'heading_tag'        => 'h3',
        ], $atts, 'eca_cookie_policy' );

        $settings   = self::get_settings();
        $categories = $settings['categories'];
        $inventory  = $settings['cookie_inventory'];
        $tag        = in_array( $atts['heading_tag'], [ 'h2', 'h3', 'h4', 'h5', 'h6' ], true )
                      ? $atts['heading_tag'] : 'h3';

        // Group cookies by category
        $grouped = [];
        foreach ( $categories as $cat ) {
            $grouped[ $cat['slug'] ] = [
                'label'       => $cat['label'],
                'description' => $cat['description'],
                'cookies'     => [],
            ];
        }
        foreach ( $inventory as $cookie ) {
            $cat_slug = $cookie['category'] ?? 'essential';
            if ( isset( $grouped[ $cat_slug ] ) ) {
                $grouped[ $cat_slug ]['cookies'][] = $cookie;
            }
        }

        ob_start();
        ?>
        <div class="eca-cookie-policy">
            <p><em>Last updated: <?php echo esc_html( gmdate( 'F Y' ) ); ?> &mdash; Policy version: <?php echo esc_html( $settings['policy_version'] ); ?></em></p>

            <?php foreach ( $grouped as $slug => $group ) : ?>
                <?php if ( empty( $group['cookies'] ) ) continue; ?>
                <<?php echo $tag; ?>><?php echo esc_html( $group['label'] ); ?></<?php echo $tag; ?>>
                <p><?php echo wp_kses_post( $group['description'] ); ?></p>
                <table class="eca-cookie-policy__table">
                    <thead>
                        <tr>
                            <th>Cookie Name</th>
                            <th>Provider</th>
                            <th>Purpose</th>
                            <th>Duration</th>
                            <th>Type</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $group['cookies'] as $cookie ) : ?>
                        <tr>
                            <td><code><?php echo esc_html( $cookie['cookie_name'] ); ?></code></td>
                            <td><?php echo esc_html( $cookie['provider'] ); ?></td>
                            <td><?php echo esc_html( $cookie['purpose'] ); ?></td>
                            <td><?php echo esc_html( $cookie['duration'] ); ?></td>
                            <td><?php echo esc_html( $cookie['type'] ); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endforeach; ?>

            <?php if ( $atts['show_manage_button'] === 'yes' ) : ?>
                <p><button type="button" class="eca-cb__btn eca-cb__btn--manage" data-eca-action="reopen">Manage Cookie Preferences</button></p>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }
}
