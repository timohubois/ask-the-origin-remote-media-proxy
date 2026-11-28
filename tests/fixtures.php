<?php

/** CLI fixtures: isolated storage, intercepted upstream responses, and assertion/request helpers. */

namespace AskTheOrigin\Tests;

use ReflectionProperty;
use RuntimeException;
use Timber;
use WP_CLI;
use WP_Error;
use WP_Filesystem_Direct;
use WP_REST_Request;
use AskTheOrigin\Media\RemoteMediaProxy;

if (!defined('WP_CLI') || !WP_CLI) {
    exit;
}
if (defined('WP_TEMP_DIR')) {
    throw new RuntimeException('Needs an isolated WP_TEMP_DIR');
}
if (
    !class_exists(Timber\ImageHelper::class) || !class_exists(RemoteMediaProxy::class)
    || !function_exists('imagecreatetruecolor')
) {
    throw new RuntimeException('Activate the plugin, load Timber and enable GD before running these checks.');
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    throw new RuntimeException('Run as a non-root user so permission failures can be tested.');
}
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
// Keep fixture operations local without replacing the global transport or requesting credentials.
$fixtureFilesystem = new WP_Filesystem_Direct(null);
$root = sys_get_temp_dir() . '/ato-rest-' . bin2hex(random_bytes(8));
// The direct transport applies chmod after mkdir; keep new fixture directories private from creation.
$fixtureMask = umask(0077);
try {
    if (!$fixtureFilesystem->mkdir($root, 0700)) {
        throw new RuntimeException('Could not create the private test directory.');
    }
    if (!$fixtureFilesystem->mkdir($root . '/uploads', 0700)) {
        $fixtureFilesystem->delete($root, false, 'd');
        throw new RuntimeException('Could not create the private fixture uploads directory.');
    }
} finally {
    umask($fixtureMask);
}
define('WP_TEMP_DIR', $root);
$GLOBALS['ato_test_count'] = 0;

/** Fail immediately with the violated contract, or count the successful assertion. */
function verifyAto($condition, $message)
{
    if (!$condition) {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only diagnostic, not HTML; WP_CLI reports it after cleanup.
        throw new RuntimeException($message);
    }
    ++$GLOBALS['ato_test_count'];
    // Native progress output respects --quiet; failures still throw so cleanup can unwind.
    WP_CLI::log("PASS: $message");
}
/** Simulate a new backend request without changing installation configuration. */
function freshAto()
{
    (new ReflectionProperty(RemoteMediaProxy::class, 'instance'))->setValue(null, null);
    return RemoteMediaProxy::getInstance();
}
/** Consume an independent reader and release its handle. */
function bytesAto($reader)
{
    if ($reader === null) {
        return null;
    }
    $data = stream_get_contents($reader->stream);
    $reader->close();
    return $data;
}
/** Extract the REST route for both pretty and plain permalink URLs. */
function routeAto($url)
{
    $parts = wp_parse_url($url);
    parse_str($parts['query'] ?? '', $query);
    $path = $query['rest_route'] ?? $parts['path'];
    $offset = strpos($path, '/ask-the-origin/v1/');
    if ($offset === false) {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only diagnostic, not HTML; WP_CLI reports it after cleanup.
        throw new RuntimeException('Expected REST image URL: ' . $url);
    }
    return substr($path, $offset);
}
/** Decode the URL query exactly as PHP would on an incoming request. */
function recipeAto($url)
{
    parse_str(wp_parse_url($url, PHP_URL_QUERY) ?? '', $query);
    return $query;
}
/** Build an isolated request with separate route and query parameter sources. */
function requestAto($url, $method = 'GET')
{
    $request = new WP_REST_Request($method, routeAto($url));
    $request->set_query_params(recipeAto($url));
    return $request;
}
/** Reduce intercepted HTTP calls to the method, filename and status contracts under test. */
function requestsAto($calls, $offset)
{
    return array_map(
        static fn($call) => [$call[0], $call[1], $call[2]],
        array_slice($calls, $offset)
    );
}
/** Build a compact structurally valid 1x1 GIF with optional descriptors and empty comments. */
function gifAto($frames = 1, $comments = 0, $graphicsControl = false, $emptyImageData = false)
{
    $gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\x00";
    $gif .= str_repeat("\x21\xfe\x00", $comments);
    $descriptor = "\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02";
    $descriptor .= $emptyImageData ? "\x00" : "\x01\x4c\x00";
    $control = "\x21\xf9\x04\x00\x00\x00\x00\x00";
    for ($frame = 0; $frame < $frames; ++$frame) {
        $gif .= $graphicsControl ? $control : '';
        $gif .= $descriptor;
    }
    return $gif . "\x3b";
}
/** Dispatch permissions and the route callback without emitting an HTTP response. */
function imageAto($url, &$expires = null, $method = 'GET')
{
    $response = rest_do_request(requestAto($url, $method));
    $GLOBALS['last_ato_status'] = $response->get_status();
    $data = $response->get_data();
    $expires = $data['expires'] ?? null;
    return $data['file'] ?? null;
}
/** Inspect a generated image and release its reader, returning only its dimensions. */
function imageSizeAto(string $url): ?array
{
    $reader = imageAto($url);
    if ($reader === null) {
        return null;
    }
    try {
        $size = wp_getimagesize(stream_get_meta_data($reader->stream)['uri']);
        return is_array($size) ? [$size[0], $size[1]] : null;
    } finally {
        $reader->close();
    }
}

$options = ['enabled' => true,'url' => 'https://ato-source.example','username' => 'test','password' => 'first'];
$optFilter = static function () use (&$options) {
    return $options;
};
$uploadFilter = static function ($uploads) use ($root) {
    $uploads['basedir'] = $root . '/uploads';
    $uploads['baseurl'] = home_url('/ato-unified-uploads');
    $uploads['path'] = $uploads['basedir'];
    $uploads['url'] = $uploads['baseurl'];
    $uploads['subdir'] = '';
    $uploads['error'] = false;
    return $uploads;
};
$image = imagecreatetruecolor(320, 160);
imagefill($image, 0, 0, imagecolorallocate($image, 180, 20, 30));
ob_start();
imagepng($image);
$png = ob_get_clean();
imagedestroy($image);
$calls = [];
$stagedSizes = [];
$status = 200;
$derivativeStatus = 404;
$body = $png;
$contentLength = null;
$httpFilter = static function (
    $pre,
    $args,
    $url
) use (
    &$calls,
    &$status,
    &$derivativeStatus,
    &$body,
    &$contentLength,
    &$stagedSizes,
    $fixtureFilesystem
) {
    $name = basename((string) wp_parse_url($url, PHP_URL_PATH));
    $originals = [
        'source.png',
        'source.jpg',
        'source.gif',
        'remote.png',
        'fallback.png',
        'auth-secure.png',
        'auth-username-only.png',
        'auth-plain.png',
        'auth-password-only.png',
    ];
    $isOriginal = in_array($name, $originals, true)
        || (str_starts_with($name, 'source-') && !str_contains($name, '-c-'))
        || str_starts_with($name, 'limit-');
    $code = $isOriginal ? $status : $derivativeStatus;
    $calls[] = [$args['method'], $name, $code, $args, $url];
    if ($code === 'error') {
        return new WP_Error('fixture_transport', 'Intercepted transport failure');
    }
    if (($code === 200 || $code === 'partial-error') && !empty($args['stream'])) {
        $limit = isset($args['limit_response_size']) && is_int($args['limit_response_size'])
            ? $args['limit_response_size']
            : strlen($body);
        $stagedBody = substr($body, 0, $limit);
        $stagedSizes[$name] = strlen($stagedBody);
        verifyAto(
            $fixtureFilesystem->put_contents($args['filename'], $stagedBody, 0600),
            'intercepted HTTP response is written to its private staging file'
        );
    }
    if ($code === 'partial-error') {
        return new WP_Error('fixture_transport', 'Intercepted transport failure after a partial response');
    }
    $mime = match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
        'jpg' => 'image/jpeg', 'gif' => 'image/gif', default => 'image/png'
    };
    $responseLength = $contentLength ?? (string) strlen($body);
    return ['headers' => ['content-type' => $mime,'content-length' => $responseLength],'body' => '',
        'response' => ['code' => $code,'message' => 'Fixture'],'cookies' => []];
};
add_filter('ask_the_origin_options', $optFilter, PHP_INT_MAX);
add_filter('upload_dir', $uploadFilter, PHP_INT_MIN);
add_filter('pre_http_request', $httpFilter, PHP_INT_MIN, 3);
$cachePath = null;
