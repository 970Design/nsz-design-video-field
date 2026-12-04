<?php
/**
 * Defines the custom field type class.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * nsz_acf_field_cloudflare_stream class.
 */
class nsz_design_video_field_acf_field_cloudflare_stream extends \acf_field {
    /**
     * Controls field type visibilty in REST requests.
     *
     * @var bool
     */
    public $show_in_rest = true;

    /**
     * Environment values relating to the theme or plugin.
     *
     * @var array $env Plugin or theme context such as 'url' and 'version'.
     */
    private $env;

    /**
     * Constructor.
     */
    public function __construct() {
        /**
         * Field type reference used in PHP and JS code.
         *
         * No spaces. Underscores allowed.
         */
        $this->name = 'cloudflare_stream';

        /**
         * Field type label.
         *
         * For public-facing UI. May contain spaces.
         */
        $this->label = __( 'Cloudflare Stream', 'cloudflare-stream' );

        /**
         * The category the field appears within in the field type picker.
         */
        $this->category = 'content'; // basic | content | choice | relational | jquery | layout | CUSTOM GROUP NAME

        /**
         * Field type Description.
         *
         * For field descriptions. May contain spaces.
         */
        $this->description = __( 'This field uploads videos to Cloudflare Stream and provides manifest URLs, thumbnails and video options.', 'cloudflare-stream' );

        /**
         * Field type Doc URL.
         *
         * For linking to a documentation page. Displayed in the field picker modal.
         */
        $this->doc_url = '';

        /**
         * Field type Tutorial URL.
         *
         * For linking to a tutorial resource. Displayed in the field picker modal.
         */
        $this->tutorial_url = '';

	    /**
	     * Defaults for your custom user-facing settings for this field type.
	     */
	    $this->defaults = array(
		    'default_autoplay' => 0,
		    'default_muted' => 0,
		    'default_controls' => 0,
		    'default_loop' => 0,
			'default_play_scrolled_into_view' => 0,
		    'enable_auto_captions' => 0,
	    );

        /**
         * Strings used in JavaScript code.
         *
         * Allows JS strings to be translated in PHP and loaded in JS via:
         *
         * ```js
         * const errorMessage = acf._e("cloudflare_stream", "error");
         * ```
         */
        $this->l10n = array(
                'error'	=> __( 'Error! Please enter a higher value', 'cloudflare-stream' ),
        );

        $plugin_dir = WP_PLUGIN_DIR . '/nsz-design-video-field/nsz-design-video-field.php';
        $plugin_data = get_plugin_data($plugin_dir);
        $plugin_version = $plugin_data['Version'] ?? '1.0';

        $this->env = array(
                'url'     => plugin_dir_url( __FILE__ ),
                'version' => $plugin_version,
        );

        /**
         * Field type preview image.
         *
         * A preview image for the field type in the picker modal.
         */
        $this->preview_image = $this->env['url'] . '/assets/images/field-preview-custom.png';

        // Register server-side AJAX proxies for Cloudflare API calls.
        add_action( 'wp_ajax_nsz_cfstream_list_videos',      array( $this, 'ajax_list_videos' ) );
        add_action( 'wp_ajax_nsz_cfstream_get_video',        array( $this, 'ajax_get_video' ) );
        add_action( 'wp_ajax_nsz_cfstream_delete_video',     array( $this, 'ajax_delete_video' ) );
        add_action( 'wp_ajax_nsz_cfstream_create_upload_url', array( $this, 'ajax_create_upload_url' ) );
        add_action( 'wp_ajax_nsz_cfstream_generate_captions', array( $this, 'ajax_generate_captions' ) );
        add_action( 'wp_ajax_nsz_cfstream_list_captions',     array( $this, 'ajax_list_captions' ) );
        add_action( 'wp_ajax_nsz_cfstream_delete_caption',    array( $this, 'ajax_delete_caption' ) );
        add_action( 'wp_ajax_nsz_cfstream_upload_caption',    array( $this, 'ajax_upload_caption_file' ) );

        parent::__construct();
    }

    /**
     * Returns the decrypted Cloudflare account ID, validated as a 32-char hex string.
     *
     * Sends a JSON error and exits if the value is missing or malformed.
     *
     * @return string
     */
    private function get_cf_account_id() {
        $account_id = nsz_decrypt_value( get_option( 'nsz_cfstream_account_id', '' ) );
        if ( empty( $account_id ) || ! preg_match( '/^[a-f0-9]{32}$/', $account_id ) ) {
            wp_send_json_error( 'Cloudflare Account ID is not configured or is invalid.', 400 );
        }
        return $account_id;
    }

    /**
     * Returns auth headers array suitable for wp_remote_* calls.
     *
     * @return array
     */
    private function get_cf_auth_headers() {
        $auth_type = get_option( 'nsz_cfstream_auth_type', 'global_api_key' );
        if ( $auth_type === 'api_token' ) {
            return array(
                'Authorization' => 'Bearer ' . nsz_decrypt_value( get_option( 'nsz_cfstream_api_key', '' ) ),
            );
        }
        return array(
            'X-Auth-Email' => nsz_decrypt_value( get_option( 'nsz_cfstream_account_email', '' ) ),
            'X-Auth-Key'   => nsz_decrypt_value( get_option( 'nsz_cfstream_global_api_key', '' ) ),
        );
    }

    /**
     * Performs a Cloudflare Stream API request for the configured account, with auth
     * headers and a standard timeout already applied. Every AJAX proxy method was
     * separately rebuilding this same URL/headers/timeout boilerplate; this is the
     * single place that does it.
     *
     * @param string $method 'GET', 'POST', 'PUT', or 'DELETE'.
     * @param string $path   Appended after the account's /stream base, e.g.
     *                       "/{$video_id}/captions/{$language}". Empty for the
     *                       account's video list itself.
     * @param array  $args   Extra wp_remote_request() args, e.g. 'body' or additional
     *                       'headers' (merged with, not replacing, the auth headers).
     * @return array|WP_Error
     */
    private function cf_request( $method, $path, $args = array() ) {
        $account_id = $this->get_cf_account_id();
        $headers    = $this->get_cf_auth_headers();
        if ( ! empty( $args['headers'] ) ) {
            $headers = array_merge( $headers, $args['headers'] );
        }

        $request_args = array_merge(
            array( 'timeout' => 30 ),
            $args,
            array(
                'method'  => $method,
                'headers' => $headers,
            )
        );

        return wp_remote_request( "https://api.cloudflare.com/client/v4/accounts/{$account_id}/stream{$path}", $request_args );
    }

    /**
     * Rate-limits a cost-incurring AJAX action per user; sends a JSON error and exits
     * if called again within $seconds (guards against double-clicks/rapid retries).
     *
     * @param string $action_key Unique key for the action being throttled.
     * @param int    $seconds    Minimum seconds between calls.
     */
    private function throttle_ajax_action( $action_key, $seconds = 5 ) {
        $transient_key = 'nsz_cfstream_rl_' . md5( $action_key . '_' . get_current_user_id() );
        if ( get_transient( $transient_key ) ) {
            wp_send_json_error( 'Please wait a moment before trying again.', 429 );
        }
        set_transient( $transient_key, true, $seconds );
    }

    /**
     * AJAX proxy: list all videos in the account. Cached briefly since the browse
     * modal and multiple video fields on one screen can all request this at once.
     */
    public function ajax_list_videos() {
        check_ajax_referer( 'nsz_cfstream_ajax', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }

        $this->send_cached_or_fetched_json(
            'nsz_cfstream_cache_video_list',
            30,
            function () {
                return $this->cf_request( 'GET', '' );
            }
        );
    }

    /**
     * AJAX proxy: fetch a single video's details.
     */
    public function ajax_get_video() {
        check_ajax_referer( 'nsz_cfstream_ajax', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }

        $video_id = $this->get_posted_video_id();
        $response = $this->cf_request( 'GET', "/{$video_id}" );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( 'Failed to connect to Cloudflare API.' );
        }

        $this->send_validated_json( $response );
    }

    /**
     * AJAX proxy: delete a video.
     */
    public function ajax_delete_video() {
        check_ajax_referer( 'nsz_cfstream_ajax', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }

        $video_id = $this->get_posted_video_id();
        $this->throttle_ajax_action( 'delete_video_' . $video_id, 5 );
        $response = $this->cf_request( 'DELETE', "/{$video_id}" );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( 'Failed to connect to Cloudflare API.' );
        }

        delete_transient( 'nsz_cfstream_cache_video_list' );
        $this->delete_caption_attachment( $video_id );
        $this->send_validated_json( $response );
    }

    /**
     * AJAX proxy: create a pre-authorized direct upload URL.
     *
     * Returns a short-lived Cloudflare-issued upload URL so the browser can
     * upload directly without ever sending credentials client-side.
     */
    public function ajax_create_upload_url() {
        check_ajax_referer( 'nsz_cfstream_ajax', 'nonce' );
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }
        $this->throttle_ajax_action( 'create_upload_url', 2 );

        $body = array( 'maxDurationSeconds' => 21600 );
        $file_name = sanitize_file_name( $_POST['file_name'] ?? '' );
        if ( ! empty( $file_name ) ) {
            $body['meta'] = array( 'name' => substr( $file_name, 0, 255 ) );
        }

        $response = $this->cf_request( 'POST', '/direct_upload', array(
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => json_encode( $body ),
        ) );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( 'Failed to connect to Cloudflare API.' );
        }

        $this->send_validated_json( $response );
    }

    /**
     * Returns the language codes Cloudflare Stream supports for AI-generated captions.
     *
     * @return string[]
     */
    private function get_supported_caption_languages() {
        return array( 'cs', 'nl', 'en', 'fr', 'de', 'it', 'ja', 'ko', 'pl', 'pt', 'ru', 'es' );
    }

    /**
     * Returns the site-wide spoken-language setting for caption generation.
     *
     * @return string
     */
    private function get_global_caption_language() {
        $language = get_option( 'nsz_cfstream_caption_language', 'en' );
        return in_array( $language, $this->get_supported_caption_languages(), true ) ? $language : 'en';
    }

    /**
     * Validates and returns the posted video_id, or sends a JSON error and exits.
     *
     * @return string
     */
    private function get_posted_video_id() {
        $video_id = sanitize_text_field( $_POST['video_id'] ?? '' );
        if ( empty( $video_id ) || ! preg_match( '/^[a-f0-9]{32}$/', $video_id ) ) {
            wp_send_json_error( 'Invalid video_id', 400 );
        }
        return $video_id;
    }

    /**
     * Validates and returns the posted caption language, or sends a JSON error and exits.
     *
     * @return string
     */
    private function get_posted_caption_language() {
        $language = sanitize_text_field( $_POST['language'] ?? '' );
        if ( ! in_array( $language, $this->get_supported_caption_languages(), true ) ) {
            wp_send_json_error( 'Unsupported caption language', 400 );
        }
        return $language;
    }

    /**
     * AJAX proxy: list the captions associated with a video. Cached briefly since a
     * post with several video fields fires one of these per field on every page load.
     */
    public function ajax_list_captions() {
        check_ajax_referer( 'nsz_cfstream_ajax', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }

        $video_id = $this->get_posted_video_id();
        $this->send_cached_or_fetched_json(
            'nsz_cfstream_cache_captions_' . $video_id,
            15,
            function () use ( $video_id ) {
                return $this->cf_request( 'GET', "/{$video_id}/captions" );
            },
            function ( $decoded ) use ( $video_id ) {
                return $this->attach_caption_file_info( $decoded, $video_id );
            }
        );
    }

    /**
     * AJAX proxy: generate AI speech-to-text captions for a video (must already be
     * readyToStream on Cloudflare's end).
     */
    public function ajax_generate_captions() {
        check_ajax_referer( 'nsz_cfstream_ajax', 'nonce' );
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }

        $video_id = $this->get_posted_video_id();
        $language = $this->get_posted_caption_language();
        $this->throttle_ajax_action( 'generate_captions_' . $video_id . '_' . $language, 10 );

        $response = $this->cf_request( 'POST', "/{$video_id}/captions/{$language}/generate" );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( 'Failed to connect to Cloudflare API.' );
        }

        delete_transient( 'nsz_cfstream_cache_captions_' . $video_id );
        $this->send_validated_json( $response );
    }

    /**
     * AJAX proxy: delete a caption, e.g. before regenerating one that errored.
     */
    public function ajax_delete_caption() {
        check_ajax_referer( 'nsz_cfstream_ajax', 'nonce' );
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }

        $video_id = $this->get_posted_video_id();
        $language = $this->get_posted_caption_language();
        $this->throttle_ajax_action( 'delete_caption_' . $video_id . '_' . $language, 5 );

        $response = $this->cf_request( 'DELETE', "/{$video_id}/captions/{$language}" );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( 'Failed to connect to Cloudflare API.' );
        }

        delete_transient( 'nsz_cfstream_cache_captions_' . $video_id );
        $this->delete_caption_attachment( $video_id );
        $this->send_validated_json( $response );
    }

    /**
     * AJAX proxy: upload a .vtt caption file for a video, in the site-wide caption
     * language. Cloudflare treats this as create-or-replace for that language, so it
     * always takes priority over (and silently replaces) any existing AI-generated
     * caption for the same language — no separate "priority" logic is needed here.
     */
    public function ajax_upload_caption_file() {
        check_ajax_referer( 'nsz_cfstream_ajax', 'nonce' );
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }

        $video_id = $this->get_posted_video_id();
        $post_id  = absint( $_POST['post_id'] ?? 0 );
        if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }
        $this->throttle_ajax_action( 'upload_caption_' . $video_id, 5 );

        if ( empty( $_FILES['file'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ) || $_FILES['file']['error'] !== UPLOAD_ERR_OK ) {
            wp_send_json_error( 'No .vtt file was uploaded.', 400 );
        }

        $max_bytes = 2 * 1024 * 1024; // generous for a text-based .vtt file
        if ( $_FILES['file']['size'] > $max_bytes ) {
            wp_send_json_error( 'The .vtt file is too large (2MB max).', 400 );
        }

        $original_name = sanitize_file_name( $_FILES['file']['name'] );
        if ( strtolower( pathinfo( $original_name, PATHINFO_EXTENSION ) ) !== 'vtt' ) {
            wp_send_json_error( 'Please upload a .vtt caption file.', 400 );
        }

        $contents = file_get_contents( $_FILES['file']['tmp_name'] );
        if ( $contents === false ) {
            wp_send_json_error( 'That file does not look like a valid .vtt caption file.', 400 );
        }

        // A leading UTF-8 BOM is valid per the WebVTT spec (and the default save
        // behavior of several Windows text editors), but isn't whitespace, so it
        // wouldn't be stripped by ltrim() alone — only strip it for this check; the
        // original bytes are still what gets uploaded and stored.
        $content_for_check = preg_replace( '/^\xEF\xBB\xBF/', '', $contents );
        if ( ! str_starts_with( ltrim( $content_for_check ), 'WEBVTT' ) ) {
            wp_send_json_error( 'That file does not look like a valid .vtt caption file.', 400 );
        }

        $language = $this->get_global_caption_language();

        list( $body, $boundary ) = $this->build_multipart_file_body( 'file', $original_name, $contents, 'text/vtt' );

        $response = $this->cf_request( 'PUT', "/{$video_id}/captions/{$language}", array(
            'headers' => array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ),
            'body'    => $body,
        ) );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( 'Failed to connect to Cloudflare API.' );
        }

        delete_transient( 'nsz_cfstream_cache_captions_' . $video_id );
        $this->save_caption_attachment( $video_id, $post_id, $original_name, $contents );
        $this->send_validated_json( $response );
    }

    /**
     * Builds a single-file multipart/form-data request body, since WordPress's HTTP
     * API has no built-in helper for file uploads (unlike curl's -F).
     *
     * @param string $field_name Form field name Cloudflare expects the file under.
     * @param string $filename   Filename to report in the request.
     * @param string $content    Raw file contents.
     * @param string $mime_type  Content-Type for the file part.
     * @return array{0: string, 1: string} [ $body, $boundary ]
     */
    private function build_multipart_file_body( $field_name, $filename, $content, $mime_type ) {
        $boundary = wp_generate_password( 24, false );
        $body  = "--{$boundary}\r\n";
        $body .= "Content-Disposition: form-data; name=\"{$field_name}\"; filename=\"{$filename}\"\r\n";
        $body .= "Content-Type: {$mime_type}\r\n\r\n";
        $body .= $content . "\r\n";
        $body .= "--{$boundary}--\r\n";
        return array( $body, $boundary );
    }

    /**
     * Cloudflare's caption API has no concept of filename, uploader, or upload time —
     * so a copy of the file is kept in the Media Library (keyed to the video via post
     * meta) purely as a papertrail, independent of Cloudflare's own copy. Replaces any
     * previous attachment for this video, so re-uploads don't pile up as orphans.
     */
    private function save_caption_attachment( $video_id, $post_id, $filename, $contents ) {
        $this->delete_caption_attachment( $video_id );

        $upload = wp_upload_bits( $filename, null, $contents );
        if ( ! empty( $upload['error'] ) ) {
            return; // non-fatal: the Cloudflare upload already succeeded without this
        }

        $attachment_id = wp_insert_attachment(
            array(
                'post_mime_type' => 'text/vtt',
                'post_title'     => sanitize_file_name( $filename ),
                'post_status'    => 'inherit',
                'post_parent'    => $post_id,
            ),
            $upload['file']
        );

        if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
            return;
        }

        update_post_meta( $attachment_id, '_nsz_cfstream_video_id', $video_id );

        require_once ABSPATH . 'wp-admin/includes/image.php';
        wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );
    }

    /**
     * Looks up the Media Library attachment (if any) tracking the currently uploaded
     * caption file for a video. Returns 0 if none exists (e.g. the active caption is
     * AI-generated, or no caption exists at all).
     *
     * @return int
     */
    private function get_caption_attachment_id( $video_id ) {
        $existing = get_posts(
            array(
                'post_type'      => 'attachment',
                'posts_per_page' => 1,
                'meta_key'       => '_nsz_cfstream_video_id',
                'meta_value'     => $video_id,
                'fields'         => 'ids',
            )
        );
        return $existing ? (int) $existing[0] : 0;
    }

    /**
     * Deletes the Media Library attachment (if any) tracking a video's uploaded
     * caption file. Called before a replacement upload, when a caption is removed, and
     * when its video is deleted, so none are left orphaned.
     */
    private function delete_caption_attachment( $video_id ) {
        $attachment_id = $this->get_caption_attachment_id( $video_id );
        if ( $attachment_id ) {
            wp_delete_attachment( $attachment_id, true );
        }
    }

    /**
     * Merges papertrail info (filename, relative upload time) from the Media Library
     * into the non-generated caption in a list_captions response, since Cloudflare's
     * own API has no concept of either.
     */
    private function attach_caption_file_info( $decoded, $video_id ) {
        if ( empty( $decoded->success ) || empty( $decoded->result ) || ! is_array( $decoded->result ) ) {
            return $decoded;
        }

        $attachment_id = $this->get_caption_attachment_id( $video_id );
        if ( ! $attachment_id ) {
            return $decoded;
        }

        $attachment = get_post( $attachment_id );
        if ( ! $attachment ) {
            return $decoded;
        }

        $file_info = array(
            'filename' => get_the_title( $attachment ),
            'ago'      => human_time_diff( get_post_time( 'U', true, $attachment ) ),
            'url'      => wp_get_attachment_url( $attachment_id ),
        );

        foreach ( $decoded->result as $caption ) {
            if ( empty( $caption->generated ) ) {
                $caption->file = $file_info;
            }
        }

        return $decoded;
    }

    /**
     * Validate that a wp_remote response contains valid JSON and send it.
     *
     * @param array $response A wp_remote_* response array.
     */
    private function send_validated_json( $response ) {
        $body = wp_remote_retrieve_body( $response );

        // Some Cloudflare endpoints (e.g. video delete) return a 2xx with a genuinely
        // empty body on success, rather than the usual {result,success,...} envelope —
        // without this, a successful deletion was misreported as an API error.
        if ( $body === '' ) {
            $code = wp_remote_retrieve_response_code( $response );
            if ( $code >= 200 && $code < 300 ) {
                wp_send_json( array( 'success' => true, 'result' => null, 'errors' => array(), 'messages' => array() ) );
            }
            wp_send_json_error( 'Empty response from Cloudflare API.' );
        }

        $decoded = json_decode( $body );

        if ( $decoded === null && json_last_error() !== JSON_ERROR_NONE ) {
            wp_send_json_error( 'Invalid response from Cloudflare API.' );
        }

        wp_send_json( $decoded );
    }

    /**
     * Serves a cached response for $cache_key if present, otherwise calls $fetch()
     * (a wp_remote_* request), optionally runs $transform over the decoded result,
     * caches it for $ttl seconds, and sends it. Used for read-heavy, account-wide
     * endpoints hit repeatedly in a short window (e.g. multiple video fields on one
     * screen, or reopening the browse modal).
     *
     * @param string        $cache_key Transient key.
     * @param int           $ttl       Cache lifetime in seconds.
     * @param callable      $fetch     Returns a wp_remote_* response array.
     * @param callable|null $transform Optional. Receives/returns the decoded response,
     *                                 applied before caching (e.g. to merge in local data
     *                                 Cloudflare's own response doesn't have).
     */
    private function send_cached_or_fetched_json( $cache_key, $ttl, $fetch, $transform = null ) {
        $cached = get_transient( $cache_key );
        if ( false !== $cached ) {
            wp_send_json( $cached );
        }

        $response = $fetch();
        if ( is_wp_error( $response ) ) {
            wp_send_json_error( 'Failed to connect to Cloudflare API.' );
        }

        $body    = wp_remote_retrieve_body( $response );
        $decoded = json_decode( $body );

        if ( $decoded === null && json_last_error() !== JSON_ERROR_NONE ) {
            wp_send_json_error( 'Invalid response from Cloudflare API.' );
        }

        if ( $transform ) {
            $decoded = $transform( $decoded );
        }

        set_transient( $cache_key, $decoded, $ttl );
        wp_send_json( $decoded );
    }

    /**
     * Settings to display when users configure a field of this type.
     *
     * These settings appear on the ACF "Edit Field Group" admin page when
     * setting up the field.
     *
     * @param array $field
     * @return void
     */
    public function render_field_settings( $field ) {
        /*
         * Repeat for each setting you wish to display for this field type.
         */

	    acf_render_field_setting(
		    $field,
		    array(
			    'label'			=> __( 'Hide File Info','cloudflare-stream' ),
			    'instructions'	=> __( 'Hide the detailed file information.','cloudflare-stream' ),
			    'type'			=> 'true_false',
			    'name'			=> 'hide_file_info',
		    )
	    );

        acf_render_field_setting(
                $field,
                array(
                        'label'			=> __( 'Hide Options','cloudflare-stream' ),
                        'instructions'	=> __( 'Hide the video player options.','cloudflare-stream' ),
                        'type'			=> 'true_false',
                        'name'			=> 'hide_options',
                )
        );

	    // Default video player options (only visible when hide_options is not checked)
	    acf_render_field_setting(
		    $field,
		    array(
			    'label'			=> __( 'Default: Autoplay','cloudflare-stream' ),
			    'instructions'	=> __( 'Set autoplay as default for new videos. Note: Autoplay will automatically enable muted.','cloudflare-stream' ),
			    'type'			=> 'true_false',
			    'name'			=> 'default_autoplay',
			    'ui'            => 1,
			    'conditional_logic' => array(
				    array(
					    array(
						    'field' => 'hide_options',
						    'operator' => '!=',
						    'value' => '1',
					    ),
				    ),
			    ),
		    )
	    );

	    acf_render_field_setting(
		    $field,
		    array(
			    'label'			=> __( 'Default: Muted','cloudflare-stream' ),
			    'instructions'	=> __( 'Set muted as default for new videos.','cloudflare-stream' ),
			    'type'			=> 'true_false',
			    'name'			=> 'default_muted',
			    'ui'            => 1,
			    'conditional_logic' => array(
				    array(
					    array(
						    'field' => 'hide_options',
						    'operator' => '!=',
						    'value' => '1',
					    ),
				    ),
			    ),
		    )
	    );

	    acf_render_field_setting(
		    $field,
		    array(
			    'label'			=> __( 'Default: Controls','cloudflare-stream' ),
			    'instructions'	=> __( 'Set controls as default for new videos.','cloudflare-stream' ),
			    'type'			=> 'true_false',
			    'name'			=> 'default_controls',
			    'ui'            => 1,
			    'conditional_logic' => array(
				    array(
					    array(
						    'field' => 'hide_options',
						    'operator' => '!=',
						    'value' => '1',
					    ),
				    ),
			    ),
		    )
	    );

	    acf_render_field_setting(
		    $field,
		    array(
			    'label'			=> __( 'Default: Loop','cloudflare-stream' ),
			    'instructions'	=> __( 'Set loop as default for new videos.','cloudflare-stream' ),
			    'type'			=> 'true_false',
			    'name'			=> 'default_loop',
			    'ui'            => 1,
			    'conditional_logic' => array(
				    array(
					    array(
						    'field' => 'hide_options',
						    'operator' => '!=',
						    'value' => '1',
					    ),
				    ),
			    ),
		    )
	    );

	    acf_render_field_setting(
		    $field,
		    array(
			    'label'			=> __( 'Enable Automatic Captions','cloudflare-stream' ),
			    'instructions'	=> __( 'Automatically generate captions via Cloudflare Stream\'s AI speech-to-text as soon as a new video finishes uploading. A "Generate Captions" button is also always available on uploaded videos. The spoken language is configured site-wide on the 970 Design Video Field settings page.','cloudflare-stream' ),
			    'type'			=> 'true_false',
			    'name'			=> 'enable_auto_captions',
			    'ui'            => 1,
		    )
	    );

        // To render field settings on other tabs in ACF 6.0+:
        // https://www.advancedcustomfields.com/resources/adding-custom-settings-fields/#moving-field-setting
    }

    /**
     * HTML content to show when a publisher edits the field on the edit screen.
     *
     * @param array $field The field settings and values.
     * @return void
     */
	public function render_field( $field ) {
		$auth_type  = get_option('nsz_cfstream_auth_type', 'global_api_key');
		$account_id = nsz_decrypt_value(get_option('nsz_cfstream_account_id', ''));

		if ($auth_type === 'api_token') {
			$credentials_valid = nsz_decrypt_value(get_option('nsz_cfstream_api_key', '')) && $account_id;
		} else {
			$credentials_valid = nsz_decrypt_value(get_option('nsz_cfstream_global_api_key', ''))
				&& $account_id
				&& nsz_decrypt_value(get_option('nsz_cfstream_account_email', ''));
		}

		if ($credentials_valid) {
			$hls = $field['value']['hls'] ?? '';
			$dash = $field['value']['dash'] ?? '';
			$thumbnail = $field['value']['thumbnail'] ?? '';
			$preview = $field['value']['preview'] ?? '';
			$filename = $field['value']['filename'] ?? '';

			// Use default values if no value is set yet
			$is_new_video = empty($field['value']['hls']) && empty($field['value']['dash']);

			if ($is_new_video) {
				// Apply defaults for new videos
				$default_autoplay = $field['default_autoplay'] ?? 0;
				$default_muted = $field['default_muted'] ?? 0;
				$default_controls = $field['default_controls'] ?? 1;
				$default_loop = $field['default_loop'] ?? 0;
				$default_play_scrolled_into_view = $field['default_play_scrolled_into_view'] ?? 0;

				// If autoplay is default, force muted to be true
				if ($default_autoplay) {
					$default_muted = 1;
				}

				$muted = $default_muted;
				$autoplay = $default_autoplay;
				$controls = $default_controls;
				$loop = $default_loop;
				$play_scrolled_into_view = $default_play_scrolled_into_view;
			} else {
				// Use saved values for existing videos
				$autoplay = $field['value']['autoplay'] ?? false;
				$controls = $field['value']['controls'] ?? false;
				$play_scrolled_into_view = $field['value']['play_scrolled_into_view'] ?? false;

				if($play_scrolled_into_view) {
					$loop = true;
					$muted = true;
				} else {
					$loop = $field['value']['loop'] ?? false;
					$muted = $field['value']['muted'] ?? false;
				}
			}

			$hide_options = $field['hide_options'] ?? false;
			$hide_file_info = $field['hide_file_info'] ?? false;

			$enable_auto_captions = $field['enable_auto_captions'] ?? 0;
			$caption_language = $this->get_global_caption_language();

			$is_video_uploaded = false;
			if ($hls || $dash || $thumbnail || $preview) {
				$is_video_uploaded = true;
			}
			?>

			<div class="cloudflare-stream-wrapper" data-enable-auto-captions="<?php echo $enable_auto_captions ? 1 : 0; ?>" data-caption-language="<?php echo esc_attr($caption_language); ?>">

				<div class="wrap-upper-nav">
					<div class="wrap-browse-field">
						<button class="nsz-cloudflare-stream-browse-modal button-primary">Browse Existing Videos</button>
						<dialog class="nsz-cloudflare-stream-modal">
							<div class="nsz-cloudflare-stream-modal-listing">

							</div>
							<form method="dialog">
								<button class="nsz-cloudflare-stream-close-modal button-primary">Close</button>
							</form>
						</dialog>
					</div>

					<?php if ($is_video_uploaded) : ?>
						<div class="wrap-item cloudflare-video-clear-wrapper">
							<button class="nsz-cloudflare-stream-clear-video button-primary" type="button">Clear Video</button>
						</div>
					<?php endif; ?>
				</div>

				<div class="wrap-upload-field <?php if (!$is_video_uploaded) : ?> active <?php endif; ?>">
					<div class="acf-label">
						<label for="nsz-cloudflare-stream-file">Choose a video to upload:</label>
					</div>
					<div class="acf-input">
						<input
								type="file"
								class="nsz-cloudflare-stream-file"
								id="nsz-cloudflare-stream-file"
								name="<?php echo esc_attr($field['name']) ?>[filename]"
								value=""
						/>
					</div>
				</div>

				<div class="cloudflare-stream-progress-wrap">
					<span>Uploading to Cloudflare... </span>
					<progress class="cloudflare-stream-progress-bar" value="0" max="100"></progress>
				</div>

				<div class="cloudflare-stream-success"> </div>

				<div class="cloudflare-stream-error"> </div>

				<div class="cloudflare-video-details <?php if ($is_video_uploaded) : ?> active <?php endif; ?>">

					<h4><span class="data-filename-display"><?php echo esc_html($filename); ?></span> Details:</h4>

					<div class="cloudflare-video-details-info">
						<div class="wrap-item wrap-thumbnail">
							<img class="cloudflare-video-thumbnail-preview" src="<?php echo esc_url($thumbnail); ?>" />
						</div>

						<input class="data-filename" type="hidden" name="<?php echo esc_attr($field['name']) ?>[filename]" value="<?php echo esc_attr($filename); ?>" />

						<div class="cloudflare-video-details-options">

							<?php if (!$hide_options) : ?>
								<div class="cloudflare-video-details-option-holder">
									<div class="wrap-item">
										<div class="acf-label"><label>Muted</label></div>
										<input type="hidden" name="<?php echo esc_attr($field['name']) ?>[muted]" value="0" />
										<input type="checkbox" class="data-muted" name="<?php echo esc_attr($field['name']) ?>[muted]" value="1" <?php if ($muted) : ?> checked <?php endif; ?> />
									</div>
									<div class="wrap-item">
										<div class="acf-label"><label>Autoplay</label></div>
										<input type="hidden" name="<?php echo esc_attr($field['name']) ?>[autoplay]" value="0" />
										<input type="checkbox" class="data-autoplay" name="<?php echo esc_attr($field['name']) ?>[autoplay]" value="1" <?php if ($autoplay) : ?> checked <?php endif; ?> />
									</div>
									<div class="wrap-item">
										<div class="acf-label"><label>Loop</label></div>
										<input type="hidden" name="<?php echo esc_attr($field['name']) ?>[loop]" value="0" />
										<input type="checkbox" class="data-loop" name="<?php echo esc_attr($field['name']) ?>[loop]" value="1" <?php if ($loop) : ?> checked <?php endif; ?> />
									</div>
									<div class="wrap-item">
										<div class="acf-label"><label>Controls</label></div>
										<input type="hidden" name="<?php echo esc_attr($field['name']) ?>[controls]" value="0" />
										<input type="checkbox" class="data-controls" name="<?php echo esc_attr($field['name']) ?>[controls]" value="1" <?php if ($controls) : ?> checked <?php endif; ?> />
									</div>
									<div class="wrap-item">
										<div class="acf-label"><label>Play when scrolled into view</label></div>
										<input type="hidden" name="<?php echo esc_attr($field['name']) ?>[play_scrolled_into_view]" value="0" />
										<input type="checkbox" class="data-play-scrolled-into-view" name="<?php echo esc_attr($field['name']) ?>[play_scrolled_into_view]" value="1" <?php if ($play_scrolled_into_view) : ?> checked <?php endif; ?> />
									</div>

								</div>
							<?php endif; ?>

							<?php if (!$hide_file_info) : ?>
								<div class="cloudflare-video-details-item-holder">
									<div class="wrap-item wrap-hls">
										<div class="acf-label"><label>HLS Manifest</label></div>
										<input  class="data-hls" type="text" name="<?php echo esc_attr($field['name']) ?>[hls]" value="<?php echo esc_attr($hls); ?>"/>
									</div>

									<div class="wrap-item wrap-dash">
										<div class="acf-label"><label>Dash Manifest</label></div>
										<input  class="data-dash" type="text" name="<?php echo esc_attr($field['name']) ?>[dash]" value="<?php echo esc_attr($dash); ?>" />
									</div>

									<div class="wrap-item wrap-thumbnail">
										<div class="acf-label"><label>Thumbnail</label></div>
										<input class="data-thumbnail" type="text" name="<?php echo esc_attr($field['name']) ?>[thumbnail]" value="<?php echo esc_attr($thumbnail); ?>" />
									</div>

									<div class="wrap-item wrap-preview">
										<div class="acf-label"> <label>Preview</label></div>
										<input class="data-preview" type="text" name="<?php echo esc_attr($field['name']) ?>[preview]" value="<?php echo esc_attr($preview); ?>" />
									</div>
								</div>
							<?php endif; ?>
						</div>
					</div>

					<div class="cloudflare-video-captions">
						<h4>Video Captions</h4>

						<div class="cloudflare-video-captions-action">
							<button class="nsz-cloudflare-stream-generate-captions button-primary" type="button">Generate Captions</button>

							<label class="nsz-cloudflare-stream-upload-caption-label button-primary">
								Upload .vtt File
								<input
										type="file"
										class="nsz-cloudflare-stream-upload-caption"
										accept=".vtt,text/vtt"
								/>
							</label>

							<button class="nsz-cloudflare-stream-remove-caption button-primary" type="button" style="display:none;">Remove Captions</button>

							<span class="spinner cloudflare-stream-captions-spinner" aria-hidden="true"></span>

							<span class="cloudflare-stream-captions-status" role="status" aria-live="polite"></span>
						</div>
					</div>

				</div>

			</div>

			<?php

		} else {
			echo '<p>Cloudflare Stream API Key, Account ID, and Account Email must be set in the 970 Design Video Field settings page.</p>';
		}


	}

    /**
     * Sanitize field values before they are saved to the database.
     *
     * @param mixed $value The field value.
     * @param int $post_id The post ID.
     * @param array $field The field array.
     * @return mixed
     */
    public function update_value( $value, $post_id, $field ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }

        // Sanitize URLs.
        $value['hls']       = isset( $value['hls'] )       ? esc_url_raw( $value['hls'] )       : '';
        $value['dash']      = isset( $value['dash'] )      ? esc_url_raw( $value['dash'] )      : '';
        $value['thumbnail'] = isset( $value['thumbnail'] ) ? esc_url_raw( $value['thumbnail'] ) : '';
        $value['preview']   = isset( $value['preview'] )   ? esc_url_raw( $value['preview'] )   : '';

        // Sanitize text.
        $value['filename'] = isset( $value['filename'] ) ? sanitize_text_field( $value['filename'] ) : '';

        // Normalize boolean options to '0' or '1'.
        foreach ( array( 'autoplay', 'muted', 'controls', 'loop', 'play_scrolled_into_view' ) as $opt ) {
            $value[ $opt ] = empty( $value[ $opt ] ) ? '0' : '1';
        }

        // Force loop and muted when play_scrolled_into_view is enabled.
        if ( $value['play_scrolled_into_view'] === '1' ) {
            $value['loop']  = '1';
            $value['muted'] = '1';
        }

        return $value;
    }

    /**
     * Enqueues CSS and JavaScript needed by HTML in the render_field() method.
     *
     * Callback for admin_enqueue_script.
     *
     * @return void
     */
    public function input_admin_enqueue_scripts() {
        $url  = plugin_dir_url( __FILE__ );
        $dir  = plugin_dir_path( __FILE__ );
        // Busts the browser cache on every file edit during development, rather than
        // only on a plugin version bump — static asset changes were otherwise served
        // stale until a hard refresh.
        $js_version  = filemtime( $dir . 'assets/js/field.js' );
        $css_version = filemtime( $dir . 'assets/css/field.css' );

        wp_register_script(
                'nsz-cloudflare-stream',
                "{$url}assets/js/field.js",
                array( 'acf-input' ),
                $js_version
        );

        wp_register_style(
                'nsz-cloudflare-stream',
                "{$url}assets/css/field.css",
                array( 'acf-input' ),
                $css_version
        );

        wp_enqueue_script( 'nsz-cloudflare-stream' );
        wp_enqueue_style( 'nsz-cloudflare-stream' );

        // No credentials are passed to the browser — all Cloudflare API calls are
        // proxied through WP AJAX. Uploads use a server-issued direct upload URL.
        $params = array(
                'nonce' => wp_create_nonce( 'nsz_cfstream_ajax' ),
        );

        wp_localize_script( 'nsz-cloudflare-stream', 'nsz_cloudflare_stream', $params );
    }
}
