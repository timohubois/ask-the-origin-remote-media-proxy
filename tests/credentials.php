<?php

/** CLI-only Media settings and saved-credential checks for a disposable WordPress installation. */

namespace AskTheOrigin\Tests;

use AskTheOrigin\Features\ApacheRouting;
use AskTheOrigin\Features\OptionsMedia;
use AskTheOrigin\Helpers\PasswordEncryption;
use RuntimeException;
use WP_CLI;

if (!defined('WP_CLI') || !WP_CLI || !class_exists(OptionsMedia::class)) {
    throw new RuntimeException('Run with WP-CLI and Ask the Origin active in a disposable installation.');
}
if (
    !function_exists('pcntl_async_signals')
    || !function_exists('pcntl_signal')
    || !function_exists('pcntl_alarm')
    || !defined('SIGALRM')
) {
    throw new RuntimeException('Credential settings checks require PCNTL wall-clock alarm support.');
}

require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

set_time_limit(60);
pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function (): never {
    throw new RuntimeException('Credential settings checks exceeded their deadline.');
});
pcntl_alarm(60);

$sentinel = new \stdClass();
$optionsMedia = OptionsMedia::getInstance();
$sanitizeCallback = [$optionsMedia, 'sanitizeOptions'];
$sanitizeHook = 'sanitize_option_' . OptionsMedia::OPTION_NAME;
$originalSanitizePriority = has_filter($sanitizeHook, $sanitizeCallback);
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

$checks = 0;
$userId = 0;
$passwordFilter = null;
$passwordFilterAdded = false;
$testFailure = null;
$cleanupFailures = [];
$verify = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException(esc_html($message));
    }
    ++$checks;
    WP_CLI::log('PASS: ' . $message);
};
$writeRaw = static function (array $value) use ($sanitizeHook, $sanitizeCallback): void {
    $priority = has_filter($sanitizeHook, $sanitizeCallback);
    if ($priority !== false) {
        remove_filter($sanitizeHook, $sanitizeCallback, $priority);
    }
    try {
        update_option(OptionsMedia::OPTION_NAME, $value);
    } finally {
        if ($priority !== false) {
            add_filter($sanitizeHook, $sanitizeCallback, $priority);
        }
    }
};
$readRaw = static function (): array {
    wp_cache_delete(OptionsMedia::OPTION_NAME, 'options');
    wp_cache_delete('alloptions', 'options');
    $stored = get_option(OptionsMedia::OPTION_NAME, []);
    return is_array($stored) ? $stored : [];
};
$renderPassword = static function () use ($optionsMedia): string {
    ob_start();
    $optionsMedia->renderField([
        'name' => 'password',
        'type' => 'password',
        'placeholder' => 'Optional password',
    ]);
    return (string) ob_get_clean();
};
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
$inputById = static function (string $html, string $id) use ($attributes): ?array {
    preg_match_all('/<input\b[^>]*>/i', $html, $matches);
    $found = [];
    foreach ($matches[0] as $tag) {
        $parsed = $attributes($tag);
        if (($parsed['id'] ?? null) === $id) {
            $found[] = $parsed;
        }
    }
    return count($found) === 1 ? $found[0] : null;
};
$hasInputName = static function (string $html, string $name) use ($attributes): bool {
    preg_match_all('/<input\b[^>]*>/i', $html, $matches);
    foreach ($matches[0] as $tag) {
        if (($attributes($tag)['name'] ?? null) === $name) {
            return true;
        }
    }
    return false;
};
$passwordInputIsSafe = static function (?array $input, bool $disabled = false): bool {
    if (
        $input === null
        || ($input['name'] ?? null) !== 'ask_the_origin[password]'
        || ($input['type'] ?? null) !== 'password'
        || ($input['value'] ?? null) !== ''
        || ($input['autocomplete'] ?? null) !== 'new-password'
        || array_key_exists('maxlength', $input)
        || array_key_exists('minlength', $input)
        || array_key_exists('size', $input)
        || array_key_exists('pattern', $input)
    ) {
        return false;
    }
    foreach (array_keys($input) as $attribute) {
        if (str_starts_with($attribute, 'data-')) {
            return false;
        }
    }
    return $disabled === array_key_exists('disabled', $input);
};
$hasPasswordState = static fn(string $html, string $state): bool => preg_match(
    '/<p\b(?=[^>]*\bclass="[^"]*\bask-the-origin-password-state\b[^"]*")'
        . '(?=[^>]*\bdata-password-state="' . preg_quote($state, '/') . '")[^>]*>/i',
    $html
) === 1;
$submission = static fn(mixed $password): array => [
    'enabled' => '1',
    'url' => 'https://credentials-origin.example',
    'username' => 'credentials-user',
    'password' => $password,
];
$errorMessage = static function (): string {
    $errors = get_settings_errors(OptionsMedia::OPTION_NAME);
    return is_string($errors[0]['message'] ?? null) ? $errors[0]['message'] : '';
};
$removeInputIsPresent = static function (string $html) use ($inputById): bool {
    $input = $inputById($html, 'ask_the_origin_remove_password');
    return $input !== null
        && ($input['name'] ?? null) === 'ask_the_origin[remove_password]'
        && ($input['type'] ?? null) === 'checkbox'
        && ($input['value'] ?? null) === '1';
};

try {
    $created = wp_insert_user([
        'user_login' => 'ato-credentials-' . wp_generate_uuid4(),
        'user_pass' => wp_generate_password(32),
        'role' => 'administrator',
    ]);
    if (is_wp_error($created)) {
        throw new RuntimeException(esc_html($created->get_error_message()));
    }
    $userId = (int) $created;
    wp_set_current_user($userId);
    $optionsMedia->addSettings();

    $plaintext = str_repeat('credential-Z', 12) . '!';
    $savedEnvelope = PasswordEncryption::encrypt($plaintext);
    $seed = [
        'enabled' => false,
        'url' => 'https://saved-origin.example',
        'username' => 'saved-user',
        'password' => $savedEnvelope,
        'extension' => ['preserve' => 'unchanged'],
    ];
    $shortPlaintext = 'x';
    $longPlaintext = str_repeat('long-credential-', 40);
    $shortEnvelope = PasswordEncryption::encrypt($shortPlaintext);
    $longEnvelope = PasswordEncryption::encrypt($longPlaintext);
    $writeRaw(array_replace($seed, ['password' => $shortEnvelope]));
    $shortHtml = $renderPassword();
    $writeRaw(array_replace($seed, ['password' => $longEnvelope]));
    $longHtml = $renderPassword();
    $passwordInput = $inputById($shortHtml, 'ask_the_origin_password');
    $verify(
        $shortHtml === $longHtml
        && $passwordInputIsSafe($passwordInput)
        && $hasPasswordState($shortHtml, 'saved')
        && $removeInputIsPresent($shortHtml)
        && !str_contains($shortHtml, $shortEnvelope['ciphertext'])
        && !str_contains($longHtml, $longPlaintext)
        && !str_contains($longHtml, $longEnvelope['ciphertext']),
        'short and long saved credentials render byte-identical, empty, length-neutral password controls'
    );

    $writeRaw($seed);
    update_option(OptionsMedia::OPTION_NAME, $submission(''));
    $blankStored = $readRaw();
    $reopenedHtml = $renderPassword();
    $verify(
        $blankStored['password'] === $savedEnvelope
        && $blankStored['extension'] === $seed['extension']
        && $passwordInputIsSafe($inputById($reopenedHtml, 'ask_the_origin_password'))
        && !str_contains($reopenedHtml, $savedEnvelope['ciphertext']),
        'a blank save and reopen preserve the raw envelope byte-for-byte without rendering it'
    );

    update_option(OptionsMedia::OPTION_NAME, $submission($plaintext));
    $firstReplacement = $readRaw();
    update_option(OptionsMedia::OPTION_NAME, $submission($plaintext));
    $secondReplacement = $readRaw();
    $verify(
        PasswordEncryption::decrypt($firstReplacement['password']) === $plaintext
        && PasswordEncryption::decrypt($secondReplacement['password']) === $plaintext
        && $firstReplacement['password'] !== $savedEnvelope
        && $secondReplacement['password'] !== $firstReplacement['password'],
        'each nonempty replacement is decryptable and uses a fresh authenticated-encryption nonce'
    );

    $writeRaw($seed);
    $remove = $submission('');
    $remove['remove_password'] = '1';
    update_option(OptionsMedia::OPTION_NAME, $remove);
    $removed = $readRaw();
    $absentHtml = $renderPassword();
    $verify(
        !array_key_exists('password', $removed)
        && $removed['extension'] === $seed['extension']
        && $hasPasswordState($absentHtml, 'absent')
        && !$removeInputIsPresent($absentHtml)
        && !$hasInputName($absentHtml, 'ask_the_origin[remove_password]')
        && $passwordInputIsSafe($inputById($absentHtml, 'ask_the_origin_password')),
        'explicit removal yields a non-sensitive absent state without a removal control'
    );
    foreach ([null, ''] as $legacyEmptyPassword) {
        $writeRaw(array_replace($seed, ['password' => $legacyEmptyPassword]));
        $legacyEmptyHtml = $renderPassword();
        $verify(
            $hasPasswordState($legacyEmptyHtml, 'absent')
            && !$removeInputIsPresent($legacyEmptyHtml)
            && !$hasInputName($legacyEmptyHtml, 'ask_the_origin[remove_password]')
            && $passwordInputIsSafe($inputById($legacyEmptyHtml, 'ask_the_origin_password')),
            'a legacy empty password value renders as absent without a removal control'
        );
    }

    $writeRaw($seed);
    $GLOBALS['wp_settings_errors'] = [];
    $conflictSecret = 'conflicting-replacement-must-not-appear';
    $conflict = $submission($conflictSecret);
    $conflict['remove_password'] = '1';
    update_option(OptionsMedia::OPTION_NAME, $conflict);
    $conflictErrors = get_settings_errors(OptionsMedia::OPTION_NAME);
    $verify(
        $readRaw() === $seed
        && count($conflictErrors) === 1
        && ($conflictErrors[0]['code'] ?? null) === 'ask_the_origin_password_change'
        && $errorMessage() !== ''
        && !str_contains($errorMessage(), $conflictSecret),
        'conflicting replacement and removal are rejected atomically with a non-sensitive error'
    );

    $submittedEnvelope = PasswordEncryption::encrypt('submitted-decryptable-envelope-secret');
    $unsupportedObject = new \stdClass();
    $unsupportedObject->secret = 'unsupported-object-payload-secret';
    $malformedCases = [
        'the current encrypted envelope' => [$savedEnvelope, [$savedEnvelope['ciphertext']]],
        'another decryptable envelope' => [
            $submittedEnvelope,
            ['submitted-decryptable-envelope-secret', $submittedEnvelope['ciphertext']],
        ],
        'an undecryptable envelope array' => [
            ['version' => 1, 'ciphertext' => 'undecryptable-array-payload-secret'],
            ['undecryptable-array-payload-secret'],
        ],
        'an unsupported scalar' => [735713, ['735713']],
        'an unsupported object' => [$unsupportedObject, ['unsupported-object-payload-secret']],
    ];
    foreach ($malformedCases as $label => [$payload, $payloadSecrets]) {
        $writeRaw($seed);
        $GLOBALS['wp_settings_errors'] = [];
        update_option(OptionsMedia::OPTION_NAME, $submission($payload));
        $errors = get_settings_errors(OptionsMedia::OPTION_NAME);
        $message = $errorMessage();
        $safeMessage = $message !== '';
        foreach ($payloadSecrets as $payloadSecret) {
            $safeMessage = $safeMessage && !str_contains($message, $payloadSecret);
        }
        $verify(
            $readRaw() === $seed
            && count($errors) === 1
            && ($errors[0]['code'] ?? null) === 'ask_the_origin_password_change'
            && $safeMessage,
            $label . ' is rejected atomically with the stable non-sensitive password error'
        );
    }

    $GLOBALS['wp_settings_errors'] = [];
    $malformedRemoveSecret = 'malformed-remove-control-must-not-appear';
    $malformedRemove = $submission('');
    $malformedRemove['remove_password'] = [$malformedRemoveSecret];
    update_option(OptionsMedia::OPTION_NAME, $malformedRemove);
    $malformedRemoveErrors = get_settings_errors(OptionsMedia::OPTION_NAME);
    $verify(
        $readRaw() === $seed
        && count($malformedRemoveErrors) === 1
        && ($malformedRemoveErrors[0]['code'] ?? null) === 'ask_the_origin_password_change'
        && $errorMessage() !== ''
        && !str_contains($errorMessage(), $malformedRemoveSecret),
        'a malformed removal control is rejected atomically without echoing its payload'
    );

    $unreadable = [
        'enabled' => false,
        'url' => 'https://unreadable-origin.example',
        'username' => 'unreadable-user',
        'password' => ['version' => 1, 'ciphertext' => 'unreadable-envelope-fixture'],
        'extension' => ['preserve' => 'opaque'],
    ];
    $writeRaw($unreadable);
    $unreadableHtml = $renderPassword();
    update_option(OptionsMedia::OPTION_NAME, $submission(''));
    $unreadablePreserved = $readRaw();
    $verify(
        $unreadablePreserved['password'] === $unreadable['password']
        && $hasPasswordState($unreadableHtml, 'unreadable')
        && $removeInputIsPresent($unreadableHtml)
        && $passwordInputIsSafe($inputById($unreadableHtml, 'ask_the_origin_password'))
        && !str_contains($unreadableHtml, 'unreadable-envelope-fixture'),
        'an unreadable envelope has a safe warning, remains blank, and is preserved by a blank save'
    );
    update_option(OptionsMedia::OPTION_NAME, $remove);
    $verify(!array_key_exists('password', $readRaw()), 'explicit removal deletes an unreadable envelope');
    $writeRaw($unreadable);
    update_option(OptionsMedia::OPTION_NAME, $submission('replacement-for-unreadable'));
    $verify(
        PasswordEncryption::decrypt($readRaw()['password'] ?? null) === 'replacement-for-unreadable',
        'a nonempty password replaces an unreadable envelope'
    );

    $currentPriority = has_filter($sanitizeHook, $sanitizeCallback);
    if ($currentPriority !== false) {
        remove_filter($sanitizeHook, $sanitizeCallback, $currentPriority);
    }
    delete_option(OptionsMedia::OPTION_NAME);
    if ($currentPriority !== false) {
        add_filter($sanitizeHook, $sanitizeCallback, $currentPriority);
    }
    update_option(OptionsMedia::OPTION_NAME, $submission('double-sanitized-password'));
    $doubleSanitized = $readRaw();
    $verify(
        PasswordEncryption::decrypt($doubleSanitized['password'] ?? null) === 'double-sanitized-password',
        'the missing-option update-to-add path accepts its exact generated envelope once'
    );
    delete_option(OptionsMedia::OPTION_NAME);
    $GLOBALS['wp_settings_errors'] = [];
    $replayed = $optionsMedia->sanitizeOptions($doubleSanitized);
    $replayedErrors = get_settings_errors(OptionsMedia::OPTION_NAME);
    $verify(
        $replayed === []
        && get_option(OptionsMedia::OPTION_NAME, $sentinel) === $sentinel
        && count($replayedErrors) === 1
        && ($replayedErrors[0]['code'] ?? null) === 'ask_the_origin_password_change',
        'the generated add-option envelope cannot be replayed after its one allowed sanitization'
    );

    $statusSeed = $unreadable;
    $writeRaw($statusSeed);
    $verify(
        $optionsMedia->setEnabled(true)
        && $readRaw() === array_replace($statusSeed, ['enabled' => true])
        && has_filter($sanitizeHook, $sanitizeCallback) !== false,
        'a status-only toolbar write preserves opaque credentials and restores the full-form sanitizer'
    );

    $filterSecret = 'filter-password-must-never-be-rendered-or-saved';
    $passwordFilter = static fn(array $options): array => array_replace($options, ['password' => $filterSecret]);
    add_filter('ask_the_origin_options', $passwordFilter, PHP_INT_MAX);
    $passwordFilterAdded = true;
    $writeRaw($seed);
    $filteredHtml = $renderPassword();
    update_option(OptionsMedia::OPTION_NAME, $submission(''));
    $verify(
        $passwordInputIsSafe($inputById($filteredHtml, 'ask_the_origin_password'))
        && !str_contains($filteredHtml, $filterSecret)
        && !str_contains($filteredHtml, $plaintext)
        && $readRaw()['password'] === $savedEnvelope,
        'a filter-provided effective password is neither rendered nor persisted by a blank save'
    );
    remove_filter('ask_the_origin_options', $passwordFilter, PHP_INT_MAX);
    $passwordFilterAdded = false;

    $constantCommand = 'eval-file ' . escapeshellarg(__DIR__ . '/credentials-password-constant.php')
        . ' --path=' . escapeshellarg(ABSPATH) . ' --url=' . escapeshellarg(home_url()) . ' --quiet';
    $constantResult = WP_CLI::runcommand($constantCommand, [
        'launch' => true,
        'return' => 'all',
        'exit_error' => false,
    ]);
    $constantReport = json_decode(trim($constantResult->stdout), true);
    $verify(
        $constantResult->return_code === 0 && is_array($constantReport)
        && ($constantReport['ok'] ?? false) === true,
        'a deadline-bounded isolated process ignores malformed constant-controlled password controls'
    );
} catch (\Throwable $exception) {
    $testFailure = $exception;
} finally {
    pcntl_alarm(0);
    if ($passwordFilterAdded && is_callable($passwordFilter)) {
        remove_filter('ask_the_origin_options', $passwordFilter, PHP_INT_MAX);
    }
    $currentSanitizePriority = has_filter($sanitizeHook, $sanitizeCallback);
    if ($currentSanitizePriority !== false) {
        remove_filter($sanitizeHook, $sanitizeCallback, $currentSanitizePriority);
    }
    try {
        if ($originalOptions === $sentinel) {
            delete_option(OptionsMedia::OPTION_NAME);
        } else {
            update_option(OptionsMedia::OPTION_NAME, $originalOptions);
        }
    } catch (\Throwable $exception) {
        $cleanupFailures[] = 'Could not restore the original plugin option: ' . $exception->getMessage();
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
    if ($userId !== 0) {
        try {
            if (!wp_delete_user($userId)) {
                $cleanupFailures[] = 'Could not delete the temporary administrator.';
            }
        } catch (\Throwable $exception) {
            $cleanupFailures[] = 'Could not delete the temporary administrator: ' . $exception->getMessage();
        }
    }
    foreach ($routingPriorities as $hook => $priority) {
        add_action($hook, $routingCallbacks[$hook], $priority, 0);
    }
}

if ($testFailure !== null || $cleanupFailures !== []) {
    $messages = [];
    if ($testFailure !== null) {
        $messages[] = $testFailure->getMessage();
    }
    array_push($messages, ...$cleanupFailures);
    WP_CLI::error(implode("\n", $messages));
}
WP_CLI::success($checks . ' credential settings checks passed.');
