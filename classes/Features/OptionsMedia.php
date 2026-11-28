<?php

namespace AskTheOrigin\Features;

use AskTheOrigin\Helpers\PasswordEncryption;

defined('ABSPATH') || exit;

/** Manage native Media settings, configuration precedence and encrypted saved credentials. */
final class OptionsMedia
{
    /** @var string Site option and settings-section identifier. */
    public const string OPTION_NAME = 'ask_the_origin';

    /** @var array<string,string> Option fields mapped to their configuration constant names. */
    private const array CONFIG_CONSTANTS = [
        'enabled' => 'ASK_THE_ORIGIN_ENABLED',
        'url' => 'ASK_THE_ORIGIN_URL',
        'username' => 'ASK_THE_ORIGIN_USERNAME',
        'password' => 'ASK_THE_ORIGIN_PASSWORD',
    ];

    /** @var self|null Shared settings feature for this request. */
    private static ?OptionsMedia $instance = null;

    /** @var array<string,mixed>|null Exact first-pass result eligible for Core's immediate add-option pass. */
    private ?array $pendingPasswordAdd = null;

    /** Register native settings initialization for the shared settings feature. */
    private function __construct()
    {
        add_action('admin_init', [$this, 'addSettings']);
    }

    /**
     * Obtain the request's shared settings feature.
     *
     * @return self Shared settings instance.
     */
    public static function getInstance(): OptionsMedia
    {
        return self::$instance ??= new self();
    }

    /**
     * Apply saved settings, constant overrides and the options filter in that order.
     *
     * @return array{enabled:bool,url:mixed,username:mixed,password:mixed,...} Options awaiting field validation.
     */
    public function getOptions(): array
    {
        return $this->resolveOptions();
    }

    /**
     * Resolve configuration, optionally testing whether a saved enabled value survives the options filter.
     *
     * @param boolean|null $enabled Candidate saved status for code-control detection, or null for normal resolution.
     * @return array{enabled:bool,url:mixed,username:mixed,password:mixed,...} Effective configuration.
     */
    private function resolveOptions(?bool $enabled = null): array
    {
        $options = get_option(self::OPTION_NAME, []);
        $options = is_array($options) ? $options : [];
        if (!defined('ASK_THE_ORIGIN_PASSWORD') && array_key_exists('password', $options)) {
            $options['password'] = PasswordEncryption::decrypt($options['password']);
        }
        foreach (self::CONFIG_CONSTANTS as $name => $constant) {
            if (defined($constant)) {
                $options[$name] = constant($constant);
            }
        }
        if ($enabled !== null) {
            $options['enabled'] = $enabled;
        }
        $options = apply_filters('ask_the_origin_options', $options);
        $options = is_array($options) ? $options : [];
        $options = wp_parse_args($options, ['enabled' => false, 'url' => '', 'username' => '', 'password' => '']);
        $options['enabled'] = in_array($options['enabled'], [true, 1, '1'], true);
        return $options;
    }

    /**
     * Check whether both saved status values remain effective without overriding configuration code.
     *
     * @return boolean Whether a site administrator can change the effective status through saved settings.
     */
    public function canToggleEnabled(): bool
    {
        if (defined('ASK_THE_ORIGIN_ENABLED')) {
            return false;
        }
        return !has_filter('ask_the_origin_options')
            || (!$this->resolveOptions(false)['enabled'] && $this->resolveOptions(true)['enabled']);
    }

    /**
     * Persist only a validated status, leaving all other saved fields and encrypted credentials intact.
     *
     * The caller must check permissions and intent before calling this method.
     *
     * @param boolean $enabled Explicit desired state, not a blind inversion of the current state.
     * @return boolean Whether the requested status was saved and became effective.
     */
    public function setEnabled(bool $enabled): bool
    {
        if (!$this->canToggleEnabled()) {
            return false;
        }
        $previous = get_option(self::OPTION_NAME, []);
        $previous = is_array($previous) ? $previous : [];
        $next = array_replace($previous, ['enabled' => $enabled]);
        // This status-only write must not run the full-form sanitizer over opaque saved credentials.
        $callback = [$this, 'sanitizeOptions'];
        $priority = has_filter('sanitize_option_' . self::OPTION_NAME, $callback);
        if ($priority !== false) {
            remove_filter('sanitize_option_' . self::OPTION_NAME, $callback, $priority);
        }
        try {
            update_option(self::OPTION_NAME, $next);
            if (get_option(self::OPTION_NAME, []) !== $next || $this->getOptions()['enabled'] !== $enabled) {
                update_option(self::OPTION_NAME, $previous);
                return false;
            }
        } finally {
            if ($priority !== false) {
                add_filter('sanitize_option_' . self::OPTION_NAME, $callback, $priority);
            }
        }
        return true;
    }

    /**
     * Register the Settings API sanitizer and fields on WordPress's Media settings screen.
     *
     * @return void
     */
    public function addSettings(): void
    {
        // Match Core's Media settings capability filter rather than inventing a separate permission boundary.
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        $capability = apply_filters('option_page_capability_media', 'manage_options');
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        if (is_string($capability) && $capability !== '' && current_user_can($capability)) {
            // Prevent Core's update-to-add fallback from sanitizing a rejected first save twice.
            add_option(self::OPTION_NAME, [], '', false);
        }
        register_setting('media', self::OPTION_NAME, [
            'type' => 'array',
            'sanitize_callback' => [$this, 'sanitizeOptions'],
        ]);
        add_settings_section(
            self::OPTION_NAME,
            __('Ask the Origin – Remote Media Proxy', 'ask-the-origin-remote-media-proxy'),
            $this->renderDescription(...),
            'media'
        );
        $fields = [
            'enabled' => [
                'label' => __('Status', 'ask-the-origin-remote-media-proxy'),
                'type' => 'checkbox',
            ],
            'url' => [
                'label' => __('Remote site URL', 'ask-the-origin-remote-media-proxy'),
                'type' => 'url',
                'placeholder' => preg_replace('#^(https?://)#i', '$1example.', home_url()),
            ],
            'username' => [
                'label' => __('Basic Auth username', 'ask-the-origin-remote-media-proxy'),
                'type' => 'text',
                'placeholder' => __('Optional username', 'ask-the-origin-remote-media-proxy'),
            ],
            'password' => [
                'label' => __('Basic Auth password', 'ask-the-origin-remote-media-proxy'),
                'type' => 'password',
                'placeholder' => __('Optional password', 'ask-the-origin-remote-media-proxy'),
            ],
        ];
        foreach ($fields as $name => $field) {
            $id = self::OPTION_NAME . '_' . $name;
            $args = array_merge($field, ['name' => $name]);
            if ($name !== 'enabled') {
                $args['label_for'] = $id;
            }
            add_settings_field($id, $field['label'], $this->renderField(...), 'media', self::OPTION_NAME, $args);
        }
    }

    /**
     * Validate submitted settings without overwriting locked fields or saving unsafe or unreadable credentials.
     *
     * @param mixed $input Submitted settings or an already sanitized value from the Settings API.
     * @return array<string,mixed> Persistable settings, or unchanged prior settings when validation fails.
     */
    public function sanitizeOptions(mixed $input): array
    {
        // Eligibility is request-local and one-time: any sanitization consumes the preceding pass.
        $pendingPasswordAdd = $this->pendingPasswordAdd;
        $this->pendingPasswordAdd = null;
        $missing = new \stdClass();
        $storedOptions = get_option(self::OPTION_NAME, $missing);
        $optionMissing = $storedOptions === $missing;
        $previousOptions = is_array($storedOptions) ? $storedOptions : [];
        $input = is_array($input) ? $input : [];
        foreach (self::CONFIG_CONSTANTS as $name => $constant) {
            if (defined($constant)) {
                unset($input[$name]); // Ignore locked fields even in a crafted form submission.
                if ($name === 'password') {
                    unset($input['remove_password']);
                }
            }
        }
        $url = isset($input['url']) && is_string($input['url']) ? trim($input['url']) : '';
        if ($url !== '' && !$this->isValidUrl($url)) {
            add_settings_error(
                self::OPTION_NAME,
                'ask_the_origin_url',
                __(
                    'Use an HTTP or HTTPS site URL without credentials, query or fragment. Settings were unchanged.',
                    'ask-the-origin-remote-media-proxy'
                )
            );
            return $previousOptions;
        }
        $username = isset($input['username']) && is_string($input['username'])
            ? sanitize_text_field($input['username']) : '';
        $candidateUrl = defined('ASK_THE_ORIGIN_URL') ? constant('ASK_THE_ORIGIN_URL') : $url;
        $candidateUsername = defined('ASK_THE_ORIGIN_USERNAME')
            ? constant('ASK_THE_ORIGIN_USERNAME') : $username;
        if (
            is_string($candidateUrl) && is_string($candidateUsername) && $candidateUsername !== ''
            && wp_parse_url($candidateUrl, PHP_URL_SCHEME) !== 'https'
        ) {
            add_settings_error(
                self::OPTION_NAME,
                'ask_the_origin_https_basic_auth',
                __(
                    'Basic Auth requires HTTPS. Use an HTTPS URL or remove the username. Settings were unchanged.',
                    'ask-the-origin-remote-media-proxy'
                )
            );
            return $previousOptions;
        }
        $options = $previousOptions;
        $options['enabled'] = in_array($input['enabled'] ?? false, [true, 1, '1'], true);
        $options['url'] = rtrim($url, '/');
        $options['username'] = $username;
        try {
            $generatedPassword = $this->applyPasswordChange(
                $options,
                $input,
                $optionMissing ? $pendingPasswordAdd : null
            );
        } catch (\InvalidArgumentException) {
            add_settings_error(
                self::OPTION_NAME,
                'ask_the_origin_password_change',
                __(
                    'The password change was invalid. Plugin settings were not changed.',
                    'ask-the-origin-remote-media-proxy'
                )
            );
            return $previousOptions;
        } catch (\Throwable) {
            add_settings_error(
                self::OPTION_NAME,
                'ask_the_origin_password',
                __(
                    'Password encryption failed. Check WordPress keys and Sodium; plugin settings were not changed.',
                    'ask-the-origin-remote-media-proxy'
                )
            );
            return $previousOptions;
        }
        foreach (self::CONFIG_CONSTANTS as $name => $constant) {
            if (defined($constant)) {
                if (array_key_exists($name, $previousOptions)) {
                    $options[$name] = $previousOptions[$name];
                } else {
                    unset($options[$name]);
                }
            }
        }
        if ($optionMissing && $generatedPassword) {
            $this->pendingPasswordAdd = $options;
        }
        return $options;
    }

    /**
     * Preserve, remove or replace the saved password without disclosing the previous value.
     *
     * @param array<string,mixed>      $options            Persistable options initialized from raw prior storage.
     * @param array<string,mixed>      $input              Submitted fields after locked values were removed.
     * @param array<string,mixed>|null $pendingPasswordAdd Exact preceding result allowed for a missing option.
     * @return boolean Whether this pass generated a new envelope eligible for Core's add-option pass.
     * @throws \InvalidArgumentException If password controls conflict or have unsupported types.
     * @throws \RuntimeException If password encryption is unavailable.
     * @throws \Random\RandomException If secure nonce generation fails.
     * @throws \SodiumException If password encryption fails.
     */
    private function applyPasswordChange(array &$options, array $input, ?array $pendingPasswordAdd): bool
    {
        if (defined('ASK_THE_ORIGIN_PASSWORD')) {
            return false;
        }
        $remove = false;
        if (array_key_exists('remove_password', $input)) {
            if ($input['remove_password'] !== '1') {
                throw new \InvalidArgumentException('Invalid remove-password control.');
            }
            $remove = true;
        }
        if (!array_key_exists('password', $input)) {
            if ($remove) {
                unset($options['password']);
            }
            return false;
        }
        $password = $input['password'];
        if (is_array($password)) {
            if ($pendingPasswordAdd === null || $input !== $pendingPasswordAdd) {
                throw new \InvalidArgumentException('Invalid password envelope input.');
            }
            $options['password'] = $password;
            return false;
        }
        if (!is_string($password)) {
            throw new \InvalidArgumentException('Invalid password input.');
        }
        if ($password !== '' && $remove) {
            throw new \InvalidArgumentException('Conflicting password controls.');
        }
        if ($remove) {
            unset($options['password']);
        } elseif ($password !== '') {
            $options['password'] = PasswordEncryption::encrypt($password);
            return true;
        }
        return false;
    }

    /**
     * Require an HTTP(S) source URL without embedded credentials, query strings or unsafe bytes.
     *
     * @param string $url Candidate source site URL.
     * @return boolean Whether the URL satisfies configuration syntax requirements.
     */
    public function isValidUrl(string $url): bool
    {
        $parts = wp_parse_url($url);
        return is_array($parts) && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment'])
            && !preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Render the translated description of the Media settings section.
     *
     * @return void
     */
    public function renderDescription(): void
    {
        ?>
        <p>
            <?php
            esc_html_e(
                'Load missing media from your source site without copying files locally.',
                'ask-the-origin-remote-media-proxy'
            );
            ?>
        </p>
        <?php
    }

    /**
     * Render an escaped field without placing saved or code-supplied passwords in HTML.
     *
     * @param array{name:string,type:string,placeholder?:string,label?:string,label_for?:string} $field Field data.
     * @return void
     */
    public function renderField(array $field): void
    {
        $name = $field['name'];
        $options = $name === 'password' ? [] : $this->getOptions();
        $constant = self::CONFIG_CONSTANTS[$name];
        $locked = defined($constant);
        $value = $name === 'password' ? '' : (is_string($options[$name] ?? null) ? $options[$name] : '');
        $storedOptions = $name === 'password' ? get_option(self::OPTION_NAME, []) : [];
        $storedOptions = is_array($storedOptions) ? $storedOptions : [];
        $storedPassword = $storedOptions['password'] ?? null;
        $hasSavedPassword = array_key_exists('password', $storedOptions)
            && $storedPassword !== null && $storedPassword !== '';
        $unreadablePassword = $hasSavedPassword && PasswordEncryption::decrypt($storedPassword) === null;
        $passwordState = $unreadablePassword ? 'unreadable' : ($hasSavedPassword ? 'saved' : 'absent');
        ?>
        <?php if ($name === 'enabled') : ?>
            <label for="ask_the_origin_enabled">
                <input
                    type="checkbox"
                    id="ask_the_origin_enabled"
                    name="ask_the_origin[enabled]"
                    value="1"
                    <?php checked($options['enabled']); ?>
                    <?php disabled($locked); ?>
                >
                <?php esc_html_e('Enable Ask the Origin', 'ask-the-origin-remote-media-proxy'); ?>
            </label>
        <?php else : ?>
            <input
                class="regular-text"
                id="<?php echo esc_attr(self::OPTION_NAME . '_' . $name); ?>"
                name="<?php echo esc_attr(self::OPTION_NAME . '[' . $name . ']'); ?>"
                type="<?php echo esc_attr($field['type']); ?>"
                value="<?php echo esc_attr($value ?? ''); ?>"
                placeholder="<?php echo esc_attr($field['placeholder']); ?>"
                autocomplete="<?php echo esc_attr($name === 'password' ? 'new-password' : 'off'); ?>"
                <?php disabled($locked); ?>
            >
        <?php endif; ?>
        <?php if ($name === 'password' && !$locked) : ?>
            <p
                class="description ask-the-origin-password-state"
                data-password-state="<?php echo esc_attr($passwordState); ?>"
            >
                <?php if ($unreadablePassword) : ?>
                    <?php
                    esc_html_e(
                        'The saved password is unreadable. Leave it blank to keep it, or enter a replacement.',
                        'ask-the-origin-remote-media-proxy'
                    );
                    ?>
                <?php elseif ($hasSavedPassword) : ?>
                    <?php
                    esc_html_e(
                        'A password is saved. Leave it blank to keep it, or enter a replacement.',
                        'ask-the-origin-remote-media-proxy'
                    );
                    ?>
                <?php else : ?>
                    <?php
                    esc_html_e(
                        'No password is saved. Enter a password to save one.',
                        'ask-the-origin-remote-media-proxy'
                    );
                    ?>
                <?php endif; ?>
            </p>
            <?php if ($hasSavedPassword) : ?>
                <label for="ask_the_origin_remove_password">
                    <input
                        type="checkbox"
                        id="ask_the_origin_remove_password"
                        name="ask_the_origin[remove_password]"
                        value="1"
                    >
                    <?php esc_html_e('Remove saved password', 'ask-the-origin-remote-media-proxy'); ?>
                </label>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($locked) : ?>
            <p class="description">
                <?php
                printf(
                    /* translators: %s: Configuration constant name. */
                    esc_html__('Configured by %s.', 'ask-the-origin-remote-media-proxy'),
                    esc_html($constant)
                );
                ?>
            </p>
        <?php endif; ?>
        <?php
    }

    /**
     * Delete this site's settings without modifying attachments or upload files.
     *
     * @return void
     */
    public static function deleteOptions(): void
    {
        delete_option(self::OPTION_NAME);
    }
}
