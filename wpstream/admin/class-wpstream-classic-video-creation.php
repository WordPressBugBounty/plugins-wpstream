<?php
/** The editors' video panel: the shared video source component under a toolbar naming the chosen video. */
defined( 'ABSPATH' ) || exit;
class Wpstream_Classic_Video_Creation {
    public static function register() {
        add_filter( 'woocommerce_product_type_query', function ( $type, $id ) {
            if ( 'post-new.php' === ( $GLOBALS['pagenow'] ?? '' ) && 'auto-draft' === get_post_status( $id ) && current_user_can( 'edit_post', $id ) && ( 'video_on_demand' === ( $_GET['product_type'] ?? '' ) || ! empty( $_GET['new_video_name'] ) ) ) { return 'video_on_demand'; }
            return $type;
        }, 10, 2 );
        add_action( 'init', array( __CLASS__, 'register_meta' ), 99 );
        add_action( 'enqueue_block_assets', array( __CLASS__, 'block_styles' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 99 );
        add_action( 'edit_form_after_title', array( __CLASS__, 'classic_panel' ) );
        add_action( 'add_meta_boxes', array( __CLASS__, 'remove_old_panel' ), 99 );
        add_action( 'rest_after_insert_wpstream_product_vod', array( __CLASS__, 'after_rest_save' ), 10, 2 );
        add_filter( 'rest_pre_insert_wpstream_product_vod', array( __CLASS__, 'before_rest_save' ), 10, 2 );
        add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_source' ), 30 );
    }
    /**
     * Whether a save would leave the video with a complete source.
     *
     * The submitted fields are laid over the stored ones. A cloud source needs a file name and an
     * external source needs a URL the player can play (a valid http or https address). Every save
     * path asks this before it changes a source field or retires playback data, so a partial, empty
     * or unplayable submission never takes a working source away.
     *
     * @param int    $id           Video post or product id.
     * @param array  $fields       Submitted fields, keyed like the stored meta; missing keys keep the stored value, null removes it.
     * @param string $file_key     Meta key of the cloud file name.
     * @param string $external_key Meta key of the external URL.
     * @return bool
     */
    public static function source_stays_complete( $id, $fields, $file_key, $external_key ) {
        // A field that was not submitted keeps its stored value. A submitted field counts as it will be
        // saved: WordPress deletes a meta sent as null, so null (like any non-text value) means removed.
        /**
         * The value a field will hold after the save, trimmed.
         *
         * @param string $key Meta key to read.
         * @return string Submitted value, or the stored one when the field was not submitted.
         */
        $value = function ( $key ) use ( $id, $fields ) {
            // Not submitted: the stored value stays.
            if ( ! array_key_exists( $key, $fields ) ) {
                return trim( (string) get_post_meta( $id, $key, true ) );
            }
            // Submitted: text counts as sent, anything else (null included) as removed.
            return is_scalar( $fields[$key] ) ? trim( (string) $fields[$key] ) : '';
        };
        // The player picks its source by the type, cloud (2) or external (3). A submission that leaves
        // any other type is refused when the video has a working source now; a video without one has
        // nothing to lose and saves as before.
        $type = $value( 'wpstream_product_type' );
        if ( ! in_array( $type, array( '2', '3' ), true ) ) {
            // The type stored now, before this save.
            $stored = trim( (string) get_post_meta( $id, 'wpstream_product_type', true ) );
            // The stored source is working when its type is cloud or external and its own field holds a value.
            $has_working_source = in_array( $stored, array( '2', '3' ), true )
                && '' !== trim( (string) get_post_meta( $id, '3' === $stored ? $external_key : $file_key, true ) );
            // Refuse only when there is a working source to lose.
            return ! $has_working_source;
        }
        // A cloud source is complete when its file name still holds a value.
        if ( '3' !== $type ) {
            return '' !== $value( $file_key );
        }
        // An external source is complete only when its URL survives the save's own cleaning as a valid
        // http(s) address: the player plays nothing else, so any other scheme counts as no URL at all.
        $url = esc_url_raw( wp_unslash( $value( $external_key ) ), array( 'http', 'https' ) );
        return '' !== $url && false !== filter_var( $url, FILTER_VALIDATE_URL );
    }
    /**
     * Save a native product source only for the authorized video panel submission.
     *
     * Captions save first. The source fields save only when the result keeps a complete source;
     * the old playback data is retired before the new source is stored.
     *
     * @param int $id Product id being saved.
     * @return void
     */
    public static function save_product_source( $id ) {
        $nonce = $_POST['wpstream_native_video_nonce'] ?? '';
        if ( ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'wpstream_native_video' ) || ! current_user_can( 'edit_post', $id ) ) { return; }
        $product = wc_get_product( $id );
        if ( ! $product || ! ( $product->is_type( 'video_on_demand' ) || ( $product->is_type( 'subscription' ) && 'no' === $product->get_meta( '_subscript_live_event' ) ) ) ) { return; }
        $type = $_POST['wpstream_product_type'] ?? '';
        if ( ! in_array( $type, array( '2', '3' ), true ) ) { return; }
        // Captions follow the video and do not change its source, so they save before the source checks.
        if ( isset( $_POST['wpstream_closed_captions_file'] ) && is_string( $_POST['wpstream_closed_captions_file'] ) ) {
            update_post_meta( $id, 'wpstream_closed_captions_file', esc_url_raw( wp_unslash( $_POST['wpstream_closed_captions_file'] ), array( 'http', 'https' ) ) );
        }
        // A submission that would leave the product without a complete source changes nothing.
        // The submitted type always counts as sent.
        $fields = array( 'wpstream_product_type' => $type );
        // The panel's URL field maps onto the product's external URL meta, but only when it was sent.
        if ( isset( $_POST['wpstream_free_video_external'] ) ) {
            $fields['_movie_url_external'] = $_POST['wpstream_free_video_external'];
        }
        // The WooCommerce file field already uses the meta key it saves to.
        if ( isset( $_POST['_movie_url'] ) ) {
            $fields['_movie_url'] = $_POST['_movie_url'];
        }
        // Stop before anything is retired when the result would not keep a complete source.
        if ( ! self::source_stays_complete( $id, $fields, '_movie_url', '_movie_url_external' ) ) {
            return;
        }
        $external = $_POST['wpstream_free_video_external'] ?? '';
        if ( '3' === $type && ( ! is_string( $external ) || ! filter_var( $external, FILTER_VALIDATE_URL ) || ! in_array( strtolower( wp_parse_url( $external, PHP_URL_SCHEME ) ?? '' ), array( 'http', 'https' ), true ) ) ) { return; }
        // The effective source changes when the type changes, or when the URL (external) or the file
        // name (cloud, only when one was sent) differs from the stored one. Captions-only saves do not.
        $source_changed = (string) get_post_meta( $id, 'wpstream_product_type', true ) !== $type;
        if ( '3' === $type ) {
            $source_changed = $source_changed || esc_url_raw( $external, array( 'http', 'https' ) ) !== (string) get_post_meta( $id, '_movie_url_external', true );
        } elseif ( isset( $_POST['_movie_url'] ) && is_scalar( $_POST['_movie_url'] ) && '' !== $_POST['_movie_url'] ) {
            $source_changed = $source_changed || sanitize_text_field( wp_unslash( $_POST['_movie_url'] ) ) !== (string) get_post_meta( $id, '_movie_url', true );
        }
        // Retire the old source, and its cached key lookup identity, only when the source changed:
        // an open encrypted player still needs the key of an unchanged source.
        if ( $source_changed ) {
            global $wpstream_plugin;
            $wpstream_plugin->drm_key_delivery->invalidate_vod_lookup( $id );
            foreach ( array( 'hlsDecryptionKey', 'hlsDecryptionKeyIndex', 'wpstream_vod_video_data', 'wpstream_vod_embed_key', 'wpstream_vod_embed_url' ) as $cached ) { delete_post_meta( $id, $cached ); }
        }
        update_post_meta( $id, 'wpstream_product_type', (int) $type );
        if ( '3' === $type ) {
            update_post_meta( $id, '_movie_url_external', esc_url_raw( $external, array( 'http', 'https' ) ) );
            delete_post_meta( $id, '_movie_url' );
        } else {
            delete_post_meta( $id, '_movie_url_external' );
        }
    }
    public static function register_meta() {
        add_post_type_support( 'wpstream_product_vod', 'custom-fields' );
        foreach ( array( 'wpstream_product_type', 'wpstream_free_video', 'wpstream_free_video_external', 'wpstream_closed_captions_file' ) as $key ) {
            register_post_meta( 'wpstream_product_vod', $key, array(
                'single' => true, 'type' => 'string', 'show_in_rest' => true,
                'sanitize_callback' => in_array( $key, array( 'wpstream_free_video_external', 'wpstream_closed_captions_file' ), true ) ? 'esc_url_raw' : 'sanitize_text_field',
                'auth_callback' => function ( $allowed, $key, $id ) { return current_user_can( 'edit_post', $id ); },
            ) );
        }
        register_block_type( 'wpstream/video-source', array( 'render_callback' => '__return_empty_string' ) );
    }
    /**
     * Check a block editor save of a video before WordPress stores it.
     *
     * A save that would not keep a complete source loses its source fields. A save that does change
     * the source retires the old playback data first.
     *
     * @param stdClass        $post    Post object prepared for the insert.
     * @param WP_REST_Request $request The REST save request; its meta may be rewritten.
     * @return stdClass The post object, unchanged.
     */
    public static function before_rest_save( $post, $request ) {
        // The meta sent with the save, and the video it belongs to (0 for a new one).
        $meta = $request->get_param( 'meta' );
        $id = (int) $request['id'];
        // A save that would leave the video without a complete source has its source fields dropped,
        // so the video keeps the source it has. Other fields, such as captions, save as usual.
        if ( $id && is_array( $meta ) && ! self::source_stays_complete( $id, $meta, 'wpstream_free_video', 'wpstream_free_video_external' ) ) {
            // Drop the three source fields from the local copy.
            unset( $meta['wpstream_product_type'], $meta['wpstream_free_video'], $meta['wpstream_free_video_external'] );
            // Write the trimmed meta back so WordPress saves only what is left.
            $request->set_param( 'meta', $meta );
        }
        // Any source field that still differs from the stored one is a real source change.
        if ( $id && is_array( $meta ) ) {
            foreach ( array( 'wpstream_product_type', 'wpstream_free_video', 'wpstream_free_video_external' ) as $key ) {
                if ( isset( $meta[$key] ) && (string) $meta[$key] !== (string) get_post_meta( $id, $key, true ) ) {
                    global $wpstream_plugin;
                    $wpstream_plugin->drm_key_delivery->invalidate_vod_lookup( $id );
                    foreach ( array( 'hlsDecryptionKey', 'hlsDecryptionKeyIndex', 'wpstream_vod_video_data', 'wpstream_vod_embed_key', 'wpstream_vod_embed_url' ) as $cached ) { delete_post_meta( $id, $cached ); }
                    break;
                }
            }
        }
        return $post;
    }
    /**
     * After a block editor save, remove the field of the source type the video no longer uses.
     *
     * @param WP_Post         $post    The saved video.
     * @param WP_REST_Request $request The REST save request, with meta already checked by before_rest_save().
     * @return void
     */
    public static function after_rest_save( $post, $request ) {
        // The meta that was saved; nothing to clear when the save sent no source type.
        $meta = $request->get_param( 'meta' );
        if ( ! is_array( $meta ) || ! isset( $meta['wpstream_product_type'] ) ) {
            return;
        }
        // External (3) clears the cloud file name; cloud clears the external URL.
        delete_post_meta( $post->ID, '3' === $meta['wpstream_product_type'] ? 'wpstream_free_video' : 'wpstream_free_video_external' );
    }
    public static function remove_old_panel() {
        remove_meta_box( 'add_wpstream_product_metaboxes-sectionid', 'wpstream_product_vod', 'normal' );
    }
    /** Load the shared brand and source-panel styles inside the block editor canvas. */
    public static function block_styles() {
        if ( is_admin() ) {
            // WordPress collects the canvas styles before the admin styles exist, and drops any style whose dependency is unknown.
            wp_register_style( 'wpstream-brand', WPSTREAM_PLUGIN_DIR_URL . 'public/css/wpstream-brand.css', array(), filemtime( WPSTREAM_PLUGIN_PATH . 'public/css/wpstream-brand.css' ) );
            wp_enqueue_style( 'wpstream-native-video', plugin_dir_url( __FILE__ ) . 'css/wpstream-native-video.css', array( 'dashicons', 'wpstream-brand' ), filemtime( __DIR__ . '/css/wpstream-native-video.css' ) );
        }
    }
    /** Load source editing assets only on supported WordPress product editors. */
    public static function assets() {
        global $post;
        $screen = get_current_screen();
        if ( ! $screen || 'post' !== $screen->base || ! $post || ! in_array( $post->post_type, array( 'wpstream_product_vod', 'product' ), true ) ) { return; }
        wp_enqueue_media();
        wp_enqueue_style( 'wpstream-native-video', plugin_dir_url( __FILE__ ) . 'css/wpstream-native-video.css', array( 'dashicons', 'wpstream-brand' ), filemtime( __DIR__ . '/css/wpstream-native-video.css' ) );
        wp_enqueue_script( 'wpstream-video-source', plugin_dir_url( __FILE__ ) . 'js/wpstream-video-source.js', array( 'jquery' ), filemtime( __DIR__ . '/js/wpstream-video-source.js' ), true );
        wp_enqueue_script( 'wpstream-native-video', plugin_dir_url( __FILE__ ) . 'js/wpstream-native-video.js', array( 'wpstream-video-source', 'jquery', 'wp-blocks', 'wp-element', 'wp-data', 'wp-block-editor', 'wp-dom-ready', 'wp-plugins', 'wpstream-admin-control' ), filemtime( __DIR__ . '/js/wpstream-native-video.js' ), true );
        wp_localize_script( 'wpstream-native-video', 'wpstreamNativeVideo', array( 'product' => 'product' === $post->post_type, 'block' => use_block_editor_for_post( $post ), 'html' => self::panel( $post ), 'preset' => isset( $_GET['new_video_name'] ) && is_scalar( $_GET['new_video_name'] ) ? sanitize_text_field( wp_unslash( $_GET['new_video_name'] ) ) : '' ) );
    }
    public static function classic_panel( $post ) {
        if ( in_array( $post->post_type, array( 'wpstream_product_vod', 'product' ), true ) && ! use_block_editor_for_post( $post ) ) { echo self::panel( $post ); }
    }
    public static function panel( $post ) {
        global $wpstream_plugin;
        // Both new and existing video editors require a connected account before
        // requesting recordings/quota or offering the source and upload controls.
        $product_type = 'product' === $post->post_type ? wpstream_get_product_type_slug( $post->ID ) : '';
        $video_route = 'wpstream_product_vod' === $post->post_type || 'video_on_demand' === $product_type ||
            ( 'subscription' === $product_type && 'no' === get_post_meta( $post->ID, '_subscript_live_event', true ) ) ||
            'video_on_demand' === ( $_GET['product_type'] ?? '' ) || ! empty( $_GET['new_video_name'] );
        if ( $video_route && ! $wpstream_plugin->wpstream_live_connection->is_connected() ) {
            return '<p class="notice notice-warning wpstream-video-signin-required">' . esc_html__( 'Sign in to your WpStream account to manage this video.', 'wpstream' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=wpstream_onboard' ) ) . '">' . esc_html__( 'Sign in to WpStream', 'wpstream' ) . '</a></p>';
        }
        $product = 'product' === $post->post_type;
        $recordings = $wpstream_plugin->wpstream_live_connection->wpstream_get_videos();
        $recordings = is_array( $recordings ) ? $recordings : array();
        $recording = (string) get_post_meta( $post->ID, $product ? '_movie_url' : 'wpstream_free_video', true );
        if ( ! empty( $_GET['new_video_name'] ) && is_scalar( $_GET['new_video_name'] ) ) { $recording = sanitize_text_field( wp_unslash( $_GET['new_video_name'] ) ); }
        if ( $recording ) { $recordings[$recording] = $recording; }
        $type = (string) get_post_meta( $post->ID, 'wpstream_product_type', true );
        $quota = $wpstream_plugin->quota_manager->get_live_quota_data( 'admin_video_editor' );
        ob_start(); ?>
        <section class="editor-video-panel" aria-label="Video source and preview" <?php if ( $product ) { echo 'hidden'; } ?>>
            <?php echo Wpstream_Commerce_Requirements::render(); ?>
            <?php if ( $product ) { wp_nonce_field( 'wpstream_native_video', 'wpstream_native_video_nonce' ); } ?>
            <div class="editor-video-toolbar"><strong data-video-filename>Choose a video</strong></div>
            <div class="editor-video-picker">
                <?php
                // A saved source opens on its own controls; products keep their recording in the WooCommerce field.
                echo Wpstream_Video_Source_Panel::render( array(
                    'mode'           => '3' === $type ? 'external' : ( $recording ? 'recording' : 'upload' ),
                    'recording'      => $recording,
                    'recordings'     => $recordings,
                    'external'       => get_post_meta( $post->ID, $product ? '_movie_url_external' : 'wpstream_free_video_external', true ),
                    'recording_name' => $product ? '' : 'wpstream_free_video',
                    'external_name'  => 'wpstream_free_video_external',
                    'captions'       => get_post_meta( $post->ID, 'wpstream_closed_captions_file', true ),
                    'captions_name'  => 'wpstream_closed_captions_file',
                ) );
                ?>
                <input type="hidden" name="wpstream_product_type" value="<?php echo '3' === $type ? '3' : '2'; ?>">
            </div>
            <?php foreach ( array( 'wpstream_storage_hours' => 'available_storage_hours', 'wpstream_storage' => 'available_storage_mb', 'wpstream_band' => 'available_data_mb' ) as $input => $key ) { ?><input type="hidden" id="<?php echo esc_attr( $input ); ?>" value="<?php echo esc_attr( $quota[$key] ?? 0 ); ?>"><?php } ?>
        </section>
        <?php return ob_get_clean();
    }
}
