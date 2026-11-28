<?php

/** CLI-only integration checks; run in a disposable WordPress installation with Timber and this plugin active. */

namespace AskTheOrigin\Tests;

use ErrorException;
use FilesystemIterator;
use Imagick;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Timber;
use WP_CLI;
use WP_Error;
use WP_Image_Editor_GD;
use WP_REST_Request;
use WP_REST_Response;
use AskTheOrigin\Media\FileCache;
use AskTheOrigin\Media\TemporaryFile;
use AskTheOrigin\Media\MediaFile;
use AskTheOrigin\Compatibility\Timber as Adapter;
use AskTheOrigin\Compatibility\WordPress;
use AskTheOrigin\Features\OptionsMedia;
use AskTheOrigin\Helpers\PasswordEncryption;

require __DIR__ . '/fixtures.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$testFailure = null;
try {
    // Characterize Retina without extending the resize-only compatibility adapter.
    $retinaSource = home_url('/ato-unified-uploads/retina-local.png');
    $retinaFile = $root . '/uploads/retina-local.png';
    verifyAto(
        $fixtureFilesystem->put_contents($retinaFile, $png, 0600),
        'private local Retina source fixture is written'
    );
    foreach ([2, 1.5, 0.5, 1] as $factor) {
        $before = count($calls);
        $retinaUrl = Timber\ImageHelper::retina_resize($retinaSource, $factor);
        $retinaTarget = $root . '/uploads/retina-local@' . $factor . 'x.png';
        $size = is_file($retinaTarget) ? wp_getimagesize($retinaTarget) : false;
        verifyAto(
            is_array($size) && [$size[0], $size[1]] === [(int) (320 * $factor), (int) (160 * $factor)],
            'native local Retina produces the expected dimensions at factor ' . $factor
        );
        verifyAto(
            !str_contains($retinaUrl, '/ask-the-origin/v1/') && count($calls) === $before,
            'local Retina retains native URLs and makes no proxy HTTP requests'
        );
        verifyAto(
            Timber\ImageHelper::retina_resize($retinaSource, $factor) === $retinaUrl,
            'native Retina reuses an existing local derivative'
        );
        if ($factor === 2) {
            // Reuse the native local derivative as controlled upstream fixture bytes.
            $retinaBytes = $fixtureFilesystem->get_contents($retinaTarget);
        }
        verifyAto(
            $fixtureFilesystem->delete($retinaTarget, false, 'f'),
            'fixture-owned Retina derivative is removed'
        );
    }
    verifyAto($fixtureFilesystem->delete($retinaFile, false, 'f'), 'fixture-owned Retina source is removed');
    $before = count($calls);
    verifyAto(
        Timber\ImageHelper::retina_resize($retinaSource, 2) === $retinaSource && count($calls) === $before,
        'remote-only Retina currently returns the original URL without retrieving or generating a derivative'
    );
    $derivativeStatus = 200;
    $body = $retinaBytes;
    verifyAto(
        bytesAto(freshAto()->openUpload('retina-local@2x.png')) === $retinaBytes,
        'an exact remote Retina filename remains accessible through ordinary media proxying'
    );
    $before = count($calls);
    verifyAto(
        Timber\ImageHelper::retina_resize($retinaSource, 2) === $retinaSource && count($calls) === $before,
        'a server-cached Retina derivative does not currently change native missing-source resolution'
    );
    $derivativeStatus = 404;
    $body = $png;
    verifyAto(glob($root . '/uploads/*') === [], 'Retina characterization leaves fixture uploads empty');
    $calls = [];

    $responseLimit = 64;
    $limitFilter = static function ($uploadSize) use (&$responseLimit) {
        return $responseLimit;
    };
    add_filter('upload_size_limit', $limitFilter, PHP_INT_MAX);
    try {
        $status = 200;
        $body = str_repeat('x', $responseLimit);
        $contentLength = (string) $responseLimit;
        $reader = freshAto()->openUpload('limit-exact.png');
        $exactCall = $calls[array_key_last($calls)];
        verifyAto(
            bytesAto($reader) === $body && $exactCall[3]['limit_response_size'] === $responseLimit + 1,
            'exact-cap downloads are accepted with a one-byte overflow sentinel'
        );
        $boundsDirectory = dirname($exactCall[3]['filename']);

        $contentLength = '';
        $body = str_repeat('u', $responseLimit);
        verifyAto(
            bytesAto(freshAto()->openUpload('limit-unknown-exact.png')) === $body,
            'an absent Content-Length accepts an exact-cap staged body'
        );
        $body = str_repeat('o', $responseLimit + 20);
        verifyAto(
            freshAto()->openUpload('limit-unknown-overflow.png') === null
            && $stagedSizes['limit-unknown-overflow.png'] === $responseLimit + 1,
            'an absent Content-Length is transport-limited and rejected on sentinel overflow'
        );
        $overflowCall = $calls[array_key_last($calls)];
        verifyAto(
            !file_exists($overflowCall[3]['filename']),
            'unknown-length overflow removes its capped staging file'
        );

        $body = str_repeat('d', $responseLimit + 1);
        $contentLength = (string) ($responseLimit + 1);
        verifyAto(
            freshAto()->openUpload('limit-declared-overflow.png') === null,
            'a declared cap-plus-one response is rejected'
        );
        $body = str_repeat('s', $responseLimit);
        $contentLength = (string) ($responseLimit - 1);
        verifyAto(
            freshAto()->openUpload('limit-dishonest-small.png') === null,
            'a dishonest smaller Content-Length cannot validate a larger staged body'
        );
        $body = str_repeat('l', intdiv($responseLimit, 2));
        $contentLength = (string) $responseLimit;
        verifyAto(
            freshAto()->openUpload('limit-dishonest-large.png') === null,
            'a dishonest larger Content-Length cannot validate a smaller staged body'
        );
        $body = str_repeat('g', intdiv($responseLimit, 2));
        foreach (['malformed' => '12x', 'overflow' => (string) PHP_INT_MAX . '0'] as $case => $header) {
            $contentLength = $header;
            verifyAto(
                freshAto()->openUpload('limit-get-' . $case . '.png') === null
                && $calls[array_key_last($calls)][0] === 'GET',
                'GET rejects ' . $case . ' Content-Length metadata'
            );
        }

        $body = str_repeat('h', $responseLimit);
        $contentLength = '000' . $responseLimit;
        verifyAto(
            freshAto()->statUpload('limit-head-valid.png')['size'] === $responseLimit
            && $calls[array_key_last($calls)][0] === 'HEAD',
            'positive in-range HEAD metadata is normalized without changing accepted leading-zero behavior'
        );
        foreach (
            [
                'oversized' => (string) ($responseLimit + 1),
                'zero' => '0',
                'malformed' => '12x',
                'overflow' => (string) PHP_INT_MAX . '0',
                'absent' => '',
            ] as $case => $header
        ) {
            $contentLength = $header;
            verifyAto(
                freshAto()->statUpload('limit-head-' . $case . '.png') === null
                && $calls[array_key_last($calls)][0] === 'HEAD',
                'HEAD rejects ' . $case . ' Content-Length metadata'
            );
        }

        $status = 'partial-error';
        $contentLength = '';
        $body = str_repeat('p', $responseLimit);
        verifyAto(
            freshAto()->openUpload('limit-partial.png') === null,
            'a transport failure after partial streaming is rejected'
        );
        $partialCall = $calls[array_key_last($calls)];
        verifyAto(
            !file_exists($partialCall[3]['filename']),
            'a partially written staging file is removed after transport failure'
        );

        $status = 200;
        $responseLimit = 128;
        $body = str_repeat('c', 96);
        $contentLength = (string) strlen($body);
        $legacyProxy = freshAto();
        $legacy = $legacyProxy->openUpload('limit-legacy.png');
        verifyAto($legacy !== null, 'higher-cap fixture is cached before the policy is reduced');
        $legacyPath = stream_get_meta_data($legacy->stream)['uri'];
        $legacy->close();
        $responseLimit = 64;
        $before = count($calls);
        verifyAto(
            $legacyProxy->statUpload('limit-legacy.png') === null && count($calls) === $before,
            'the shared backend does not reuse metadata that now exceeds the cap'
        );
        $status = 'error';
        $before = count($calls);
        verifyAto(
            freshAto()->openUpload('limit-legacy.png') === null
            && count($calls) === $before + 1
            && is_file($legacyPath),
            'a fresh pre-upgrade cache entry over the current cap is never served'
        );

        verifyAto(
            $fixtureFilesystem->chmod($boundsDirectory, 0500),
            'bounded-download cache directory becomes read-only'
        );
        clearstatcache();
        try {
            $status = 200;
            $responseLimit = 128;
            $body = str_repeat('r', 96);
            $contentLength = '';
            $snapshotProxy = freshAto();
            $snapshot = $snapshotProxy->openUpload('limit-snapshot.png');
            verifyAto($snapshot !== null, 'request-local fallback returns an in-range bounded download');
            $snapshotCall = $calls[array_key_last($calls)];
            $snapshotPath = stream_get_meta_data($snapshot->stream)['uri'];
            verifyAto(
                $snapshotCall[3]['limit_response_size'] === $responseLimit + 1
                && str_ends_with($snapshotPath, '.tmp'),
                'request-local fallback retains its bounded private staging file'
            );
            $snapshot->close();
            $responseLimit = 64;
            $before = count($calls);
            verifyAto(
                $snapshotProxy->openUpload('limit-snapshot.png') === null
                && $snapshotProxy->statUpload('limit-snapshot.png') === null
                && count($calls) === $before,
                'the shared backend rejects an oversized request-local snapshot after a cap reduction'
            );
            TemporaryFile::remove($snapshotPath);

            $body = str_repeat('q', $responseLimit + 20);
            $contentLength = '';
            verifyAto(
                freshAto()->openUpload('limit-fallback-overflow.png') === null,
                'unknown-length overflow is rejected when persistent staging is unavailable'
            );
            $fallbackOverflowCall = $calls[array_key_last($calls)];
            verifyAto(
                $fallbackOverflowCall[3]['limit_response_size'] === $responseLimit + 1
                && !file_exists($fallbackOverflowCall[3]['filename']),
                'request-local overflow is capped and its fallback staging file is removed'
            );
        } finally {
            verifyAto(
                $fixtureFilesystem->chmod($boundsDirectory, 0700),
                'bounded-download cache directory permissions are restored'
            );
            clearstatcache();
        }

        $localBytes = str_repeat('n', $responseLimit + 1);
        verifyAto(
            $fixtureFilesystem->put_contents($root . '/uploads/limit-local.png', $localBytes, 0600),
            'oversized local-precedence fixture is written'
        );
        $before = count($calls);
        verifyAto(
            bytesAto(freshAto()->openUpload('limit-local.png')) === $localBytes && count($calls) === $before,
            'physical local uploads remain unaffected by the remote response cap'
        );
        verifyAto(
            $fixtureFilesystem->delete($root . '/uploads/limit-local.png', false, 'f'),
            'oversized local-precedence fixture is removed'
        );

        foreach ([0, PHP_INT_MAX, '64'] as $invalidLimit) {
            $responseLimit = $invalidLimit;
            $before = count($calls);
            verifyAto(
                freshAto()->openUpload('limit-invalid-' . $invalidLimit . '.png') === null
                && count($calls) === $before,
                'an invalid native upload cap is rejected before remote retrieval'
            );
        }
        verifyAto(
            glob($boundsDirectory . '/ask-the-origin-*.tmp') === [],
            'all rejected bounded downloads leave no staging files behind'
        );
    } finally {
        remove_filter('upload_size_limit', $limitFilter, PHP_INT_MAX);
        $status = 200;
        $body = $png;
        $contentLength = null;
        freshAto();
    }
    $calls = [];
    $stagedSizes = [];

    $options = [
        'enabled' => true,
        'url' => 'https://ato-source.example',
        'username' => 'secure-user',
        'password' => 'secure-password',
    ];
    $secureMetadata = freshAto()->statUpload('auth-secure.png');
    $secureCall = $calls[array_key_last($calls)];
    verifyAto(
        $secureMetadata['size'] === strlen($png)
        && ($secureCall[3]['headers']['Authorization'] ?? '')
            === 'Basic ' . base64_encode('secure-user:secure-password'),
        'HTTPS Basic Auth sends the expected Authorization header'
    );
    verifyAto(
        $secureCall[3]['redirection'] === 0 && $secureCall[3]['sslverify'] === true
        && !str_contains($secureCall[4], 'secure-user') && !str_contains($secureCall[4], 'secure-password'),
        'authenticated requests retain zero redirects and TLS verification without credentials in the URL'
    );

    $options['password'] = '';
    $usernameOnlyMetadata = freshAto()->statUpload('auth-username-only.png');
    $usernameOnlyCall = $calls[array_key_last($calls)];
    verifyAto(
        $usernameOnlyMetadata['size'] === strlen($png)
        && ($usernameOnlyCall[3]['headers']['Authorization'] ?? '')
            === 'Basic ' . base64_encode('secure-user:'),
        'HTTPS with a username and empty password sends the expected Basic Auth header'
    );

    $options['url'] = 'http://ato-source.example';
    $before = count($calls);
    $insecureProxy = freshAto();
    verifyAto(
        !$insecureProxy->isConfigured() && $insecureProxy->statUpload('auth-insecure.png') === null
        && count($calls) === $before,
        'HTTP with a username and empty password is unusable without making a request'
    );

    $options['username'] = '';
    $plainProxy = freshAto();
    verifyAto(
        $plainProxy->isConfigured() && $plainProxy->statUpload('auth-plain.png')['size'] === strlen($png),
        'HTTP remains usable without a Basic Auth username'
    );
    $plainCall = $calls[array_key_last($calls)];
    verifyAto(
        !isset($plainCall[3]['headers']['Authorization'])
        && $plainCall[3]['redirection'] === 0 && $plainCall[3]['sslverify'] === true,
        'HTTP without Basic Auth sends no Authorization header, follows no redirects and retains TLS verification'
    );

    $options['password'] = 'password-without-username';
    $passwordOnlyProxy = freshAto();
    verifyAto(
        $passwordOnlyProxy->isConfigured()
        && $passwordOnlyProxy->statUpload('auth-password-only.png')['size'] === strlen($png),
        'HTTP with only a password retains the current no-auth behavior'
    );
    $passwordOnlyCall = $calls[array_key_last($calls)];
    verifyAto(
        !isset($passwordOnlyCall[3]['headers']['Authorization']),
        'a password without a username emits no Authorization header'
    );

    $settingsSentinel = new \stdClass();
    $originalStoredOptions = get_option(OptionsMedia::OPTION_NAME, $settingsSentinel);
    $originalSettingsErrors = $GLOBALS['wp_settings_errors'] ?? $settingsSentinel;
    $originalSettingsUserId = get_current_user_id();
    $settingsAdministrators = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ids']);
    if ($settingsAdministrators === []) {
        throw new RuntimeException('The settings checks require one disposable administrator.');
    }
    $settingsApiGlobals = [
        'wp_registered_settings' => $GLOBALS['wp_registered_settings'] ?? $settingsSentinel,
        'new_allowed_options' => $GLOBALS['new_allowed_options'] ?? $settingsSentinel,
        'wp_settings_sections' => $GLOBALS['wp_settings_sections'] ?? $settingsSentinel,
        'wp_settings_fields' => $GLOBALS['wp_settings_fields'] ?? $settingsSentinel,
    ];
    $optionsMedia = OptionsMedia::getInstance();
    $sanitizeCallback = [$optionsMedia, 'sanitizeOptions'];
    $sanitizeHook = 'sanitize_option_' . OptionsMedia::OPTION_NAME;
    $originalSanitizePriority = has_filter($sanitizeHook, $sanitizeCallback);
    $previousPassword = PasswordEncryption::encrypt('previous-password');
    $previousRawOptions = [
        'enabled' => false,
        'url' => 'https://previous-origin.example',
        'username' => 'previous-user',
        'password' => $previousPassword,
        'extension' => ['preserve' => 'unchanged'],
    ];
    remove_filter('ask_the_origin_options', $optFilter, PHP_INT_MAX);
    wp_set_current_user((int) $settingsAdministrators[0]);
    if ($originalSanitizePriority !== false) {
        remove_filter($sanitizeHook, $sanitizeCallback, $originalSanitizePriority);
    }
    try {
        update_option(OptionsMedia::OPTION_NAME, $previousRawOptions);
        $optionsMedia->addSettings();

        $GLOBALS['wp_settings_errors'] = [];
        update_option(OptionsMedia::OPTION_NAME, [
            'enabled' => true,
            'url' => 'https://submitted-url-user:submitted-url-password@invalid.example/?changed=1',
            'username' => 'submitted-field-user',
            'password' => 'submitted-field-password',
            'extension' => ['preserve' => 'changed'],
        ]);
        $invalidUrlOptions = get_option(OptionsMedia::OPTION_NAME, []);
        $urlErrors = get_settings_errors(OptionsMedia::OPTION_NAME);
        $urlErrorMessage = is_string($urlErrors[0]['message'] ?? null) ? $urlErrors[0]['message'] : '';
        verifyAto(
            $invalidUrlOptions === $previousRawOptions
            && $invalidUrlOptions['url'] === $previousRawOptions['url']
            && $invalidUrlOptions['username'] === $previousRawOptions['username']
            && $invalidUrlOptions['password'] === $previousRawOptions['password']
            && $invalidUrlOptions['enabled'] === $previousRawOptions['enabled']
            && $invalidUrlOptions['extension'] === $previousRawOptions['extension'],
            'an invalid URL rejects the whole candidate and preserves the prior URL, username, password envelope, '
            . 'status and extension'
        );
        verifyAto(
            count($urlErrors) === 1 && ($urlErrors[0]['code'] ?? null) === 'ask_the_origin_url'
            && $urlErrorMessage !== '' && !str_contains($urlErrorMessage, 'submitted-url-user')
            && !str_contains($urlErrorMessage, 'submitted-url-password')
            && !str_contains($urlErrorMessage, 'submitted-field-user')
            && !str_contains($urlErrorMessage, 'submitted-field-password'),
            'invalid URL rejection records one nonempty coded error without submitted credentials'
        );

        $GLOBALS['wp_settings_errors'] = [];
        update_option(OptionsMedia::OPTION_NAME, [
            'enabled' => true,
            'url' => 'http://unsafe-origin.example',
            'username' => 'username-only-user',
            'password' => '',
            'extension' => ['preserve' => 'changed'],
        ]);
        $usernameOnlyRejected = get_option(OptionsMedia::OPTION_NAME, []);
        $httpsErrors = get_settings_errors(OptionsMedia::OPTION_NAME);
        $httpsErrorMessage = is_string($httpsErrors[0]['message'] ?? null) ? $httpsErrors[0]['message'] : '';
        verifyAto(
            $usernameOnlyRejected === $previousRawOptions,
            'a saved HTTP username with an empty password is rejected atomically'
        );
        verifyAto(
            count($httpsErrors) === 1
            && ($httpsErrors[0]['code'] ?? null) === 'ask_the_origin_https_basic_auth'
            && $httpsErrorMessage !== '' && !str_contains($httpsErrorMessage, 'username-only-user'),
            'HTTP Basic Auth rejection records one nonempty coded error without the submitted username'
        );

        remove_filter($sanitizeHook, $sanitizeCallback);
        delete_option(OptionsMedia::OPTION_NAME);
        wp_set_current_user(0);
        $optionsMedia->addSettings();
        $unauthorizedOptions = get_option(OptionsMedia::OPTION_NAME, $settingsSentinel);
        $unauthorizedSanitizePriority = has_filter($sanitizeHook, $sanitizeCallback);
        if ($unauthorizedSanitizePriority !== false) {
            // Model the next authorized admin request, where request-local Settings API hooks start clean.
            remove_filter($sanitizeHook, $sanitizeCallback, $unauthorizedSanitizePriority);
        }
        wp_set_current_user((int) $settingsAdministrators[0]);
        $optionsMedia->addSettings();
        $initializedOptions = get_option(OptionsMedia::OPTION_NAME, $settingsSentinel);
        $GLOBALS['wp_settings_errors'] = [];
        update_option(OptionsMedia::OPTION_NAME, [
            'enabled' => true,
            'url' => 'http://missing-option.example',
            'username' => 'missing-option-user',
            'password' => 'missing-option-password',
        ]);
        $missingRejected = get_option(OptionsMedia::OPTION_NAME, $settingsSentinel);
        $missingErrors = get_settings_errors(OptionsMedia::OPTION_NAME);
        $missingErrorMessage = is_string($missingErrors[0]['message'] ?? null) ? $missingErrors[0]['message'] : '';
        verifyAto(
            $unauthorizedOptions === $settingsSentinel
            && $initializedOptions === [] && $missingRejected === $initializedOptions,
            'only authorized Settings API registration initializes a missing option and a rejected save leaves it '
            . 'unchanged'
        );
        verifyAto(
            count($missingErrors) === 1
            && ($missingErrors[0]['code'] ?? null) === 'ask_the_origin_https_basic_auth'
            && $missingErrorMessage !== '' && !str_contains($missingErrorMessage, 'missing-option-user')
            && !str_contains($missingErrorMessage, 'missing-option-password'),
            'the rejected initialized save records one nonempty coded error without submitted credentials'
        );

        delete_option(OptionsMedia::OPTION_NAME);
        $GLOBALS['wp_settings_errors'] = [];
        update_option(OptionsMedia::OPTION_NAME, [
            'enabled' => true,
            'url' => 'https://valid-origin.example/',
            'username' => 'valid-user',
            'password' => 'valid-password',
        ]);
        $validStoredOptions = get_option(OptionsMedia::OPTION_NAME, []);
        verifyAto(
            $validStoredOptions['enabled'] === true
            && $validStoredOptions['url'] === 'https://valid-origin.example'
            && $validStoredOptions['username'] === 'valid-user'
            && is_array($validStoredOptions['password'])
            && PasswordEncryption::decrypt($validStoredOptions['password']) === 'valid-password'
            && !str_contains(wp_json_encode($validStoredOptions['password']), 'valid-password'),
            'a valid missing-option update/add path remains decryptable after Core sanitizes it twice'
        );
    } finally {
        $currentSanitizePriority = has_filter($sanitizeHook, $sanitizeCallback);
        if ($currentSanitizePriority !== false) {
            remove_filter($sanitizeHook, $sanitizeCallback, $currentSanitizePriority);
        }
        if ($originalStoredOptions === $settingsSentinel) {
            delete_option(OptionsMedia::OPTION_NAME);
        } else {
            update_option(OptionsMedia::OPTION_NAME, $originalStoredOptions);
        }
        if ($originalSanitizePriority !== false) {
            add_filter($sanitizeHook, $sanitizeCallback, $originalSanitizePriority);
        }
        if ($originalSettingsErrors === $settingsSentinel) {
            unset($GLOBALS['wp_settings_errors']);
        } else {
            $GLOBALS['wp_settings_errors'] = $originalSettingsErrors;
        }
        foreach ($settingsApiGlobals as $global => $originalValue) {
            if ($originalValue === $settingsSentinel) {
                unset($GLOBALS[$global]);
            } else {
                $GLOBALS[$global] = $originalValue;
            }
        }
        add_filter('ask_the_origin_options', $optFilter, PHP_INT_MAX);
        wp_set_current_user($originalSettingsUserId);
    }

    foreach (['url-constant', 'username-constant'] as $constantCase) {
        $constantCommand = 'eval-file ' . escapeshellarg(__DIR__ . '/basic-auth-constants.php') . ' '
            . escapeshellarg($constantCase) . ' --path=' . escapeshellarg(ABSPATH)
            . ' --url=' . escapeshellarg(home_url()) . ' --quiet';
        $constantResult = WP_CLI::runcommand($constantCommand, [
            'launch' => true,
            'return' => 'all',
            'exit_error' => false,
        ]);
        $constantReport = json_decode(trim($constantResult->stdout), true);
        verifyAto(
            $constantResult->return_code === 0 && is_array($constantReport)
            && ($constantReport['case'] ?? null) === $constantCase
            && ($constantReport['ok'] ?? false) === true,
            $constantCase . ' is atomically rejected with one safe error and no runtime request in an isolated process'
        );
    }

    $options = ['enabled' => true, 'url' => 'https://ato-source.example', 'username' => 'test', 'password' => 'first'];
    $calls = [];
    $proxy = freshAto();
    $missing = false;
    $one = $proxy->openUpload('remote.png', $missing, $deadline);
    verifyAto(
        $one !== null && !$missing && $deadline > time(),
        'first remote download returns fresh bytes and a deadline'
    );
    $cachePath = stream_get_meta_data($one->stream)['uri'];
    verifyAto(
        str_ends_with($cachePath, '.png') && (fileperms($cachePath) & 0777) === 0600,
        'completed download is moved into private cache'
    );
    verifyAto(
        glob($root . '/ask-the-origin-*.tmp') === [],
        'successful publication leaves no loose download or staging copy'
    );
    $two = $proxy->openUpload('remote.png', $missing, $deadline2);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Compare bounded reads and independent offsets of native reader handles.
    verifyAto(fread($one->stream, 8) === fread($two->stream, 8), 'cached readers have independent offsets');
    $one->close();
    $two->close();
    verifyAto(count($calls) === 1 && $deadline === $deadline2, 'same request reuses cache without renewing freshness');
    $proxy = freshAto();
    verifyAto(
        bytesAto($proxy->openUpload('remote.png')) === $png && count($calls) === 1,
        'new request reuses cached bodies'
    );
    verifyAto(
        $proxy->statUpload('remote.png')['size'] === strlen($png) && count($calls) === 1,
        'cached bytes satisfy metadata without HEAD'
    );
    verifyAto($fixtureFilesystem->chmod($root, 0500), 'fixture temporary parent becomes read-only');
    clearstatcache();
    try {
        $probe = freshAto()->openUpload('remote.png');
        verifyAto(
            is_readable($cachePath) && $probe !== null,
            'readable cached bytes survive a read-only temporary parent'
        );
        $probe?->close();
    } finally {
        verifyAto($fixtureFilesystem->chmod($root, 0700), 'fixture temporary parent permissions are restored');
        clearstatcache();
        freshAto();
    }
    verifyAto($fixtureFilesystem->touch($cachePath, time() - 250), 'fixture cache freshness is reduced');
    clearstatcache();
    $reader = freshAto()->openUpload('remote.png', $missing, $remaining);
    $policy = (new ReflectionMethod(WordPress::class, 'cacheControl'))->invoke(null, $remaining);
    verifyAto(
        $remaining - time() <= 50 && str_contains($policy, 'must-revalidate') && !str_contains($policy, 'stale-while'),
        'browser receives only remaining cache freshness'
    );
    $reader->close();
    foreach ([403, 500, 'error'] as $failure) {
        verifyAto($fixtureFilesystem->touch($cachePath, time() - 301), 'fixture cache entry is expired');
        clearstatcache();
        $status = $failure;
        verifyAto(
            freshAto()->openUpload('remote.png', $missing) === null && !$missing,
            'expired bytes are not served after ' . $failure
        );
    }
    $status = 200;
    $body = $png . 'new';
    verifyAto(
        bytesAto(freshAto()->openUpload('remote.png')) === $body,
        'expired download refreshes with changed source bytes'
    );
    $before = count($calls);
    $options['password'] = 'second';
    verifyAto(
        bytesAto(freshAto()->openUpload('remote.png')) === $body && count($calls) === $before + 1,
        'credentials isolate persistent cache entries'
    );
    $options['password'] = 'first';
    $options['url'] = 'https://other-source.example';
    $before = count($calls);
    verifyAto(
        bytesAto(freshAto()->openUpload('remote.png')) === $body && count($calls) === $before + 1,
        'source URLs isolate persistent cache entries'
    );
    $options['url'] = 'https://ato-source.example';
    verifyAto(
        $fixtureFilesystem->put_contents($root . '/uploads/remote.png', 'local', 0600),
        'private local-precedence fixture is written'
    );
    $before = count($calls);
    verifyAto(
        bytesAto(freshAto()->openUpload('remote.png')) === 'local' && count($calls) === $before,
        'physical local media takes precedence over a fresh cache'
    );
    verifyAto(
        $fixtureFilesystem->delete($root . '/uploads/remote.png', false, 'f'),
        'fixture-owned local override is removed independently of WordPress deletion filters'
    );
    verifyAto(
        $fixtureFilesystem->delete($cachePath, false, 'f'),
        'fixture-owned cache entry is removed to simulate host deletion'
    );
    $before = count($calls);
    verifyAto(
        bytesAto(freshAto()->openUpload('remote.png')) === $body && count($calls) === $before + 1,
        'host-deleted entry downloads again normally'
    );
    $directory = dirname($cachePath);
    verifyAto($fixtureFilesystem->chmod($directory, 0500), 'fixture cache directory becomes read-only');
    clearstatcache();
    $reader = freshAto()->openUpload('fallback.png', $missing, $fallbackDeadline);
    verifyAto(
        $reader !== null && str_ends_with(stream_get_meta_data($reader->stream)['uri'], '.tmp'),
        'unwritable cache still delivers validated request-local bytes'
    );
    $reader->close();
    verifyAto($fixtureFilesystem->chmod($directory, 0700), 'fixture cache directory permissions are restored');
    clearstatcache();
    $body = $png;
    freshAto();
    $before = count($calls);
    $url = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), 200, 100);
    verifyAto(
        is_string($url) && str_contains($url, '/ask-the-origin/v1/timber/resize/'),
        'rendering emits a signed REST image URL'
    );
    verifyAto(count($calls) === $before, 'cold rendering makes no derivative or original HTTP requests');
    verifyAto(
        Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), 200, 100) === $url,
        'image URLs are deterministic across operations'
    );
    $recipe = recipeAto($url);
    $target = $recipe['target'];
    verifyAto(
        !isset($recipe['password'], $recipe['username'], $recipe['url']),
        'recipe contains no source credentials or remote URL'
    );
    $generated = imageAto($url, $generatedDeadline);
    verifyAto($generated !== null, 'remote 404 generates and retains the exact derivative');
    $generatedPath = stream_get_meta_data($generated->stream)['uri'];
    $dimensions = getimagesize($generatedPath);
    verifyAto($dimensions[0] === 200 && $dimensions[1] === 100, 'native operation produces the requested dimensions');
    $generated->close();
    verifyAto(count($calls) === $before + 2, 'generation requests the derivative then downloads the original once');
    $unscoped = str_replace('/timber/resize/', '/resize/', routeAto($url));
    verifyAto(
        rest_do_request(new WP_REST_Request('GET', $unscoped))->get_status() === 404,
        'old unscoped route is not registered'
    );
    verifyAto(
        rest_do_request(new WP_REST_Request(
            'GET',
            '/ask-the-origin/v1/wordpress/media/test'
        ))->get_status() === 404,
        'unused integration endpoints are not exposed'
    );
    $sourceReader = freshAto()->openUpload('source.png');
    $sourcePath = stream_get_meta_data($sourceReader->stream)['uri'];
    $sourceReader->close();
    verifyAto($fixtureFilesystem->touch($sourcePath, time() - 250), 'fixture source freshness is reduced');
    verifyAto($fixtureFilesystem->touch($generatedPath, time() - 301), 'fixture generated derivative is expired');
    clearstatcache();
    $before = count($calls);
    freshAto();
    Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), 200, 100);
    verifyAto(count($calls) === $before, 'expired cached derivatives still cause no render-time HTTP');
    $generated = imageAto($url, $generatedDeadline);
    verifyAto(
        $generated !== null && $generatedDeadline - time() <= 50,
        'generation does not stack another five minutes onto cached originals'
    );
    $generated->close();
    verifyAto(count($calls) === $before + 1, 'regeneration reuses the cached original');
    $before = count($calls);
    freshAto();
    Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), 200, 100);
    $warmReader = imageAto($url);
    $warmReader->close();
    verifyAto(count($calls) === $before, 'fresh generated derivative avoids all HTTP');
    $policy = (new ReflectionMethod(WordPress::class, 'cacheControl'))->invoke(null, $generatedDeadline, true);
    verifyAto(
        str_contains($policy, 'stale-while-revalidate=60') && !str_contains($policy, 'must-revalidate'),
        'REST images enable browser-only stale-while-revalidate'
    );
    $before = count($calls);
    verifyAto(
        str_ends_with(routeAto($url), '/source.png') && strlen($recipe['sig']) === 43,
        'readable original filename and compact full-strength signature'
    );
    $tampering = ['sig' => str_repeat('0', 43), 'width' => '201', 'height' => '101',
        'crop' => 'top', 'target' => 'different.png'];
    foreach ($tampering as $key => $value) {
        $bad = add_query_arg($key, $value, $url);
        verifyAto(
            rest_do_request(requestAto($bad))->get_status() === 403 && count($calls) === $before,
            'modified ' . $key . ' fails before media access'
        );
    }
    $request = requestAto(str_replace('/source.png?', '/other.png?', $url));
    verifyAto(rest_do_request($request)->get_status() === 403 && count($calls) === $before, 'source path is signed');
    $request = requestAto($url);
    $request->set_query_params(array_reverse($recipe, true));
    $data = rest_do_request($request)->get_data();
    verifyAto(isset($data['file']), 'query order does not change signature verification');
    $data['file']->close();
    $request = requestAto($url);
    $request->set_body_params(['width' => '999','target' => 'evil.png']);
    $data = rest_do_request($request)->get_data();
    verifyAto(isset($data['file']), 'body cannot override signed query values');
    $data['file']->close();
    $request = requestAto($url);
    $bad = $recipe;
    $bad['width'] = ['200'];
    $request->set_query_params($bad);
    verifyAto(
        rest_do_request($request)->get_status() === 403 && count($calls) === $before,
        'array parameters rejected before media access'
    );
    $options['password'] = 'changed';
    verifyAto(
        imageAto($url) === null && $GLOBALS['last_ato_status'] === 403 && count($calls) === $before,
        'source credential changes invalidate old signed URLs'
    );
    $options['password'] = 'first';
    $options['enabled'] = false;
    verifyAto(imageAto($url) === null && count($calls) === $before, 'disabled proxy cannot serve an old signed recipe');
    $options['enabled'] = true;
    $request = requestAto($url);
    $request->set_query_params($recipe + ['_envelope' => '1']);
    verifyAto(
        rest_do_request($request)->get_status() === 403 && count($calls) === $before,
        'JSON response envelopes cannot capture binary readers'
    );
    $request = requestAto($url);
    $request->set_query_params($recipe + ['source' => 'wrong']);
    $response = rest_do_request($request);
    $data = $response->get_data();
    verifyAto(
        $response->get_status() === 200 && count($calls) === $before,
        'query parameters cannot override signed route values'
    );
    $data['file']->close();
    $head = imageAto($url, $unused, 'HEAD');
    verifyAto($head !== null && count($calls) === $before, 'HEAD resolves the same fresh cached representation');
    $head->close();
    verifyAto(
        $fixtureFilesystem->put_contents($root . '/uploads/' . $target, $png, 0600),
        'private local derivative fixture is written'
    );
    verifyAto(
        bytesAto(imageAto($url)) === $png && count($calls) === $before,
        'new local derivative takes precedence through an existing REST URL'
    );
    verifyAto(
        !str_contains(
            Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), 200, 100),
            '/ask-the-origin/v1/'
        ),
        'existing local derivative keeps its native URL'
    );
    verifyAto(
        $fixtureFilesystem->delete($root . '/uploads/' . $target, false, 'f'),
        'fixture-owned local derivative is removed'
    );
    $plainFilter = static fn() => '';
    add_filter('pre_option_permalink_structure', $plainFilter);
    $plain = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), '177', 0, false);
    remove_filter('pre_option_permalink_structure', $plainFilter);
    $reader = imageAto($plain);
    verifyAto(
        str_contains($plain, 'rest_route=') && $reader !== null,
        'plain permalinks, zero height, string width and false crop round-trip'
    );
    $reader->close();
    $derivativeStatus = 200;
    $unicode = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source-é.png'), 179, 89);
    $reader = imageAto($unicode);
    verifyAto(
        str_contains(routeAto($unicode), 'source-%C3%A9.png') && $reader !== null,
        'Unicode source and target filenames round-trip'
    );
    $reader->close();
    $derivativeStatus = 404;
    foreach ([403, 500, 'error'] as $failure) {
        $derivativeStatus = $failure;
        freshAto();
        $before = count($calls);
        $failureUrl = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), 201, 101);
        verifyAto(count($calls) === $before, 'error-case render does not probe upstream');
        verifyAto(
            imageAto($failureUrl) === null && $GLOBALS['last_ato_status'] === 502 && count($calls) === $before + 1,
            'no fallback generation after derivative ' . $failure
        );
    }
    $derivativeStatus = 404;
    verifyAto(glob($root . '/uploads/*') === [], 'generation never writes into uploads');
    require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
    require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
    /** Reproduce native Timber saving an unchanged image after an editor crop failure. */
    // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- CLI-only image-editor fixture.
    class AtoReviewFailedCrop extends WP_Image_Editor_GD
    {
        public function crop($src_x, $src_y, $src_w, $src_h, $dst_w = null, $dst_h = null, $src_abs = false)
        {
            return new WP_Error('ato_review_crop_failure', 'Deliberate crop failure');
        }
    }
    $editorFilter = static fn() => [AtoReviewFailedCrop::class];
    add_filter('wp_image_editors', $editorFilter, PHP_INT_MAX);
    try {
        freshAto();
        $cropUrl = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), 155, 77);
        $probe = imageAto($cropUrl);
        verifyAto(
            $probe === null && $GLOBALS['last_ato_status'] === 502,
            'failed native cropping cannot publish the original as a derivative'
        );
        $probe?->close();
    } finally {
        remove_filter('wp_image_editors', $editorFilter, PHP_INT_MAX);
    }
    verifyAto(
        imageSizeAto($cropUrl) === [155, 77],
        'failed cropping does not poison the cache and a later attempt can recover'
    );

    /** Count construction without changing the native GD resize implementation. */
    // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- CLI-only image-editor fixture.
    class AtoCountingEditor extends WP_Image_Editor_GD
    {
        public function __construct($file)
        {
            ++$GLOBALS['ato_editor_count'];
            parent::__construct($file);
        }
    }
    $GLOBALS['ato_editor_count'] = 0;
    $countingEditorFilter = static fn() => [AtoCountingEditor::class];
    $adapter = (new ReflectionClass(Adapter::class))->newInstanceWithoutConstructor();
    $pixelMethod = new ReflectionMethod(Adapter::class, 'pixelLimit');
    $fitsMethod = new ReflectionMethod(Adapter::class, 'fitsPixelLimit');
    $numericErrors = [];
    $numericErrorHandler = static function ($severity, $message, $file, $line) use (&$numericErrors) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Respect @ suppression in CLI fixtures.
        if (!(error_reporting() & $severity)) {
            return false;
        }
        $numericErrors[] = [$severity, $message, $file, $line];
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only warning promotion, not output.
        throw new ErrorException($message, 0, $severity, $file, $line);
    };
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Warnings fail numeric boundary checks.
    set_error_handler($numericErrorHandler);
    try {
        verifyAto(
            $pixelMethod->invoke($adapter) === 2560 * 2560
            && $fitsMethod->invoke($adapter, 2560, 2560, 1, 2560 * 2560)
            && !$fitsMethod->invoke($adapter, 2141, 3061, 1, 2560 * 2560)
            && $fitsMethod->invoke($adapter, PHP_INT_MAX, 1, 1, PHP_INT_MAX)
            && !$fitsMethod->invoke($adapter, PHP_INT_MAX, 1, 2, PHP_INT_MAX)
            && !$fitsMethod->invoke($adapter, PHP_INT_MAX, PHP_INT_MAX, 1, PHP_INT_MAX)
            && !$fitsMethod->invoke($adapter, 1, 1, PHP_INT_MAX, 2560 * 2560)
            && $numericErrors === [],
            'pixel checks accept exact boundaries and reject aggregate overflow without warnings'
        );
    } finally {
        restore_error_handler();
    }

    $pixelPolicy = 320 * 160;
    $pixelFilter = static function ($default) use (&$pixelPolicy) {
        return $pixelPolicy;
    };
    add_filter('ask_the_origin_timber_pixel_limit', $pixelFilter, PHP_INT_MAX);
    add_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);
    try {
        $body = $png;
        $derivativeStatus = 200;
        $pixelPolicy = 0;
        freshAto();
        $before = count($calls);
        $beforeEditors = $GLOBALS['ato_editor_count'];
        $directUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-policy-direct.png'),
            400,
            200
        );
        $direct = imageAto($directUrl);
        $directTarget = basename(recipeAto($directUrl)['target']);
        verifyAto(
            $direct !== null
            && requestsAto($calls, $before) === [['GET', $directTarget, 200]]
            && $GLOBALS['ato_editor_count'] === $beforeEditors,
            'a direct derivative bypasses disabled generation without source retrieval or editing'
        );
        $direct->close();

        $derivativeStatus = 404;
        foreach ([0, -1, '51200', 51200.0, 2560 * 2560 + 1, PHP_INT_MAX, [], null] as $invalidPolicy) {
            $pixelPolicy = $invalidPolicy;
            freshAto();
            $before = count($calls);
            $beforeEditors = $GLOBALS['ato_editor_count'];
            $invalidUrl = Timber\ImageHelper::resize(
                home_url('/ato-unified-uploads/source-policy-' . count($calls) . '.png'),
                200,
                100
            );
            $invalidTarget = basename(recipeAto($invalidUrl)['target']);
            verifyAto(
                imageAto($invalidUrl) === null
                && requestsAto($calls, $before) === [['GET', $invalidTarget, 404]]
                && $GLOBALS['ato_editor_count'] === $beforeEditors
                && glob($directory . '/ask-the-origin-*') === [],
                'disabled, oversized or malformed pixel policy fails closed after the target 404'
            );
        }
        $pixelPolicy = PHP_INT_MAX;
        $numericErrors = [];
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Warnings fail numeric policy checks.
        set_error_handler($numericErrorHandler);
        try {
            verifyAto(
                $pixelMethod->invoke($adapter) === null && $numericErrors === [],
                'PHP_INT_MAX cannot raise the non-filterable generation ceiling'
            );
        } finally {
            restore_error_handler();
        }

        $pixelPolicy = 320 * 160;
        freshAto();
        $before = count($calls);
        $beforeEditors = $GLOBALS['ato_editor_count'];
        $overUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-policy-explicit.png'),
            321,
            160
        );
        $overTarget = basename(recipeAto($overUrl)['target']);
        verifyAto(
            imageAto($overUrl) === null
            && requestsAto($calls, $before) === [['GET', $overTarget, 404]]
            && $GLOBALS['ato_editor_count'] === $beforeEditors
            && glob($directory . '/ask-the-origin-*') === [],
            'explicit over-policy output stops after target 404 before source, editor and staging'
        );

        foreach ([(string) PHP_INT_MAX, '9223372036854775807.0', '9.223372036854775807e18'] as $extremeWidth) {
            freshAto();
            $before = count($calls);
            $numericErrors = [];
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Warnings fail numeric request checks.
            set_error_handler($numericErrorHandler);
            try {
                $extremeUrl = Timber\ImageHelper::resize(
                    home_url('/ato-unified-uploads/source-policy-extreme-' . count($calls) . '.png'),
                    $extremeWidth,
                    '1'
                );
                $extremeTarget = basename(recipeAto($extremeUrl)['target']);
                verifyAto(
                    imageAto($extremeUrl) === null
                    && requestsAto($calls, $before) === [['GET', $extremeTarget, 404]]
                    && $numericErrors === [],
                    'extreme numeric spelling fails policy normalization without warnings or source retrieval'
                );
            } finally {
                restore_error_handler();
            }
        }

        $signedUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-policy-signed.png'),
            200,
            100
        );
        $pixelPolicy = 0;
        freshAto();
        $before = count($calls);
        verifyAto(
            imageAto($signedUrl) === null && count($calls) === $before + 1,
            'a previously signed URL is blocked at execution after generation policy is lowered'
        );
        $pixelPolicy = 320 * 160;
        freshAto();
        verifyAto(
            imageSizeAto($signedUrl) === [200, 100],
            'restoring generation policy permits the same unchanged signed URL again'
        );

        $pixelPolicy = 320 * 160;
        freshAto();
        $beforeEditors = $GLOBALS['ato_editor_count'];
        $inferredExact = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-inferred-exact.png'),
            320,
            0,
            false
        );
        verifyAto(
            imageSizeAto($inferredExact) === [320, 160]
            && $GLOBALS['ato_editor_count'] === $beforeEditors + 1,
            'zero-axis inference accepts the exact output and source pixel boundary'
        );

        freshAto();
        $before = count($calls);
        $beforeEditors = $GLOBALS['ato_editor_count'];
        $inferredOver = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-inferred-over.png'),
            321,
            0,
            false
        );
        $inferredTarget = basename(recipeAto($inferredOver)['target']);
        verifyAto(
            imageAto($inferredOver) === null
            && requestsAto($calls, $before) === [
                ['GET', $inferredTarget, 404],
                ['GET', 'source-inferred-over.png', 200],
            ]
            && $GLOBALS['ato_editor_count'] === $beforeEditors
            && glob($directory . '/ask-the-origin-*') === [],
            'over-budget inferred output requests target then source and stops before editor and staging'
        );

        $overSource = imagecreatetruecolor(321, 160);
        imagefill($overSource, 0, 0, imagecolorallocate($overSource, 20, 30, 180));
        ob_start();
        imagepng($overSource);
        $body = ob_get_clean();
        imagedestroy($overSource);
        freshAto();
        $before = count($calls);
        $beforeEditors = $GLOBALS['ato_editor_count'];
        $sourceOverUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-area-over.png'),
            100,
            50
        );
        $sourceOverTarget = basename(recipeAto($sourceOverUrl)['target']);
        verifyAto(
            imageAto($sourceOverUrl) === null
            && requestsAto($calls, $before) === [
                ['GET', $sourceOverTarget, 404],
                ['GET', 'source-area-over.png', 200],
            ]
            && $GLOBALS['ato_editor_count'] === $beforeEditors
            && glob($directory . '/ask-the-origin-*') === [],
            'an oversized source requests target then source and stops before editor and staging'
        );
    } finally {
        $body = $png;
        $derivativeStatus = 404;
        remove_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);
        remove_filter('ask_the_origin_timber_pixel_limit', $pixelFilter, PHP_INT_MAX);
        freshAto();
    }

    $outputDimensionsMethod = new ReflectionMethod(Adapter::class, 'outputDimensions');
    $numericErrors = [];
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Warnings fail inference checks.
    set_error_handler($numericErrorHandler);
    try {
        verifyAto(
            $outputDimensionsMethod->invoke(
                $adapter,
                ['width' => 0, 'height' => 192.49999999999989],
                3,
                7
            ) === [82, 193]
            && $outputDimensionsMethod->invoke(
                $adapter,
                ['width' => 189.99999999999929, 'height' => 0],
                4,
                3
            ) === [190, 143]
            && $numericErrors === [],
            'dimension inference preserves Timber floating operation order at inverse rounding boundaries'
        );
    } finally {
        restore_error_handler();
    }

    /** Replace the reusable source pathname while the editor opens its request-owned snapshot. */
    // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- CLI-only image-editor fixture.
    class AtoReplacingSourceEditor extends WP_Image_Editor_GD
    {
        public function __construct($file)
        {
            ++$GLOBALS['ato_replacing_editor_count'];
            $source = $GLOBALS['ato_replace_source_path'];
            $old = $source . '.opened';
            $filesystem = $GLOBALS['ato_fixture_filesystem'];
            $GLOBALS['ato_editor_received_snapshot'] = $file !== $source && is_readable($file)
                && (fileperms($file) & 0777) === 0400;
            $GLOBALS['ato_editor_snapshot_path'] = $file;
            $GLOBALS['ato_source_replaced'] = $filesystem->move($source, $old, true)
                && $filesystem->put_contents($source, $GLOBALS['ato_replacement_source'], 0600);
            parent::__construct($file);
        }
    }
    $replacementImage = imagecreatetruecolor(100, 300);
    imagefill($replacementImage, 0, 0, imagecolorallocate($replacementImage, 10, 160, 80));
    ob_start();
    imagepng($replacementImage);
    $GLOBALS['ato_replacement_source'] = ob_get_clean();
    imagedestroy($replacementImage);
    $GLOBALS['ato_fixture_filesystem'] = $fixtureFilesystem;
    $GLOBALS['ato_replacing_editor_count'] = 0;
    $GLOBALS['ato_editor_received_snapshot'] = false;
    $GLOBALS['ato_source_replaced'] = false;
    $snapshotSource = 'source-snapshot-race.png';
    $snapshotProxy = freshAto();
    $remoteIdentityMethod = new ReflectionMethod($snapshotProxy, 'remoteIdentity');
    $snapshotIdentity = $remoteIdentityMethod->invoke($snapshotProxy, $snapshotSource, 'image/png');
    $GLOBALS['ato_replace_source_path'] = $directory . '/'
        . hash('sha256', serialize(['ask-the-origin', $snapshotIdentity['key']])) . '.png';
    $replacingEditorFilter = static fn() => [AtoReplacingSourceEditor::class];
    add_filter('wp_image_editors', $replacingEditorFilter, PHP_INT_MAX);
    try {
        $body = $png;
        $snapshotUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/' . $snapshotSource),
            200,
            0,
            false
        );
        verifyAto(
            imageSizeAto($snapshotUrl) === [200, 100]
            && $GLOBALS['ato_replacing_editor_count'] === 1
            && $GLOBALS['ato_editor_received_snapshot']
            && !file_exists($GLOBALS['ato_editor_snapshot_path'])
            && $GLOBALS['ato_source_replaced'],
            'preflight and native decode use the same snapshot when the reusable source path is replaced'
        );
    } finally {
        remove_filter('wp_image_editors', $replacingEditorFilter, PHP_INT_MAX);
        unset(
            $GLOBALS['ato_fixture_filesystem'],
            $GLOBALS['ato_replacement_source'],
            $GLOBALS['ato_replace_source_path'],
            $GLOBALS['ato_editor_snapshot_path']
        );
        $body = $png;
        freshAto();
    }

    $thinImage = imagecreatetruecolor(1000, 1);
    ob_start();
    imagepng($thinImage);
    $body = ob_get_clean();
    imagedestroy($thinImage);
    add_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);
    try {
        freshAto();
        $thinUrl = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source-thin.png'), 100, 0, false);
        verifyAto(imageSizeAto($thinUrl) === [100, 1], 'no-crop static resize keeps a one-pixel inferred axis');
    } finally {
        remove_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);
        $body = $png;
        freshAto();
    }

    $dimensionCases = [
        [0, 81, 162, 81],
        [161, 0, 161, 81],
        [320, 160, 320, 160],
        [401, 201, 401, 201],
        [101.6, 50.6, 102, 51],
    ];
    foreach ($dimensionCases as [$w, $h, $ew, $eh]) {
        freshAto();
        $dimensionUrl = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), $w, $h, false);
        verifyAto(
            imageSizeAto($dimensionUrl) === [$ew, $eh],
            'native PNG dimensions survive inference, no-op, upscaling and rounding'
        );
    }
    foreach (['default','center','top','bottom','left','right','top-center','bottom-center'] as $crop) {
        freshAto();
        $reader = imageAto(Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.png'), 101, 51, $crop));
        verifyAto($reader !== null, 'native crop position remains supported: ' . $crop);
        $reader?->close();
    }

    /** Pad an otherwise native image output to a controlled byte boundary. */
    // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- CLI-only image-editor fixture.
    class AtoSizedOutputEditor extends WP_Image_Editor_GD
    {
        public function __construct($file)
        {
            ++$GLOBALS['ato_sized_editor_count'];
            parent::__construct($file);
        }

        public function save($destfilename = null, $mime_type = null)
        {
            $result = parent::save($destfilename, $mime_type);
            if (is_wp_error($result)) {
                return $result;
            }
            $current = filesize($result['path']);
            $padding = $GLOBALS['ato_sized_output_bytes'] - $current;
            if ($padding > 0) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Controlled test editor appends to its own native output.
                $handle = fopen($result['path'], 'ab');
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Controlled test editor pads its own native output.
                fwrite($handle, str_repeat("\0", $padding));
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the controlled test editor output.
                fclose($handle);
            }
            clearstatcache(true, $result['path']);
            $GLOBALS['ato_actual_output_bytes'] = filesize($result['path']);
            return $result;
        }
    }
    $GLOBALS['ato_sized_editor_count'] = 0;
    $GLOBALS['ato_sized_output_bytes'] = 65536;
    $outputByteLimit = 65536;
    $outputLimitFilter = static function ($default) use (&$outputByteLimit) {
        return $outputByteLimit;
    };
    $sizedEditorFilter = static fn() => [AtoSizedOutputEditor::class];
    add_filter('upload_size_limit', $outputLimitFilter, PHP_INT_MAX);
    add_filter('wp_image_editors', $sizedEditorFilter, PHP_INT_MAX);
    try {
        $body = $png;
        freshAto();
        $exactByteUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-output-exact.png'),
            120,
            60
        );
        $exactByteReader = imageAto($exactByteUrl);
        verifyAto(
            $exactByteReader !== null && $exactByteReader->size === $outputByteLimit
            && $GLOBALS['ato_sized_editor_count'] === 1,
            'generated output at the exact current byte cap is published after the editor runs'
        );
        $exactByteReader?->close();

        $GLOBALS['ato_sized_output_bytes'] = $outputByteLimit + 1;
        freshAto();
        $beforeEditors = $GLOBALS['ato_sized_editor_count'];
        $overByteUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-output-over.png'),
            121,
            61
        );
        $target = recipeAto($overByteUrl)['target'];
        $cacheKey = $remoteIdentityMethod->invoke($snapshotProxy, $target, 'image/png')['key'];
        $cacheEntry = $directory . '/' . (new ReflectionMethod(FileCache::class, 'identity'))->invoke(
            new FileCache('png'),
            $cacheKey
        );
        verifyAto(
            imageAto($overByteUrl) === null
            && $GLOBALS['ato_sized_editor_count'] === $beforeEditors + 1
            && $GLOBALS['ato_actual_output_bytes'] === $outputByteLimit + 1
            && !file_exists($cacheEntry)
            && glob($directory . '/ask-the-origin-*') === [],
            'generated output at cap plus one is rejected after editing without publication or staging residue'
        );

        $GLOBALS['ato_sized_output_bytes'] = $outputByteLimit;
        freshAto();
        $beforeEditors = $GLOBALS['ato_sized_editor_count'];
        verifyAto(
            imageSizeAto($overByteUrl) === [121, 61]
            && $GLOBALS['ato_sized_editor_count'] === $beforeEditors + 1,
            'a valid retry regenerates cap-plus-one output instead of reusing a rejected cache entry'
        );
    } finally {
        remove_filter('wp_image_editors', $sizedEditorFilter, PHP_INT_MAX);
        remove_filter('upload_size_limit', $outputLimitFilter, PHP_INT_MAX);
        unset(
            $GLOBALS['ato_sized_editor_count'],
            $GLOBALS['ato_sized_output_bytes'],
            $GLOBALS['ato_actual_output_bytes']
        );
        freshAto();
    }
    $probeFile = TemporaryFile::create();
    verifyAto($fixtureFilesystem->put_contents($probeFile, 'review', 0600), 'private reader probe is written');
    $probeReader = MediaFile::open($probeFile, 'image/png');
    // This deliberately non-removable buffer lasts until this isolated CLI process exits.
    ob_start(null, 0, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE);
    $upperRequest = requestAto(str_replace('/timber/resize/', '/TIMBER/RESIZE/', $url));
    $upperResponse = rest_do_request($upperRequest);
    $upperData = $upperResponse->get_data();
    $upperServed = $adapter->serveImage(false, $upperResponse, $upperRequest);
    verifyAto(
        !$upperServed && $upperResponse->get_status() === 500 && wp_json_encode($upperResponse->get_data()) !== false,
        'uppercase routes reach binary handling and produce serializable delivery errors'
    );
    ($upperData['file'] ?? null)?->close();
    $response = new WP_REST_Response(['file' => $probeReader,'expires' => time() + 300]);
    $request = new WP_REST_Request('GET', '/ask-the-origin/v1/timber/resize/source.png');
    $served = $adapter->serveImage(false, $response, $request);
    verifyAto(
        !$served
        && $response->get_status() === 500
        && !is_resource($probeReader->stream)
        && !isset($response->get_data()['file']),
        'failed binary delivery closes the reader and reports failure without serializing it'
    );
    TemporaryFile::remove($probeFile);
    $jpeg = imagecreatetruecolor(320, 160);
    ob_start();
    imagejpeg($jpeg);
    $body = ob_get_clean();
    imagedestroy($jpeg);
    freshAto();
    $jpegUrl = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.jpg'), 200, 100);
    $jpegReader = imageAto($jpegUrl);
    verifyAto(
        $jpegReader !== null
        && wp_getimagesize(stream_get_meta_data($jpegReader->stream)['uri'])['mime'] === 'image/jpeg',
        'native JPEG generation works with direct staging files'
    );
    $jpegReader->close();
    $convert = static fn($formats) => ['image/jpeg' => 'image/webp'];
    add_filter('image_editor_output_format', $convert, PHP_INT_MAX);
    freshAto();
    $converted = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.jpg'), 123, 61);
    $convertedReader = imageAto($converted);
    remove_filter('image_editor_output_format', $convert, PHP_INT_MAX);
    verifyAto($convertedReader === null, 'unexpected editor format cannot masquerade as the requested JPEG');
    verifyAto(
        glob($directory . '/ask-the-origin-*') === [],
        'unexpected editor output leaves no staging siblings behind'
    );
    $gifFramesMethod = new ReflectionMethod(Adapter::class, 'gifFrames');
    $exactFrameGif = TemporaryFile::create('gif');
    $overFrameGif = TemporaryFile::create('gif');
    $exactWorkGif = TemporaryFile::create('gif');
    $overWorkGif = TemporaryFile::create('gif');
    verifyAto(
        is_string($exactFrameGif) && is_string($overFrameGif)
        && is_string($exactWorkGif) && is_string($overWorkGif),
        'compact GIF parser-limit fixtures are allocated privately'
    );
    verifyAto(
        $fixtureFilesystem->put_contents($exactFrameGif, gifAto(2560), 0600)
        && $fixtureFilesystem->put_contents($overFrameGif, gifAto(2561), 0600)
        && $fixtureFilesystem->put_contents($exactWorkGif, gifAto(1, 5119, false, true), 0600)
        && $fixtureFilesystem->put_contents($overWorkGif, gifAto(1, 5119, true, true), 0600),
        'compact GIF frame and structural-work boundaries are written'
    );
    verifyAto(
        $gifFramesMethod->invoke($adapter, $exactFrameGif, 1, 1, 2560 * 2560) === 2560
        && $gifFramesMethod->invoke($adapter, $overFrameGif, 1, 1, 2560 * 2560) === null,
        'GIF frame ceiling accepts exactly 2560 descriptors and rejects one more'
    );
    verifyAto(
        $gifFramesMethod->invoke($adapter, $exactWorkGif, 1, 1, 2560 * 2560) === 1
        && $gifFramesMethod->invoke($adapter, $overWorkGif, 1, 1, 2560 * 2560) === null,
        'GIF parser accepts exactly 10240 structural steps and rejects one more'
    );
    $body = $fixtureFilesystem->get_contents($overFrameGif);
    freshAto();
    add_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);
    try {
        $before = count($calls);
        $beforeEditors = $GLOBALS['ato_editor_count'];
        $overFrameUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-gif-frame-cap.gif'),
            1,
            1
        );
        $overFrameTarget = basename(recipeAto($overFrameUrl)['target']);
        verifyAto(
            imageAto($overFrameUrl) === null
            && requestsAto($calls, $before) === [
                ['GET', $overFrameTarget, 404],
                ['GET', 'source-gif-frame-cap.gif', 200],
            ]
            && $GLOBALS['ato_editor_count'] === $beforeEditors,
            'a GIF one frame over the ceiling fails before editor construction'
        );

        $body = $fixtureFilesystem->get_contents($overWorkGif);
        freshAto();
        $beforeEditors = $GLOBALS['ato_editor_count'];
        $overWorkUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-gif-work-cap.gif'),
            1,
            1
        );
        verifyAto(
            imageAto($overWorkUrl) === null
            && $GLOBALS['ato_editor_count'] === $beforeEditors,
            'a GIF one structural step over the ceiling fails before editor construction'
        );

        $body = gifAto(2);
        $mismatchProbe = TemporaryFile::create('gif');
        verifyAto(
            $fixtureFilesystem->put_contents($mismatchProbe, $body, 0600)
            && $gifFramesMethod->invoke($adapter, $mismatchProbe, 1, 1, 2560 * 2560) === 2
            && !Timber\ImageHelper::is_animated_gif($mismatchProbe),
            'multiple descriptors without Timber graphics-control signatures remain structurally budgeted but static'
        );
        TemporaryFile::remove($mismatchProbe);
        freshAto();
        $beforeEditors = $GLOBALS['ato_editor_count'];
        $mismatchUrl = Timber\ImageHelper::resize(
            home_url('/ato-unified-uploads/source-gif-detector-mismatch.gif'),
            2,
            2
        );
        $mismatchReader = imageAto($mismatchUrl);
        $mismatchPath = $mismatchReader === null ? '' : stream_get_meta_data($mismatchReader->stream)['uri'];
        verifyAto(
            $mismatchReader !== null
            && $GLOBALS['ato_editor_count'] === $beforeEditors + 1
            && $gifFramesMethod->invoke($adapter, $mismatchPath, 2, 2, 2560 * 2560) === 1,
            'Timber static GIF execution emits and validates one frame despite multiple source descriptors'
        );
        $mismatchReader?->close();
    } finally {
        remove_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);
        foreach ([$exactFrameGif, $overFrameGif, $exactWorkGif, $overWorkGif] as $gifFixture) {
            TemporaryFile::remove($gifFixture);
        }
        $body = $png;
        freshAto();
    }

    if (class_exists(Imagick::class)) {
        $animation = new Imagick();
        foreach (['red', 'blue'] as $color) {
            $frame = new Imagick();
            $frame->newImage(320, 160, $color);
            $frame->setImageFormat('gif');
            $frame->setImageDelay(20);
            $animation->addImage($frame);
        }
        $animation->setImageFormat('gif');
        $gifBody = $animation->getImagesBlob();
        $body = $gifBody;
        $gifPixelPolicy = 320 * 160 * 2;
        $gifPixelFilter = static function ($default) use (&$gifPixelPolicy) {
            return $gifPixelPolicy;
        };
        add_filter('ask_the_origin_timber_pixel_limit', $gifPixelFilter, PHP_INT_MAX);
        try {
            freshAto();
            $gifUrl = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.gif'), 200, 100);
            $gifReader = imageAto($gifUrl);
            verifyAto($gifReader !== null, 'native GIF generation accepts its exact source aggregate budget');
            $gif = new Imagick(stream_get_meta_data($gifReader->stream)['uri']);
            verifyAto(
                $gif->getNumberImages() === 2 && $gif->getImageWidth() === 200 && $gif->getImageHeight() === 100,
                'structurally validated animated GIF generation retains both resized frames'
            );
            $gifReader->close();

            add_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);
            $gifPixelPolicy = 320 * 160 * 2 - 1;
            freshAto();
            $before = count($calls);
            $beforeEditors = $GLOBALS['ato_editor_count'];
            $overGifUrl = Timber\ImageHelper::resize(
                home_url('/ato-unified-uploads/source-gif-aggregate-over.gif'),
                200,
                100
            );
            verifyAto(
                imageAto($overGifUrl) === null && count($calls) === $before + 2
                && $GLOBALS['ato_editor_count'] === $beforeEditors
                && glob($directory . '/ask-the-origin-*') === [],
                'animated GIF aggregate one pixel over budget is rejected before editor and staging'
            );

            $gifPixelPolicy = 320 * 160 * 2;
            $body = substr($gifBody, 0, -1);
            freshAto();
            $beforeEditors = $GLOBALS['ato_editor_count'];
            $truncatedGifUrl = Timber\ImageHelper::resize(
                home_url('/ato-unified-uploads/source-gif-truncated.gif'),
                200,
                100
            );
            verifyAto(
                imageAto($truncatedGifUrl) === null
                && $GLOBALS['ato_editor_count'] === $beforeEditors
                && glob($directory . '/ask-the-origin-*') === [],
                'a truncated GIF block stream is rejected before Imagick or editor construction'
            );

            $extensionOffset = strpos($gifBody, "\x21\xf9");
            verifyAto($extensionOffset !== false, 'animated GIF fixture contains a graphics-control extension');
            $body = $gifBody;
            $body[$extensionOffset + 1] = "\xf8";
            freshAto();
            $beforeEditors = $GLOBALS['ato_editor_count'];
            $malformedGifUrl = Timber\ImageHelper::resize(
                home_url('/ato-unified-uploads/source-gif-malformed.gif'),
                200,
                100
            );
            verifyAto(
                imageAto($malformedGifUrl) === null
                && $GLOBALS['ato_editor_count'] === $beforeEditors
                && glob($directory . '/ask-the-origin-*') === [],
                'an unknown malformed GIF extension is rejected before Imagick or editor construction'
            );
            remove_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);

            $body = $gifBody;
            foreach ([[0,81,162,81],[161,0,161,81],[101.6,50.6,101,50]] as [$w,$h,$ew,$eh]) {
                freshAto();
                $dimensionUrl = Timber\ImageHelper::resize(home_url('/ato-unified-uploads/source.gif'), $w, $h);
                verifyAto(
                    imageSizeAto($dimensionUrl) === [$ew, $eh],
                    'native animated GIF preserves inference and integer coercion'
                );
            }

            $croppedHeight = str_starts_with(Timber\Timber::$version, '1.') ? 67 : 64;
            $cases = [[300, 200, 101.6, false, 67], [30, 20, 101, 'default', $croppedHeight]];
            foreach ($cases as [$sw, $sh, $w, $crop, $eh]) {
                $gifPixelPolicy = $sw === 30 ? 14000 : $sw * $sh * 2;
                $fixture = new Imagick();
                foreach (['red', 'blue'] as $color) {
                    $frame = new Imagick();
                    $frame->newImage($sw, $sh, $color, 'gif');
                    $frame->setImageDelay(20);
                    $fixture->addImage($frame);
                }
                $body = $fixture->getImagesBlob();
                freshAto();
                $source = home_url('/ato-unified-uploads/source-inferred-' . $sw . '.gif');
                $url = Timber\ImageHelper::resize($source, $w, 0, $crop);
                $actual = imageSizeAto($url);
                verifyAto(
                    $actual === [(int) $w, $eh],
                    "animated {$sw}x{$sh} thumbnail infers height after native crop: " . wp_json_encode($actual)
                );
            }

            $thirdFrame = new Imagick();
            $thirdFrame->newImage(320, 160, 'green');
            $thirdFrame->setImageFormat('gif');
            $thirdFrame->setImageDelay(20);
            $animation->addImage($thirdFrame);
            $animation->setImageFormat('gif');
            $body = $animation->getImagesBlob();
            $gifPixelPolicy = 320 * 160 * 3;
            freshAto();
            $manyGifUrl = Timber\ImageHelper::resize(
                home_url('/ato-unified-uploads/source-gif-many.gif'),
                100,
                50
            );
            $manyGifReader = imageAto($manyGifUrl);
            $manyGif = $manyGifReader === null
                ? null
                : new Imagick(stream_get_meta_data($manyGifReader->stream)['uri']);
            verifyAto(
                $manyGifReader !== null && $manyGif->getNumberImages() === 3,
                'structural frame counting preserves a safe many-frame GIF'
            );
            $manyGifReader?->close();

            $singleFrame = new Imagick();
            $singleFrame->newImage(320, 160, 'orange');
            $singleFrame->setImageFormat('gif');
            $body = $singleFrame->getImagesBlob();
            $gifPixelPolicy = 320 * 160;
            freshAto();
            $singleGifUrl = Timber\ImageHelper::resize(
                home_url('/ato-unified-uploads/source-gif-single.gif'),
                100,
                50
            );
            $singleGifReader = imageAto($singleGifUrl);
            verifyAto($singleGifReader !== null, 'a structurally valid one-frame GIF remains supported');
            $singleGifReader?->close();

            // This suite runs in its own process; after exercising animation, select Timber's no-Imagick path.
            define('TEST_NO_IMAGICK', true);
            $body = $gifBody;
            $gifPixelPolicy = 320 * 160 * 2;
            add_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);
            freshAto();
            $staticGifSource = home_url('/ato-unified-uploads/source-gif-gd-fallback.gif');
            $staticGifUrl = Timber\ImageHelper::resize($staticGifSource, 100, 70);
            $staticGifReader = imageAto($staticGifUrl);
            $staticGifSize = $staticGifReader === null ? false : wp_getimagesize(
                stream_get_meta_data($staticGifReader->stream)['uri']
            );
            verifyAto(
                $staticGifSize !== false && [$staticGifSize[0], $staticGifSize[1]] === [100, 70]
                && $gifFramesMethod->invoke(
                    $adapter,
                    stream_get_meta_data($staticGifReader->stream)['uri'],
                    100,
                    70,
                    $gifPixelPolicy
                ) === 1,
                'an animated GIF still uses the native one-frame GD fallback without Imagick'
            );
            $staticGifReader?->close();
        } finally {
            remove_filter('wp_image_editors', $countingEditorFilter, PHP_INT_MAX);
            remove_filter('ask_the_origin_timber_pixel_limit', $gifPixelFilter, PHP_INT_MAX);
            $body = $png;
            freshAto();
        }
    }
    $owned = TemporaryFile::create();
    verifyAto($fixtureFilesystem->put_contents($owned, 'opaque', 0600), 'private publication fixture is written');
    $inode = fileinode($owned);
    $opaque = new FileCache();
    verifyAto(
        is_int($opaque->publish('owned', $owned)) && !file_exists($owned) && !TemporaryFile::owns($owned),
        'publication relinquishes request ownership'
    );
    $retained = $opaque->open('owned', 'text/plain', 300);
    $retainedPath = stream_get_meta_data($retained->stream)['uri'];
    verifyAto(
        basename($retainedPath) === hash('sha256', serialize(['ask-the-origin', 'owned'])) . '.tmp',
        'cache entries use the product identity'
    );
    verifyAto(fileinode($retainedPath) === $inode, 'publication moves the existing inode without copying bytes');
    $retained->close();
    $foreign = $root . '/foreign';
    verifyAto(
        $fixtureFilesystem->put_contents($foreign, 'untouched', 0600),
        'private unowned-file fixture is written'
    );
    verifyAto(
        $opaque->publish('foreign', $foreign) === null && $fixtureFilesystem->get_contents($foreign) === 'untouched',
        'cache cannot consume unowned files'
    );
    $variant = TemporaryFile::create('jpg', $directory);
    $alternative = substr($variant, 0, -3) . 'webp';
    verifyAto($fixtureFilesystem->put_contents($alternative, 'alternate', 0600), 'private format variant is written');
    TemporaryFile::remove($variant);
    verifyAto(
        !file_exists($variant) && !file_exists($alternative),
        'native format variants are cleaned without per-operation directories'
    );
    verifyAto(glob($directory . '/.*.lock') === [], 'no lock files are created');
    $odd = $root . '/[working]*?';
    verifyAto($fixtureFilesystem->mkdir($odd, 0700), 'private fixture directory with glob metacharacters is created');
    $variant = TemporaryFile::create('jpg', $odd);
    $alternative = substr($variant, 0, -3) . 'webp';
    verifyAto(
        $fixtureFilesystem->put_contents($alternative, 'alternate', 0600),
        'private glob-path variant is written'
    );
    TemporaryFile::remove($variant);
    verifyAto(
        !file_exists($variant) && !file_exists($alternative),
        'staging cleanup handles directory glob metacharacters safely'
    );
    verifyAto($fixtureFilesystem->delete($odd, false, 'd'), 'fixture glob-path directory is empty and removed');
    TemporaryFile::cleanup();
    verifyAto(
        is_file($retainedPath)
        && glob($root . '/ask-the-origin-*.tmp') === []
        && glob($root . '/ask-the-origin-*.tmp.d') === [],
        'shutdown cleanup removes only remaining working files and workspaces'
    );
} catch (RuntimeException $exception) {
    $testFailure = $exception;
} finally {
    $cleanupFailed = !$fixtureFilesystem->chmod($root, 0700);
    if (isset($directory) && is_dir($directory)) {
        $cleanupFailed = !$fixtureFilesystem->chmod($directory, 0700) || $cleanupFailed;
    }
    TemporaryFile::cleanup();
    remove_filter('ask_the_origin_options', $optFilter, PHP_INT_MAX);
    remove_filter('upload_dir', $uploadFilter, PHP_INT_MIN);
    remove_filter('pre_http_request', $httpFilter, PHP_INT_MIN);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $path) {
        // Non-recursive, child-first deletion keeps cleanup independent of WordPress deletion filters.
        $removed = $fixtureFilesystem->delete($path->getPathname(), false, $path->isDir() ? 'd' : 'f');
        $cleanupFailed = !$removed || $cleanupFailed;
    }
    $cleanupFailed = !$fixtureFilesystem->delete($root, false, 'd') || $cleanupFailed;
    if ($cleanupFailed) {
        $testFailure ??= new RuntimeException('Could not restore fixture permissions or remove all test files.');
    }
}
if ($testFailure !== null) {
    WP_CLI::error($testFailure->getMessage());
}
WP_CLI::log('PASSED ' . $GLOBALS['ato_test_count'] . ' checks; Timber ' . Timber\Timber::$version);
