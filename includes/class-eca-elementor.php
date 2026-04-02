<?php
/**
 * ECA_Elementor
 *
 * Service layer for reading and writing Elementor page data.
 * All methods work directly with post meta — no browser required.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ECA_Elementor {

    // -------------------------------------------------------------------------
    // Pages
    // -------------------------------------------------------------------------

    /**
     * List all pages/posts that have Elementor data.
     *
     * @param array $args  Optional WP_Query overrides.
     * @return array
     */
    public static function get_pages( $args = [] ) {
        $defaults = [
            'post_type'      => [ 'page', 'post' ],
            'post_status'    => [ 'publish', 'draft', 'pending', 'private' ],
            'posts_per_page' => 50,
            'meta_query'     => [
                [
                    'key'     => '_elementor_edit_mode',
                    'value'   => 'builder',
                    'compare' => '=',
                ],
            ],
        ];
        $query = new WP_Query( array_merge( $defaults, $args ) );
        $pages = [];
        foreach ( $query->posts as $post ) {
            $pages[] = self::format_page_summary( $post );
        }
        return $pages;
    }

    /**
     * Get a single page with its full Elementor JSON.
     *
     * @param  int        $post_id
     * @return array|WP_Error
     */
    public static function get_page( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return new WP_Error( 'not_found', 'Page not found.', [ 'status' => 404 ] );
        }
        $data           = self::format_page_summary( $post );
        $raw_elementor  = get_post_meta( $post_id, '_elementor_data', true );
        $data['elementor_data']     = $raw_elementor ? json_decode( $raw_elementor, true ) : [];
        $data['elementor_data_raw'] = $raw_elementor;
        $data['page_settings']      = self::get_page_settings( $post_id );
        $data['edit_url']           = admin_url( 'post.php?post=' . $post_id . '&action=elementor' );
        return $data;
    }

    /**
     * Create a new Elementor page, optionally cloning from a template.
     *
     * @param  array $params {
     *   @type string $title
     *   @type string $status       publish|draft (default: draft)
     *   @type string $slug
     *   @type int    $template_id  Elementor template post ID to clone from
     *   @type array  $elementor_data  Raw Elementor JSON array
     * }
     * @return array|WP_Error
     */
    public static function create_page( $params ) {
        $title  = sanitize_text_field( $params['title'] ?? 'New Page' );
        $status = in_array( $params['status'] ?? 'draft', [ 'publish', 'draft', 'pending', 'private' ], true )
            ? $params['status']
            : 'draft';

        $post_type = in_array( $params['post_type'] ?? 'page', [ 'page', 'post' ], true )
            ? $params['post_type']
            : 'page';

        $post_args = [
            'post_title'  => $title,
            'post_status' => $status,
            'post_type'   => $post_type,
        ];
        if ( ! empty( $params['slug'] ) ) {
            $post_args['post_name'] = sanitize_title( $params['slug'] );
        }
        if ( ! empty( $params['parent'] ) ) {
            $post_args['post_parent'] = absint( $params['parent'] );
        }

        $post_id = wp_insert_post( $post_args, true );
        if ( is_wp_error( $post_id ) ) {
            return $post_id;
        }

        // Source Elementor data
        if ( ! empty( $params['template_id'] ) ) {
            // Clone from saved template
            $template_data = get_post_meta( (int) $params['template_id'], '_elementor_data', true );
            $elementor_data = $template_data ?: '[]';
        } elseif ( ! empty( $params['elementor_data'] ) ) {
            $elementor_data = is_array( $params['elementor_data'] )
                ? wp_json_encode( $params['elementor_data'] )
                : $params['elementor_data'];
        } else {
            $elementor_data = '[]';
        }

        self::save_elementor_data( $post_id, $elementor_data );

        return self::get_page( $post_id );
    }

    /**
     * Update an existing page — content, title, status, or Elementor data.
     *
     * @param  int   $post_id
     * @param  array $params
     * @return array|WP_Error
     */
    public static function update_page( $post_id, $params ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return new WP_Error( 'not_found', 'Page not found.', [ 'status' => 404 ] );
        }

        $update_args = [ 'ID' => $post_id ];

        if ( isset( $params['title'] ) ) {
            $update_args['post_title'] = sanitize_text_field( $params['title'] );
        }
        if ( isset( $params['status'] ) && in_array( $params['status'], [ 'publish', 'draft', 'pending', 'private' ], true ) ) {
            $update_args['post_status'] = $params['status'];
        }
        if ( isset( $params['content'] ) ) {
            $update_args['post_content'] = wp_kses_post( $params['content'] );
        }

        if ( count( $update_args ) > 1 ) {
            wp_update_post( $update_args );
        }

        if ( isset( $params['elementor_data'] ) ) {
            $elementor_data = is_array( $params['elementor_data'] )
                ? wp_json_encode( $params['elementor_data'] )
                : $params['elementor_data'];
            self::save_elementor_data( $post_id, $elementor_data );
        }

        if ( isset( $params['page_settings'] ) && is_array( $params['page_settings'] ) ) {
            update_post_meta( $post_id, '_elementor_page_settings', wp_json_encode( $params['page_settings'] ) );
        }

        if ( isset( $params['featured_image_id'] ) ) {
            set_post_thumbnail( $post_id, (int) $params['featured_image_id'] );
        }

        if ( isset( $params['post_meta'] ) && is_array( $params['post_meta'] ) ) {
            foreach ( $params['post_meta'] as $key => $value ) {
                update_post_meta( $post_id, sanitize_key( $key ), sanitize_text_field( $value ) );
            }
        }

        return self::get_page( $post_id );
    }

    /**
     * Inject content into specific widget(s) on a page.
     *
     * Targets can be matched by widget_type (e.g. "heading", "text-editor")
     * or by a specific widget ID. All matching widgets are updated.
     *
     * @param  int   $post_id
     * @param  array $injections  Array of:
     *   [ 'target_type' => 'heading', 'settings' => [ 'title' => 'New Heading' ] ]
     *   [ 'target_id'   => 'abc123',  'settings' => [ 'editor' => '<p>Content</p>' ] ]
     * @return array|WP_Error  Updated page data + injection report
     */
    public static function inject_content( $post_id, $injections ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return new WP_Error( 'not_found', 'Page not found.', [ 'status' => 404 ] );
        }

        $raw            = get_post_meta( $post_id, '_elementor_data', true );
        $elementor_data = $raw ? json_decode( $raw, true ) : [];

        if ( json_last_error() !== JSON_ERROR_NONE ) {
            return new WP_Error( 'invalid_data', 'Elementor data on this page is not valid JSON.', [ 'status' => 500 ] );
        }

        $report = [];
        foreach ( $injections as $injection ) {
            $matched = 0;
            $elementor_data = self::walk_elements(
                $elementor_data,
                function ( &$element ) use ( $injection, &$matched ) {
                    $hit = false;
                    if (
                        ! empty( $injection['target_type'] ) &&
                        isset( $element['widgetType'] ) &&
                        $element['widgetType'] === $injection['target_type']
                    ) {
                        $hit = true;
                    }
                    if (
                        ! empty( $injection['target_id'] ) &&
                        isset( $element['id'] ) &&
                        $element['id'] === $injection['target_id']
                    ) {
                        $hit = true;
                    }
                    if ( $hit && ! empty( $injection['settings'] ) ) {
                        $element['settings'] = array_merge(
                            $element['settings'] ?? [],
                            $injection['settings']
                        );
                        $matched++;
                    }
                }
            );
            $report[] = [
                'injection' => $injection,
                'matched'   => $matched,
            ];
        }

        self::save_elementor_data( $post_id, wp_json_encode( $elementor_data ) );

        $result            = self::get_page( $post_id );
        $result['report']  = $report;

        return $result;
    }

    // -------------------------------------------------------------------------
    // Templates
    // -------------------------------------------------------------------------

    /**
     * List all saved Elementor templates.
     */
    public static function get_templates( $args = [] ) {
        $defaults = [
            'post_type'      => 'elementor_library',
            'post_status'    => 'publish',
            'posts_per_page' => 100,
        ];
        $query     = new WP_Query( array_merge( $defaults, $args ) );
        $templates = [];
        foreach ( $query->posts as $post ) {
            $summary                   = self::format_page_summary( $post );
            $summary['template_type']  = get_post_meta( $post->ID, '_elementor_template_type', true );
            $templates[]               = $summary;
        }
        return $templates;
    }

    /**
     * Get a single template with its Elementor JSON.
     */
    public static function get_template( $template_id ) {
        $post = get_post( $template_id );
        if ( ! $post || $post->post_type !== 'elementor_library' ) {
            return new WP_Error( 'not_found', 'Template not found.', [ 'status' => 404 ] );
        }
        $data                      = self::format_page_summary( $post );
        $raw                       = get_post_meta( $template_id, '_elementor_data', true );
        $data['elementor_data']    = $raw ? json_decode( $raw, true ) : [];
        $data['template_type']     = get_post_meta( $template_id, '_elementor_template_type', true );
        return $data;
    }

    // -------------------------------------------------------------------------
    // Cache
    // -------------------------------------------------------------------------

    /**
     * Clear Elementor's CSS cache for a specific post.
     */
    public static function flush_page_cache( $post_id ) {
        delete_post_meta( $post_id, '_elementor_css' );

        // If Elementor Pro / core cache manager is available, use it
        if ( class_exists( '\Elementor\Plugin' ) ) {
            $post_css = \Elementor\Core\Files\CSS\Post::create( $post_id );
            $post_css->update();
        }

        return [ 'success' => true, 'post_id' => $post_id, 'message' => 'Cache cleared for post ' . $post_id ];
    }

    /**
     * Clear the global Elementor CSS cache.
     */
    public static function flush_global_cache() {
        if ( class_exists( '\Elementor\Plugin' ) ) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
        }
        return [ 'success' => true, 'message' => 'Global Elementor cache cleared.' ];
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Save Elementor data to post meta, then bust the CSS cache.
     */
    private static function save_elementor_data( $post_id, $elementor_json_string ) {
        // WordPress stripslashes the value on save; double-slash to compensate
        update_post_meta( $post_id, '_elementor_data',      wp_slash( $elementor_json_string ) );
        update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
        update_post_meta( $post_id, '_elementor_version',   self::get_elementor_version() );

        // Clear CSS cache so the front end picks up changes
        delete_post_meta( $post_id, '_elementor_css' );
    }

    private static function get_elementor_version() {
        if ( defined( 'ELEMENTOR_VERSION' ) ) {
            return ELEMENTOR_VERSION;
        }
        $data = get_plugin_data( WP_PLUGIN_DIR . '/elementor/elementor.php', false, false );
        return $data['Version'] ?? '0.0.0';
    }

    private static function get_page_settings( $post_id ) {
        $raw = get_post_meta( $post_id, '_elementor_page_settings', true );
        return $raw ? json_decode( $raw, true ) : [];
    }

    private static function format_page_summary( WP_Post $post ) {
        return [
            'id'           => $post->ID,
            'title'        => $post->post_title,
            'slug'         => $post->post_name,
            'status'       => $post->post_status,
            'type'         => $post->post_type,
            'url'          => get_permalink( $post->ID ),
            'modified'     => $post->post_modified,
            'elementor_version' => get_post_meta( $post->ID, '_elementor_version', true ),
        ];
    }

    /**
     * Recursively walk all Elementor elements, calling $callback on each.
     *
     * @param  array    $elements
     * @param  callable $callback  Receives element by reference.
     * @return array
     */
    private static function walk_elements( array $elements, callable $callback ) {
        foreach ( $elements as &$element ) {
            $callback( $element );
            if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
                $element['elements'] = self::walk_elements( $element['elements'], $callback );
            }
        }
        return $elements;
    }
}
