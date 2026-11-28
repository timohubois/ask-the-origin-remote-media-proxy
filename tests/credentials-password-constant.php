<?php

/** Isolated password-constant Settings API checks; invoked by credentials.php. */

namespace AskTheOrigin\Tests;

use AskTheOrigin\Features\ApacheRouting;
use AskTheOrigin\Features\OptionsMedia;
use AskTheOrigin\Helpers\PasswordEncryption;
use RuntimeException;
use WP_CLI;

if (!defined('WP_CLI') || !WP_CLI || !class_exists(OptionsMedia::class)) {
    throw new RuntimeException('Run this fixture through WP-CLI with Ask the Origin active.');
}
if (
    !function_exists('pcntl_async_signals')
    || !function_exists('pcntl_signal')
    || !function_exists('pcntl_alarm')
    || !defined('SIGALRM')
) {
    throw new RuntimeException('The password-constant fixture requires PCNTL wall-clock alarm support.');
}

set_time_limit(20);
pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function (): never {
    throw new RuntimeException('Password-constant fixture exceeded its deadline.');
});
pcntl_alarm(20);

define('ASK_THE_ORIGIN_PASSWORD', 'constant-password-must-not-appear');
require_once ABSPATH . 'wp-admin/includes/template.php';
$optionsMedia = OptionsMedia::getInstance();
$sanitizeCallback = [$optionsMedia, 'sanitizeOptions'];
$sanitizeHook = 'sanitize_option_' . OptionsMedia::OPTION_NAME;
$originalSanitizePriority = has_filter($sanitizeHook, $sanitizeCallback);
$sentinel = new \stdClass();
$originalOptions = get_option(OptionsMedia::OPTION_NAME, $sentinel);
$originalUserId = get_current_user_id();
$originalSettingsErrors = $GLOBALS['wp_settings_errors'] ?? $sentinel;
$settingsGlobals = [];
$settingsGlobalNames = [
    'wp_registered_settings',
    'new_allowed_options',
    'allowed_options',
    'wp_settings_sections',
    'wp_settings_fields',
];
foreach ($settingsGlobalNames as $global) {
    $settingsGlobals[$global] = $GLOBALS[$global] ?? $sentinel;
}
$routing = ApacheRouting::getInstance();
$routingCallbacks = [
    'add_option_' . OptionsMedia::OPTION_NAME => [$routing, 'sync'],
    'update_option_' . OptionsMedia::OPTION_NAME => [$routing, 'sync'],
    'delete_option_' . OptionsMedia::OPTION_NAME => [ApacheRouting::class, 'remove'],
];
$routingPriorities = [];
foreach ($routingCallbacks as $hook => $routingCallback) {
    $priority = has_action($hook, $routingCallback);
    if ($priority !== false) {
        $routingPriorities[$hook] = $priority;
        remove_action($hook, $routingCallback, $priority);
    }
}
if ($originalSanitizePriority !== false) {
    remove_filter($sanitizeHook, $sanitizeCallback, $originalSanitizePriority);
}
$report = ['ok' => false];
$attributes = static function (string $tag): array {
    preg_match_all(
        '/\s([^\s=<>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/',
        $tag,
        $matches,
        PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
    );
    $attributes = [];
    foreach ($matches as $match) {
        $attributes[strtolower($match[1])] = $match[2] ?? $match[3] ?? $match[4] ?? true;
    }
    return $attributes;
};
$inputs = static function (string $html) use ($attributes): array {
    preg_match_all('/<input\b[^>]*>/i', $html, $matches);
    return array_map($attributes, $matches[0]);
};

try {
    $administrators = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ids']);
    if ($administrators === []) {
        throw new RuntimeException('The password-constant fixture requires one disposable administrator.');
    }
    wp_set_current_user((int) $administrators[0]);
    $dormantPassword = PasswordEncryption::encrypt('dormant-saved-password');
    $previous = [
        'enabled' => false,
        'url' => 'https://constant-previous.example',
        'username' => 'previous-user',
        'password' => $dormantPassword,
        'extension' => ['preserve' => 'unchanged'],
    ];
    update_option(OptionsMedia::OPTION_NAME, $previous);
    $optionsMedia->addSettings();

    ob_start();
    $optionsMedia->renderField([
        'name' => 'password',
        'type' => 'password',
        'placeholder' => 'Optional password',
    ]);
    $html = (string) ob_get_clean();
    $renderedInputs = $inputs($html);
    $passwordInputs = array_values(array_filter(
        $renderedInputs,
        static fn(array $input): bool => ($input['id'] ?? null) === 'ask_the_origin_password'
    ));
    $passwordInput = count($passwordInputs) === 1 ? $passwordInputs[0] : null;
    $forbiddenLengthAttribute = false;
    if ($passwordInput !== null) {
        foreach (array_keys($passwordInput) as $attribute) {
            $forbiddenLengthAttribute = $forbiddenLengthAttribute
                || in_array($attribute, ['maxlength', 'minlength', 'size', 'pattern'], true)
                || str_starts_with($attribute, 'data-');
        }
    }

    $passwordPayload = new \stdClass();
    $passwordPayload->secret = 'crafted-constant-password-control-must-not-appear';
    $removePayloadSecret = 'crafted-constant-remove-control-must-not-appear';
    $GLOBALS['wp_settings_errors'] = [];
    update_option(OptionsMedia::OPTION_NAME, [
        'enabled' => '1',
        'url' => 'https://constant-updated.example',
        'username' => 'updated-user',
        'password' => $passwordPayload,
        'remove_password' => [$removePayloadSecret],
    ]);
    $stored = get_option(OptionsMedia::OPTION_NAME, []);
    $errors = get_settings_errors(OptionsMedia::OPTION_NAME);
    $report['field_structure'] = $passwordInput !== null
        && ($passwordInput['name'] ?? null) === 'ask_the_origin[password]'
        && ($passwordInput['type'] ?? null) === 'password'
        && ($passwordInput['value'] ?? null) === ''
        && ($passwordInput['autocomplete'] ?? null) === 'new-password'
        && array_key_exists('disabled', $passwordInput)
        && !$forbiddenLengthAttribute;
    $report['no_remove_control'] = array_filter(
        $renderedInputs,
        static fn(array $input): bool => ($input['id'] ?? null) === 'ask_the_origin_remove_password'
            || ($input['name'] ?? null) === 'ask_the_origin[remove_password]'
    ) === [];
    $report['html_safe'] = !str_contains($html, 'constant-password-must-not-appear')
        && !str_contains($html, 'dormant-saved-password')
        && !str_contains($html, $dormantPassword['ciphertext'])
        && !str_contains($html, $passwordPayload->secret)
        && !str_contains($html, $removePayloadSecret);
    $report['dormant_preserved'] = is_array($stored)
        && ($stored['password'] ?? null) === $dormantPassword
        && ($stored['extension'] ?? null) === $previous['extension'];
    $report['other_fields_saved'] = ($stored['enabled'] ?? null) === true
        && ($stored['url'] ?? null) === 'https://constant-updated.example'
        && ($stored['username'] ?? null) === 'updated-user';
    $report['no_errors'] = $errors === [];
    $report['ok'] = $report['field_structure'] && $report['no_remove_control']
        && $report['html_safe'] && $report['dormant_preserved']
        && $report['other_fields_saved'] && $report['no_errors'];
} finally {
    pcntl_alarm(0);
    $currentSanitizePriority = has_filter($sanitizeHook, $sanitizeCallback);
    if ($currentSanitizePriority !== false) {
        remove_filter($sanitizeHook, $sanitizeCallback, $currentSanitizePriority);
    }
    if ($originalOptions === $sentinel) {
        delete_option(OptionsMedia::OPTION_NAME);
    } else {
        update_option(OptionsMedia::OPTION_NAME, $originalOptions);
    }
    if ($originalSanitizePriority !== false) {
        add_filter($sanitizeHook, $sanitizeCallback, $originalSanitizePriority);
    }
    if ($originalSettingsErrors === $sentinel) {
        unset($GLOBALS['wp_settings_errors']);
    } else {
        $GLOBALS['wp_settings_errors'] = $originalSettingsErrors;
    }
    foreach ($settingsGlobals as $global => $originalValue) {
        if ($originalValue === $sentinel) {
            unset($GLOBALS[$global]);
        } else {
            $GLOBALS[$global] = $originalValue;
        }
    }
    wp_set_current_user($originalUserId);
    foreach ($routingPriorities as $hook => $priority) {
        add_action($hook, $routingCallbacks[$hook], $priority, 0);
    }
}

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI-only structured child-process result.
echo wp_json_encode($report), "\n";
