<?php

if (!defined('ABSPATH')) exit; // Exit if accessed directly

if (!function_exists('nsz_get_encryption_keys')) {
    /**
     * Binary AES-256 keys in decryption priority order; the first key is
     * always used for encryption.
     *
     * When NSZ_ENCRYPTION_SALT is defined (same value in every environment),
     * keys derive from it so encrypted values survive database transfers
     * between environments. The WordPress-salt key remains as a decryption
     * fallback for values encrypted before the constant was introduced.
     */
    function nsz_get_encryption_keys() {
        $keys = [];

        if (defined('NSZ_ENCRYPTION_SALT') && is_string(NSZ_ENCRYPTION_SALT) && NSZ_ENCRYPTION_SALT !== '') {
            $keys[] = hash('sha256', NSZ_ENCRYPTION_SALT, true);
        }

        $keys[] = hash('sha256', AUTH_SALT . SECURE_AUTH_SALT, true);

        return $keys;
    }
}

if (!function_exists('nsz_encrypt_value')) {
    function nsz_encrypt_value($value) {
        if (empty($value)) {
            return '';
        }

        $keys = nsz_get_encryption_keys();
        $key = $keys[0];
        $iv = openssl_random_pseudo_bytes(16);
        $encrypted = openssl_encrypt(
                $value,
                'AES-256-CBC',
                $key,
                0,
                $iv
        );

        if ($encrypted === false) {
            return '';
        }

        return base64_encode($iv . $encrypted);
    }
}

if (!function_exists('nsz_decrypt_value')) {
    function nsz_decrypt_value($encrypted_data) {
        if (empty($encrypted_data)) {
            return '';
        }

        $decoded = base64_decode($encrypted_data);
        if ($decoded === false) {
            return '';
        }

        // Verify we have enough data for IV (16 bytes) plus at least 1 byte of encrypted data
        if (strlen($decoded) < 17) {
            return '';
        }

        $iv = substr($decoded, 0, 16);
        // Verify IV length is exactly 16 bytes
        if (strlen($iv) !== 16) {
            return '';
        }

        $encrypted = substr($decoded, 16);

        foreach (nsz_get_encryption_keys() as $key) {
            $decrypted = openssl_decrypt(
                    $encrypted,
                    'AES-256-CBC',
                    $key,
                    0,
                    $iv
            );

            if ($decrypted !== false) {
                return $decrypted;
            }
        }

        return '';
    }
}

if (!function_exists('nsz_obfuscate_string')) {
    function nsz_obfuscate_string($string, $show_start = 4, $show_end = 4) {
        if (empty($string)) {
            return '';
        }

        $length = strlen($string);
        if ($length <= ($show_start + $show_end)) {
            return str_repeat('*', $length);
        }

        $start = substr($string, 0, $show_start);
        $end = substr($string, -$show_end);
        $middle_length = $length - ($show_start + $show_end);

        return $start . str_repeat('*', $middle_length) . $end;
    }
}

function nsz_design_video_field_settings_page() {
    if (!current_user_can('manage_options')) {
        wp_die(__('You do not have sufficient permissions to access this page.'), 403);
    }

    $nsz_cfstream_auth_type_field        = 'nsz_cfstream_auth_type';
    $nsz_cfstream_api_field              = 'nsz_cfstream_api_key';
    $nsz_cfstream_global_api_key_field   = 'nsz_cfstream_global_api_key';
    $nsz_cfstream_account_id_field       = 'nsz_cfstream_account_id';
    $nsz_cfstream_account_email_field    = 'nsz_cfstream_account_email';
    $nsz_cfstream_caption_language_field = 'nsz_cfstream_caption_language';

    // Must stay in sync with get_supported_caption_languages() in
    // class-nsz-acf-field-cloudflare-stream.php — the set of languages
    // Cloudflare Stream supports for AI-generated captions.
    $nsz_cfstream_caption_languages = array(
        'cs' => __( 'Czech', 'cloudflare-stream' ),
        'nl' => __( 'Dutch', 'cloudflare-stream' ),
        'en' => __( 'English', 'cloudflare-stream' ),
        'fr' => __( 'French', 'cloudflare-stream' ),
        'de' => __( 'German', 'cloudflare-stream' ),
        'it' => __( 'Italian', 'cloudflare-stream' ),
        'ja' => __( 'Japanese', 'cloudflare-stream' ),
        'ko' => __( 'Korean', 'cloudflare-stream' ),
        'pl' => __( 'Polish', 'cloudflare-stream' ),
        'pt' => __( 'Portuguese', 'cloudflare-stream' ),
        'ru' => __( 'Russian', 'cloudflare-stream' ),
        'es' => __( 'Spanish', 'cloudflare-stream' ),
    );

    if (isset($_POST['submitted']) && $_POST['submitted'] === 'Y') {
        if (!isset($_POST['nsz_video_settings_nonce']) ||
                !wp_verify_nonce($_POST['nsz_video_settings_nonce'], 'nsz_video_settings_action')) {
            wp_die(__('Security check failed.'), 403);
        }

        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have sufficient permissions to perform this action.'), 403);
        }

        $rate_key = 'nsz_settings_rate_' . get_current_user_id();
        if ( get_transient( $rate_key ) ) {
            wp_die(__('Please wait a few seconds before submitting again.'), 403);
        }

        // Save auth type (plain text, validated against allowed values)
        $allowed_auth_types = array('api_token', 'global_api_key');
        $submitted_auth_type = isset($_POST[$nsz_cfstream_auth_type_field])
            ? sanitize_text_field($_POST[$nsz_cfstream_auth_type_field])
            : 'global_api_key';
        $nsz_cfstream_auth_type_value = in_array($submitted_auth_type, $allowed_auth_types)
            ? $submitted_auth_type
            : 'global_api_key';
        update_option($nsz_cfstream_auth_type_field, $nsz_cfstream_auth_type_value);

        // Save API Token (encrypted)
        $nsz_cfstream_api_value = get_option($nsz_cfstream_api_field, null);
        if (isset($_POST[$nsz_cfstream_api_field]) && !str_contains($_POST[$nsz_cfstream_api_field], '*')) {
            $nsz_cfstream_api_value = nsz_encrypt_value(sanitize_text_field($_POST[$nsz_cfstream_api_field]));
        }
        update_option($nsz_cfstream_api_field, $nsz_cfstream_api_value);

        // Save Global API Key (encrypted)
        $nsz_cfstream_global_api_key_value = get_option($nsz_cfstream_global_api_key_field, null);
        if (isset($_POST[$nsz_cfstream_global_api_key_field]) && !str_contains($_POST[$nsz_cfstream_global_api_key_field], '*')) {
            $nsz_cfstream_global_api_key_value = nsz_encrypt_value(sanitize_text_field($_POST[$nsz_cfstream_global_api_key_field]));
        }
        update_option($nsz_cfstream_global_api_key_field, $nsz_cfstream_global_api_key_value);

        $nsz_cfstream_account_id_value = isset($_POST[$nsz_cfstream_account_id_field])
                ? nsz_encrypt_value(sanitize_text_field($_POST[$nsz_cfstream_account_id_field]))
                : '';
        update_option($nsz_cfstream_account_id_field, $nsz_cfstream_account_id_value);

        $nsz_cfstream_account_email_value = isset($_POST[$nsz_cfstream_account_email_field])
                ? nsz_encrypt_value(sanitize_email($_POST[$nsz_cfstream_account_email_field]))
                : '';
        update_option($nsz_cfstream_account_email_field, $nsz_cfstream_account_email_value);

        // Save caption language (plain text, validated against the supported list)
        $submitted_caption_language = isset($_POST[$nsz_cfstream_caption_language_field])
            ? sanitize_text_field($_POST[$nsz_cfstream_caption_language_field])
            : 'en';
        $nsz_cfstream_caption_language_value = array_key_exists($submitted_caption_language, $nsz_cfstream_caption_languages)
            ? $submitted_caption_language
            : 'en';
        update_option($nsz_cfstream_caption_language_field, $nsz_cfstream_caption_language_value);

        set_transient( $rate_key, true, 5 );

        add_settings_error(
                'nsz_video_settings',
                'nsz_video_settings_updated',
                __('Settings updated successfully.'),
                'updated'
        );
    }

    $nsz_cfstream_auth_type_value       = get_option($nsz_cfstream_auth_type_field, 'global_api_key');
    $nsz_cfstream_api_value             = nsz_decrypt_value(get_option($nsz_cfstream_api_field, ''));
    $nsz_cfstream_global_api_key_value  = nsz_decrypt_value(get_option($nsz_cfstream_global_api_key_field, ''));
    $nsz_cfstream_account_id_value      = nsz_decrypt_value(get_option($nsz_cfstream_account_id_field, ''));
    $nsz_cfstream_account_email_value   = nsz_decrypt_value(get_option($nsz_cfstream_account_email_field, ''));
    $nsz_cfstream_caption_language_value = get_option($nsz_cfstream_caption_language_field, 'en');
    if ( ! array_key_exists( $nsz_cfstream_caption_language_value, $nsz_cfstream_caption_languages ) ) {
        $nsz_cfstream_caption_language_value = 'en';
    }

    $wordmark_url = esc_url(plugins_url('assets/wordmark.svg', __FILE__));

    settings_errors('nsz_video_settings');
    ?>
    <section class="nsz-design-video-admin">
        <header class="nsz-design-video-header">
            <div class="nsz-design-video-container">
                <h1 class="nsz-design-video-header-title">
                    <img src="<?php echo $wordmark_url; ?>" alt="970 Design Wordmark" class="nsz-design-video-wordmark">
                    <?php esc_html_e('Video Field Settings'); ?>
                </h1>
            </div>
        </header>

        <section class="nsz-design-video-container">
            <div class="nsz-design-video-card">
                <form method="post" action="">
                    <?php wp_nonce_field('nsz_video_settings_action', 'nsz_video_settings_nonce'); ?>

                    <h2 class="nsz-design-video-title"><?php esc_html_e('Cloudflare Settings'); ?></h2>

                    <div class="nsz-design-video-row">
                        <div>
                            <label><?php esc_html_e('Authentication Type:'); ?> <span class="required">*</span></label>
                            <label style="margin-right: 1.5rem;">
                                <input
                                    type="radio"
                                    name="<?php echo esc_attr($nsz_cfstream_auth_type_field); ?>"
                                    value="global_api_key"
                                    <?php checked($nsz_cfstream_auth_type_value, 'global_api_key'); ?>
                                >
                                <?php esc_html_e('Global API Key'); ?>
                            </label>
                            <label>
                                <input
                                    type="radio"
                                    name="<?php echo esc_attr($nsz_cfstream_auth_type_field); ?>"
                                    value="api_token"
                                    <?php checked($nsz_cfstream_auth_type_value, 'api_token'); ?>
                                >
                                <?php esc_html_e('API Token (Bearer)'); ?>
                            </label>
                        </div>
                    </div>

                    <div class="nsz-design-video-row" id="row-global-api-key">
                        <div>
                            <label for="<?php echo esc_attr($nsz_cfstream_global_api_key_field); ?>">
                                <?php esc_html_e('Global API Key:'); ?> <span class="required">*</span>
                            </label>
                            <input
                                   type="text"
                                   id="<?php echo esc_attr($nsz_cfstream_global_api_key_field); ?>"
                                   name="<?php echo esc_attr($nsz_cfstream_global_api_key_field); ?>"
                                   value="<?php echo esc_attr(nsz_obfuscate_string($nsz_cfstream_global_api_key_value)); ?>"
                                   size="35">
                            <br><br>
                            <span class="small">
                                <a href="https://developers.cloudflare.com/fundamentals/api/get-started/keys/"
                                   target="_blank"
                                   rel="noopener noreferrer">
                                    <?php esc_html_e('How to find your Global API Key'); ?>
                                </a>
                            </span>
                        </div>
                    </div>

                    <div class="nsz-design-video-row" id="row-api-token">
                        <div>
                            <label for="<?php echo esc_attr($nsz_cfstream_api_field); ?>">
                                <?php esc_html_e('API Token:'); ?> <span class="required">*</span>
                            </label>
                            <input
                                   type="text"
                                   id="<?php echo esc_attr($nsz_cfstream_api_field); ?>"
                                   name="<?php echo esc_attr($nsz_cfstream_api_field); ?>"
                                   value="<?php echo esc_attr(nsz_obfuscate_string($nsz_cfstream_api_value)); ?>"
                                   size="35">
                            <br><br>
                            <span class="small">
                                <a href="https://developers.cloudflare.com/fundamentals/api/get-started/create-token/"
                                   target="_blank"
                                   rel="noopener noreferrer">
                                    <?php esc_html_e('How to create an API Token'); ?>
                                </a>
                            </span>
                        </div>
                    </div>

                    <div class="nsz-design-video-row">
                        <div>
                            <label for="<?php echo esc_attr($nsz_cfstream_account_id_field); ?>">
                                <?php esc_html_e('Account ID:'); ?> <span class="required">*</span>
                            </label>
                            <input required
                                   type="text"
                                   id="<?php echo esc_attr($nsz_cfstream_account_id_field); ?>"
                                   name="<?php echo esc_attr($nsz_cfstream_account_id_field); ?>"
                                   value="<?php echo esc_attr($nsz_cfstream_account_id_value); ?>"
                                   size="35">
                            <br><br>
                            <span class="small">
                                <a href="https://developers.cloudflare.com/fundamentals/setup/find-account-and-zone-ids/"
                                   target="_blank"
                                   rel="noopener noreferrer">
                                    <?php esc_html_e('How to find your Account ID'); ?>
                                </a>
                            </span>
                        </div>
                    </div>

                    <div class="nsz-design-video-row" id="row-account-email">
                        <div>
                            <label for="<?php echo esc_attr($nsz_cfstream_account_email_field); ?>">
                                <?php esc_html_e('Account Email:'); ?> <span class="required">*</span>
                            </label>
                            <input
                                   type="email"
                                   id="<?php echo esc_attr($nsz_cfstream_account_email_field); ?>"
                                   name="<?php echo esc_attr($nsz_cfstream_account_email_field); ?>"
                                   value="<?php echo esc_attr($nsz_cfstream_account_email_value); ?>"
                                   size="35">
                        </div>
                    </div>

                    <div class="nsz-design-video-row">
                        <div>
                            <label for="<?php echo esc_attr($nsz_cfstream_caption_language_field); ?>">
                                <?php esc_html_e('Caption Language:'); ?>
                            </label>
                            <select
                                    id="<?php echo esc_attr($nsz_cfstream_caption_language_field); ?>"
                                    name="<?php echo esc_attr($nsz_cfstream_caption_language_field); ?>">
                                <?php foreach ($nsz_cfstream_caption_languages as $lang_code => $lang_label) : ?>
                                    <option value="<?php echo esc_attr($lang_code); ?>" <?php selected($nsz_cfstream_caption_language_value, $lang_code); ?>>
                                        <?php echo esc_html($lang_label); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <br><br>
                            <span class="small">
                                <?php esc_html_e('The spoken language used for automatically-generated video captions, applied site-wide.'); ?>
                            </span>
                        </div>
                    </div>

                    <footer class="nsz-design-video-footer">
                        <input type="hidden" name="submitted" value="Y">
                        <div class="submit">
                            <input type="submit"
                                   name="Submit"
                                   class="button-primary"
                                   value="<?php esc_attr_e('Save Changes'); ?>" />
                        </div>
                    </footer>
                </form>
            </div>
        </section>
    </section>

    <script>
    (function () {
        function toggleAuthFields() {
            var checked = document.querySelector('input[name="nsz_cfstream_auth_type"]:checked');
            var authType = checked ? checked.value : 'global_api_key';
            var isGlobal = authType === 'global_api_key';

            document.getElementById('row-global-api-key').style.display = isGlobal ? '' : 'none';
            document.getElementById('row-api-token').style.display      = isGlobal ? 'none' : '';
            document.getElementById('row-account-email').style.display  = isGlobal ? '' : 'none';

            document.getElementById('nsz_cfstream_global_api_key').required = isGlobal;
            document.getElementById('nsz_cfstream_api_key').required         = !isGlobal;
            document.getElementById('nsz_cfstream_account_email').required   = isGlobal;
        }

        document.querySelectorAll('input[name="nsz_cfstream_auth_type"]').forEach(function (radio) {
            radio.addEventListener('change', toggleAuthFields);
        });

        toggleAuthFields();
    })();
    </script>
    <?php
}

function nsz_design_video_field_menu_item() {
    add_options_page(
            __('Cloudflare Stream ACF Field Settings'),
            __('Cloudflare Stream ACF Field Settings'),
            'manage_options',
            'nsz_design_video_field_settings',
            'nsz_design_video_field_settings_page'
    );
}

/**
 * The settings page markup relies on field.css (header/card/row styles), but that
 * stylesheet is normally only enqueued by ACF on acf_form()/ACF-admin screens via
 * acf/input/admin_enqueue_scripts — which never fires here. Load it explicitly,
 * scoped to just this page.
 *
 * add_options_page() always produces a hook suffix of "settings_page_{menu_slug}";
 * this is a stable WordPress convention, not something derived dynamically.
 */
function nsz_design_video_field_settings_enqueue_styles( $hook ) {
    if ( $hook !== 'settings_page_nsz_design_video_field_settings' ) {
        return;
    }

    $plugin_data = get_plugin_data( plugin_dir_path( __FILE__ ) . 'nsz-design-video-field.php' );

    wp_enqueue_style(
            'nsz-design-video-field-settings',
            plugins_url( 'acf-cloudflare-stream/assets/css/field.css', __FILE__ ),
            array(),
            $plugin_data['Version'] ?? '1.0'
    );
}

add_action('admin_menu', 'nsz_design_video_field_menu_item');
add_action('admin_enqueue_scripts', 'nsz_design_video_field_settings_enqueue_styles');
