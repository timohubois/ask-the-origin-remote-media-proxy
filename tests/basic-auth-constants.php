<?php

/** Isolated constant-controlled Basic Auth checks; invoked by the integration suite in a child WP-CLI process. */

namespace AskTheOrigin\Tests;

use AskTheOrigin\Features\ApacheRouting;
use AskTheOrigin\Features\OptionsMedia;
use AskTheOrigin\Helpers\PasswordEncryption;
use AskTheOrigin\Media\RemoteMediaProxy;
use ReflectionProperty;
use RuntimeException;
use WP_CLI;
use WP_Error;

if (!defined('WP_CLI') || !WP_CLI || !class_exists(RemoteMediaProxy::class)) {
    throw new RuntimeException('Run this fixture through WP-CLI with Ask the Origin active.');
}

set_time_limit(20);
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal') && function_exists('pcntl_alarm')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGALRM, static function (): never {
        throw new RuntimeException('Constant-controlled Basic Auth fixture exceeded its deadline.');
    });
    pcntl_alarm(20);
}

$case = $args[0] ?? '';
$cases = [
    'url-constant' => [
        'constant' => 'ASK_THE_ORIGIN_URL',
        'value' => 'http://constant-origin.example',
        'previous_url' => 'https://previous-origin.example',
        'previous_username' => 'previous-user',
        'submitted_url' => 'https://submitted-origin.example',
        'submitted_username' => 'submitted-url-constant-user',
        'submitted_password' => 'submitted-url-constant-password',
    ],
    'username-constant' => [
        'constant' => 'ASK_THE_ORIGIN_USERNAME',
        'value' => 'constant-user',
        'previous_url' => 'http://previous-http-origin.example',
        'previous_username' => 'saved-before-constant',
        'submitted_url' => 'http://submitted-http-origin.example',
        'submitted_username' => 'submitted-locked-username',
        'submitted_password' => 'submitted-username-constant-password',
    ],
];
if (!isset($cases[$case])) {
    throw new RuntimeException('Unknown constant fixture case.');
}
$fixture = $cases[$case];
define($fixture['constant'], $fixture['value']);

require_once ABSPATH . 'wp-admin/includes/template.php';
$optionsMedia = OptionsMedia::getInstance();
$callback = [$optionsMedia, 'sanitizeOptions'];
$sanitizeHook = 'sanitize_option_' . OptionsMedia::OPTION_NAME;
$originalSanitizePriority = has_filter($sanitizeHook, $callback);
$sentinel = new \stdClass();
$originalOptions = get_option(OptionsMedia::OPTION_NAME, $sentinel);
$originalSettingsErrors = $GLOBALS['wp_settings_errors'] ?? $sentinel;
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
$httpCalls = 0;
$httpFilter = static function () use (&$httpCalls): WP_Error {
    ++$httpCalls;
    return new WP_Error('unexpected_request', 'The invalid constant fixture must not request the source.');
};
$report = ['case' => $case, 'ok' => false];

if ($originalSanitizePriority !== false) {
    remove_filter($sanitizeHook, $callback, $originalSanitizePriority);
}
try {
    $previous = [
        'enabled' => true,
        'url' => $fixture['previous_url'],
        'username' => $fixture['previous_username'],
        'password' => PasswordEncryption::encrypt('previous-password'),
        'extension' => ['preserve' => 'unchanged'],
    ];
    update_option(OptionsMedia::OPTION_NAME, $previous);
    $optionsMedia->addSettings();
    $GLOBALS['wp_settings_errors'] = [];
    update_option(OptionsMedia::OPTION_NAME, [
        'enabled' => false,
        'url' => $fixture['submitted_url'],
        'username' => $fixture['submitted_username'],
        'password' => $fixture['submitted_password'],
        'extension' => ['preserve' => 'changed'],
    ]);
    $stored = get_option(OptionsMedia::OPTION_NAME, []);
    $errors = get_settings_errors(OptionsMedia::OPTION_NAME);
    $message = is_string($errors[0]['message'] ?? null) ? $errors[0]['message'] : '';

    add_filter('pre_http_request', $httpFilter, PHP_INT_MIN);
    (new ReflectionProperty(RemoteMediaProxy::class, 'instance'))->setValue(null, null);
    $proxy = RemoteMediaProxy::getInstance();
    $runtimeRejected = !$proxy->isConfigured() && $proxy->statUpload('constant-auth-' . $case . '.png') === null;

    $report['stored_unchanged'] = $stored === $previous;
    $report['error_count'] = count($errors);
    $report['error_code'] = $errors[0]['code'] ?? null;
    $report['message_nonempty'] = $message !== '';
    $report['message_safe'] = !str_contains($message, $fixture['submitted_username'])
        && !str_contains($message, $fixture['submitted_password']);
    $report['runtime_rejected'] = $runtimeRejected;
    $report['http_calls'] = $httpCalls;
    $report['ok'] = $report['stored_unchanged'] && $report['error_count'] === 1
        && $report['error_code'] === 'ask_the_origin_https_basic_auth'
        && $report['message_nonempty'] && $report['message_safe']
        && $report['runtime_rejected'] && $report['http_calls'] === 0;
} finally {
    remove_filter('pre_http_request', $httpFilter, PHP_INT_MIN);
    $currentSanitizePriority = has_filter($sanitizeHook, $callback);
    if ($currentSanitizePriority !== false) {
        remove_filter($sanitizeHook, $callback, $currentSanitizePriority);
    }
    if ($originalOptions === $sentinel) {
        delete_option(OptionsMedia::OPTION_NAME);
    } else {
        update_option(OptionsMedia::OPTION_NAME, $originalOptions);
    }
    if ($originalSanitizePriority !== false) {
        add_filter($sanitizeHook, $callback, $originalSanitizePriority);
    }
    if ($originalSettingsErrors === $sentinel) {
        unset($GLOBALS['wp_settings_errors']);
    } else {
        $GLOBALS['wp_settings_errors'] = $originalSettingsErrors;
    }
    foreach ($routingPriorities as $hook => $priority) {
        add_action($hook, $routingCallbacks[$hook], $priority, 0);
    }
    if (function_exists('pcntl_alarm')) {
        pcntl_alarm(0);
    }
}

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI-only structured child-process result.
echo wp_json_encode($report), "\n";
