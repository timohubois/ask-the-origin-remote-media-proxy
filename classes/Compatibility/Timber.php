<?php

namespace AskTheOrigin\Compatibility;

use AskTheOrigin\Media\StreamWrapper;
use AskTheOrigin\Media\RemoteMediaProxy;
use AskTheOrigin\Media\TemporaryFile;
use AskTheOrigin\Media\MediaFile;
use AskTheOrigin\Features\OptionsMedia;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use Timber\Image\Operation\Resize;
use Timber\ImageHelper;
use WeakMap;

defined('ABSPATH') || exit;

/** Defer missing-original Timber resizes to signed image requests while preserving native local-file behavior. */
final class Timber
{
    /** Shared API namespace; each integration registers its own explicit routes. */
    private const string REST_NAMESPACE = 'ask-the-origin/v1';

    /** Integration-specific operation, also bound into the recipe signature. */
    private const string REST_ROUTE = 'timber/resize';

    /** Non-filterable safety ceiling, based on Core's default 2560-pixel big-image dimensions. */
    private const int DEFAULT_PIXEL_LIMIT = 2560 * 2560;

    /** Independent GIF frame ceiling, based on Core's default 2560-pixel dimension. */
    private const int MAX_GIF_FRAMES = 2560;

    /** Bound structural GIF parsing even when blocks contain little or no data. */
    private const int MAX_GIF_STRUCTURE_STEPS = 4 * 2560;

    /**
     * Synthetic file metadata lives only as long as its Resize operation, never across requests.
     *
     * @var WeakMap<Resize, array{
     *     root: string, source: string, sourceUri: string, basedir: string, blog: int,
     *     paths: array<string, true>, lifetime: object, target?: string
     * }>
     */
    private WeakMap $operations;
    /** @var integer Request-local identifier for synthetic filesystem scopes. */
    private int $sequence = 0;

    /** @var boolean Guard against recursive uploads-directory mapping. */
    private bool $mapping = false;

    /** Defer dependency detection until themes have registered their autoloaders. */
    public function __construct()
    {
        // Themes may register Timber's Composer autoloader after plugins_loaded.
        add_action('after_setup_theme', [$this, 'registerTimberHooks'], PHP_INT_MAX);
    }

    /**
     * Register the integration once, and only when Timber is available.
     *
     * @return void
     */
    public function registerTimberHooks(): void
    {
        if (isset($this->operations) || !class_exists(\Timber\Timber::class)) {
            return;
        }
        $this->operations = new WeakMap();
        add_filter('wp_get_attachment_metadata', [$this, 'imageDimensions'], 10, 2);
        add_filter('ask_the_origin_stream_handlers', [$this, 'handlers']);
        add_filter('upload_dir', [$this, 'mapDirectory'], PHP_INT_MAX);
        add_filter('timber/url/schemes-whitelist', [$this, 'schemes']);
        add_filter('timber/image/new_path', [$this, 'physicalPath'], PHP_INT_MIN);
        add_filter('timber/image/new_path', [$this, 'prepareFiles'], PHP_INT_MAX);
        add_filter('timber/image/new_url', [$this, 'deferResize'], PHP_INT_MAX);
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_filter('rest_pre_serve_request', [$this, 'serveImage'], 20, 3);
    }

    /**
     * Register the signed image route; WordPress still applies its normal REST authentication policy.
     *
     * @return void
     */
    public function registerRoute(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/' . self::REST_ROUTE . '/(?P<source>.+)', [
                'methods' => ['GET', 'HEAD'],
                'permission_callback' => [$this, 'authorizeResize'],
                'callback' => [$this, 'resizeResponse'],
            ]);
    }

    /**
     * Replace an eligible missing derivative URL with deterministic, signed resize instructions.
     *
     * @param mixed $url Native derivative URL after theme URL filters have run.
     * @return mixed Signed REST URL, or the unchanged URL for local or unsupported operations.
     */
    public function deferResize(mixed $url): mixed
    {
        $call = $this->operation();
        $view = $call === null ? null : ($this->operations[$call['op']] ?? null);
        if ($view === null || !is_string($url)) {
            return $url;
        }
        $uploads = wp_get_upload_dir();
        $base = rtrim($uploads['baseurl'], '/') . '/';
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $base = (string) wp_parse_url($base, PHP_URL_PATH);
        }
        if ($base === '' || !str_starts_with($url, $base)) {
            return $url;
        }
        $target = rawurldecode(substr($url, strlen($base)));
        if ($this->imageType($target) === null || file_exists($view['basedir'] . '/' . $target)) {
            return $url;
        }
        $recipe = ['v' => 1, 'source' => $view['source'], 'target' => $target];
        try {
            // Timber exposes neither normalized resize arguments nor an operation-result interception hook.
            foreach (['w' => 'width', 'h' => 'height', 'crop' => 'crop'] as $property => $name) {
                $recipe[$name] = (new \ReflectionProperty(Resize::class, $property))->getValue($call['op']);
            }
        } catch (\ReflectionException) {
            return $url;
        }
        if (!$this->validRecipe($recipe)) {
            return $url;
        }
        // Query parameters are strings on receipt; sign that same representation without changing numeric spelling.
        $recipe['width'] = (string) $recipe['width'];
        $recipe['height'] = (string) $recipe['height'];
        $parameters = [
            'width' => $recipe['width'],
            'height' => $recipe['height'],
            'crop' => $recipe['crop'] === false ? 'false' : $recipe['crop'],
            'target' => $target,
            'sig' => $this->signature($recipe),
        ];
        $view['target'] = $target;
        $this->operations[$call['op']] = $view;
        $source = implode('/', array_map(rawurlencode(...), explode('/', $recipe['source'])));
        return add_query_arg(array_map(rawurlencode(...), $parameters), rest_url(
            self::REST_NAMESPACE . '/' . self::REST_ROUTE . '/' . $source
        ));
    }

    /**
     * Authorize only instructions issued by this installation for its current source configuration.
     *
     * @param WP_REST_Request $request Incoming REST image request.
     * @return boolean|WP_Error True when authorized, or a non-sensitive rejection without retrieving media.
     */
    public function authorizeResize(WP_REST_Request $request): bool|WP_Error
    {
        return $this->readRecipe($request) !== null ? true : new WP_Error(
            'ask_the_origin_invalid_resize',
            __('Invalid or unavailable image request.', 'ask-the-origin-remote-media-proxy'),
            ['status' => 403]
        );
    }

    /**
     * Prepare a binary response through the shared cache, generating only after a remote 404.
     *
     * @param WP_REST_Request $request Signature-validated REST request.
     * @return WP_REST_Response|WP_Error A reader for binary serving, or a controlled failure without original fallback.
     */
    public function resizeResponse(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $recipe = $this->readRecipe($request);
        if ($recipe === null) {
            return new WP_Error(
                'ask_the_origin_invalid_resize',
                __('Invalid image request.', 'ask-the-origin-remote-media-proxy'),
                ['status' => 403]
            );
        }
        $expiresAt = null;
        $file = $this->openDerivative($recipe, $expiresAt);
        if ($file === null) {
            return new WP_Error(
                'ask_the_origin_unavailable',
                __('The image is unavailable.', 'ask-the-origin-remote-media-proxy'),
                ['status' => 502]
            );
        }
        // The route-specific serving hook consumes this reader instead of serializing it as JSON.
        return new WP_REST_Response(['file' => $file, 'expires' => $expiresAt]);
    }

    /**
     * Emit only this route's binary results, allowing browser-only stale-while-revalidate.
     *
     * @param boolean          $served  Whether another REST serving hook already handled the response.
     * @param WP_HTTP_Response $result  Final response after WordPress REST dispatch filters.
     * @param WP_REST_Request  $request Current REST request, including its effective GET or HEAD method.
     * @return boolean Whether normal REST JSON output must be skipped.
     */
    public function serveImage(bool $served, WP_HTTP_Response $result, WP_REST_Request $request): bool
    {
        $prefix = '/' . self::REST_NAMESPACE . '/' . self::REST_ROUTE . '/';
        if ($served || strncasecmp($request->get_route(), $prefix, strlen($prefix)) !== 0) {
            return $served;
        }
        $data = $result->get_data();
        if (!is_array($data) || !(($data['file'] ?? null) instanceof MediaFile)) {
            nocache_headers();
            return false;
        }
        if (WordPress::sendFile($data['file'], $data['expires'], true, $request->get_method() === 'HEAD')) {
            return true;
        }
        // Never let REST serialize a reader when buffers or prior output prevent binary delivery.
        $result->set_status(500);
        $result->set_data([
            'code' => 'ask_the_origin_delivery_failed',
            'message' => __('The image could not be delivered.', 'ask-the-origin-remote-media-proxy'),
            'data' => ['status' => 500],
        ]);
        if (!headers_sent()) {
            status_header(500);
            nocache_headers();
            header('Content-Type: application/json; charset=' . get_option('blog_charset'));
        }
        return false;
    }

    /**
     * Validate explicit route/query instructions and their signature before accessing media.
     *
     * @param WP_REST_Request $request Request using a route-only source and query-only operation parameters.
     * @return array<string,mixed>|null Validated instructions, or null for disabled, malformed or unsigned requests.
     */
    private function readRecipe(WP_REST_Request $request): ?array
    {
        if (!empty($_SERVER['HTTP_X_ASK_THE_ORIGIN']) || !RemoteMediaProxy::getInstance()->isConfigured()) {
            return null;
        }
        // Binary responses do not support REST's JSON shaping or envelope mechanisms.
        foreach (['_fields', '_embed', '_envelope', '_jsonp'] as $parameter) {
            if ($request->has_param($parameter)) {
                return null;
            }
        }
        $source = $request->get_url_params()['source'] ?? null;
        $params = $request->get_query_params();
        if (!is_string($source)) {
            return null;
        }
        foreach (['width', 'height', 'crop', 'target', 'sig'] as $name) {
            if (!isset($params[$name]) || !is_string($params[$name])) {
                return null;
            }
        }
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $params['sig'])) {
            return null;
        }
        $recipe = [
            'v' => 1,
            'source' => rawurldecode($source),
            'target' => $params['target'],
            'width' => $params['width'],
            'height' => $params['height'],
            'crop' => $params['crop'] === 'false' ? false : $params['crop'],
        ];
        return $this->validRecipe($recipe) && hash_equals($this->signature($recipe), $params['sig']) ? $recipe : null;
    }

    /**
     * Restrict recipes to safe upload paths and the native Resize constructor's supported scalar parameters.
     *
     * @param mixed $recipe Decoded instructions or candidate render-time parameters.
     * @return boolean Whether instructions have the exact supported schema and raster-image policy.
     */
    private function validRecipe(mixed $recipe): bool
    {
        if (
            !is_array($recipe) || array_keys($recipe) !== ['v', 'source', 'target', 'width', 'height', 'crop']
            || $recipe['v'] !== 1 || !is_string($recipe['source']) || !is_string($recipe['target'])
            || $recipe['source'] === $recipe['target']
        ) {
            return false;
        }
        foreach (['width', 'height'] as $dimension) {
            $value = $recipe[$dimension];
            if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value > PHP_INT_MAX) {
                return false;
            }
        }
        $type = $this->imageType($recipe['source']);
        return ($recipe['width'] > 0 || $recipe['height'] > 0)
            && $type !== null && $type === $this->imageType($recipe['target'])
            && in_array($recipe['crop'], [
                false, 'default', 'center', 'top', 'bottom', 'left', 'right', 'top-center', 'bottom-center',
            ], true);
    }

    /**
     * Bind stable public instructions to this site and source without exposing source credentials in the URL.
     *
     * @param array<string,mixed> $recipe Canonical source, target and operation parameters in a fixed field order.
     * @return string URL-safe encoding of the full SHA-256 HMAC, without truncating its security strength.
     */
    private function signature(array $recipe): string
    {
        $options = OptionsMedia::getInstance()->getOptions();
        $digest = hash_hmac('sha256', serialize([
            self::REST_NAMESPACE . '/' . self::REST_ROUTE, ABSPATH, get_current_blog_id(), get_option('home'),
            $options['url'], $options['username'], $options['password'], $recipe,
        ]), wp_salt('auth'), true);
        return rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');
    }

    /**
     * Seed Timber 1's in-memory dimensions only while it imports a missing raster attachment.
     *
     * @param mixed $metadata     Native attachment metadata supplied through WordPress's filter.
     * @param mixed $attachmentId Attachment identity used to bind metadata to its original file.
     * @return mixed Metadata with validated dimensions for Timber's importer, or the unchanged input.
     */
    public function imageDimensions(mixed $metadata, mixed $attachmentId): mixed
    {
        if (
            !is_array($metadata) || !is_int($attachmentId) || $attachmentId <= 0
            || !is_string($metadata['file'] ?? null) || $this->imageType($metadata['file']) === null
            || isset($metadata['_dimensions']) || !empty($_SERVER['HTTP_X_ASK_THE_ORIGIN'])
        ) {
            return $metadata;
        }
        $width = $metadata['width'] ?? null;
        $height = $metadata['height'] ?? null;
        if ((!is_int($width) && !is_string($width)) || (!is_int($height) && !is_string($height))) {
            return $metadata;
        }
        $width = filter_var($width, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $height = filter_var($height, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($width === false || $height === false) {
            return $metadata;
        }
        // Only Timber 1's image constructor imports this private field. Ordinary metadata stays unchanged.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Bounded Timber 1 importer detection; the trace is never logged.
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6);
        $caller = $frames[4] ?? [];
        if (
            ($caller['class'] ?? null) !== 'Timber\\Image' || ($caller['function'] ?? null) !== 'get_image_info'
            || !property_exists('Timber\\Image', '_dimensions')
            || !RemoteMediaProxy::getInstance()->isConfigured()
            || get_post_meta($attachmentId, '_wp_attached_file', true) !== $metadata['file']
        ) {
            return $metadata;
        }
        $uploads = wp_get_upload_dir();
        if (!is_string($uploads['basedir'] ?? null) || str_contains($uploads['basedir'], '://')) {
            return $metadata;
        }
        if (!file_exists($uploads['basedir'] . '/' . $metadata['file'])) {
            // Core::import() seeds the image object's existing in-memory dimension cache.
            $metadata['_dimensions'] = [$width, $height];
        }
        return $metadata;
    }

    /**
     * Add a metadata-only namespace without granting file reads or image generation.
     *
     * @param array<string,mixed> $handlers Existing namespace handler definitions.
     * @return array<string,mixed> Handler definitions including the scoped Timber stat callback.
     */
    public function handlers(array $handlers): array
    {
        // The virtual namespace exposes metadata only. Native operations receive real temporary files separately.
        $handlers['timber'] = ['stat' => $this->stat(...)];
        return $handlers;
    }

    /**
     * Allow Timber to recognize the shared virtual URL scheme.
     *
     * @param array<int,string> $schemes Schemes already accepted by Timber.
     * @return array<int,string> Deduplicated schemes including this plugin's protocol.
     */
    public function schemes(array $schemes): array
    {
        $schemes[] = StreamWrapper::SCHEME;
        return array_unique($schemes);
    }

    /**
     * Expose synthetic paths only inside eligible missing-source Resize operations.
     *
     * @param array<string,mixed> $uploads WordPress uploads-directory information.
     * @return array<string,mixed> Scoped virtual basedir or unchanged uploads information.
     */
    public function mapDirectory(array $uploads): array
    {
        if (
            $this->mapping || !class_exists(ImageHelper::class, false) || !ini_get('allow_url_fopen')
            || !empty($_SERVER['HTTP_X_ASK_THE_ORIGIN'])
        ) {
            return $uploads;
        }
        $call = $this->operation(true);
        if ($call === null || !is_string($uploads['basedir'] ?? null) || !is_string($uploads['baseurl'] ?? null)) {
            return $uploads;
        }
        $this->mapping = true;
        try {
            $base = rtrim($uploads['baseurl'], '/') . '/';
            $source = $call['src'];
            if (str_starts_with($source, '/') && !str_starts_with($source, '//')) {
                $base = (string) wp_parse_url($base, PHP_URL_PATH);
            }
            $relative = $base !== '' && str_starts_with($source, $base) ? substr($source, strlen($base)) : '';
            $decoded = rawurldecode($relative);
            if (
                str_contains($uploads['basedir'], '://') || $this->imageType($decoded) === null
                || file_exists($uploads['basedir'] . '/' . $decoded)
                || !RemoteMediaProxy::getInstance()->isConfigured()
            ) {
                return $uploads;
            }
            if (!StreamWrapper::register()) {
                return $uploads;
            }
            if (!isset($this->operations[$call['op']])) {
                $root = StreamWrapper::SCHEME . '://timber/' . ++$this->sequence;
                $this->operations[$call['op']] = [
                    'root' => $root,
                    'source' => $decoded,
                    'sourceUri' => $root . '/' . $relative,
                    'basedir' => rtrim(wp_normalize_path($uploads['basedir']), '/'),
                    'blog' => get_current_blog_id(),
                    'paths' => [],
                    // A weak-map value dies with the Resize object. PHP otherwise retains its last successful stat.
                    'lifetime' => new class {
                        /** Expire PHP's stat cache when the weakly held Resize operation ends. */
                        public function __destruct()
                        {
                            clearstatcache();
                        }
                    },
                ];
            }
            $uploads['basedir'] = $this->operations[$call['op']]['root'];
            return $uploads;
        } finally {
            $this->mapping = false;
        }
    }

    /**
     * Restore physical paths before Flynt and other destination-path filters run.
     *
     * @param mixed $path Destination path emitted by Timber's image operation.
     * @return mixed Physical uploads path within this scope, or the unchanged value.
     */
    public function physicalPath(mixed $path): mixed
    {
        $call = $this->operation();
        $view = $call === null ? null : ($this->operations[$call['op']] ?? null);
        if ($view === null || !is_string($path) || !str_starts_with($path, $view['root'] . '/')) {
            return $path;
        }
        // Flynt and other path filters must receive ordinary physical paths before we remap the result.
        return $view['basedir'] . substr($path, strlen($view['root']));
    }

    /**
     * Approve synthetic source and destination metadata after all destination-path filters.
     *
     * @param mixed $path Final physical derivative path supplied by the filter chain.
     * @return mixed Scoped virtual destination or unchanged input for ineligible operations.
     */
    public function prepareFiles(mixed $path): mixed
    {
        $call = $this->operation();
        $view = $call === null ? null : ($this->operations[$call['op']] ?? null);
        if ($view === null) {
            return $path;
        }
        $view['paths'] = [];
        $this->operations[$call['op']] = $view;
        clearstatcache(true, $view['sourceUri']);
        if (
            !is_string($path) || $view['blog'] !== get_current_blog_id()
            || file_exists($view['basedir'] . '/' . $view['source'])
        ) {
            return $path;
        }
        $base = $view['basedir'] . '/';
        $path = wp_normalize_path($path);
        $relative = str_starts_with($path, $base) ? rawurldecode(substr($path, strlen($base))) : '';
        if (
            $this->imageType($relative) === null || $relative === $view['source']
            || (isset($view['target']) && $view['target'] !== $relative)
        ) {
            return $path;
        }
        $uri = $view['root'] . '/' . $relative;
        // Return the selected URL without any render-time retrieval or image processing.
        $view['paths'] = [$view['sourceUri'] => true, $uri => true];
        $this->operations[$call['op']] = $view;
        return $uri;
    }

    /**
     * Retrieve a derivative or run a validated native resize after a confirmed remote 404.
     *
     * @param array<string,mixed> $recipe    Signed, validated source, target and native resize parameters.
     * @param integer|null        $expiresAt Receives the returned bytes' absolute freshness deadline.
     * @return MediaFile|null Independent result reader, or null when retrieval or generation fails.
     */
    private function openDerivative(array $recipe, ?int &$expiresAt): ?MediaFile
    {
        $source = $recipe['source'];
        $target = $recipe['target'];
        $proxy = RemoteMediaProxy::getInstance();
        $type = $proxy->getMimeType($target);
        if ($type === null || $type !== $proxy->getMimeType($source)) {
            return null;
        }
        $missing = false;
        $remote = $proxy->openUpload($target, $missing, $expiresAt);
        if ($remote !== null || !$missing) {
            return $remote;
        }
        // Resolve the current site's generation policy only after the authoritative derivative is confirmed missing.
        $pixelLimit = $this->pixelLimit();
        if ($pixelLimit === null || !$this->explicitOutputFits($recipe, $type, $pixelLimit)) {
            return null;
        }
        // Only signature-validated instructions within the current policy reach source retrieval.
        $reader = $proxy->openUpload($source, $missing, $sourceExpiresAt);
        if ($reader === null) {
            return null;
        }
        $inputSnapshot = null;
        $output = null;
        try {
            $byteLimit = wp_max_upload_size();
            $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
            if (!is_int($byteLimit) || $byteLimit < 1 || $byteLimit === PHP_INT_MAX) {
                return null;
            }
            // Freeze the opened inode before any inspection. The cache pathname may be replaced concurrently.
            $inputSnapshot = $this->sourceSnapshot($reader, $extension, $byteLimit);
            if ($inputSnapshot === null) {
                return null;
            }
            $original = wp_getimagesize($inputSnapshot);
            if (
                !is_array($original) || ($original['mime'] ?? null) !== $type
                || !is_int($original[0]) || !is_int($original[1])
                || !$this->fitsPixelLimit($original[0], $original[1], 1, $pixelLimit)
            ) {
                return null;
            }
            $expected = $this->outputDimensions($recipe, $original[0], $original[1]);
            $animatedOutput = null;
            $frames = 1;
            if ($type === 'image/gif') {
                $frames = $this->gifFrames($inputSnapshot, $original[0], $original[1], $pixelLimit, $firstFrame);
                if ($frames === null) {
                    return null;
                }
                // Core GD uses the canvas; Core Imagick can report the first frame's raster size.
                // Timber can fall back to the static editor even if it detected animation.
                $frameOutput = $this->outputDimensions($recipe, $firstFrame[0], $firstFrame[1]);
                if (
                    $frameOutput === null || !$this->fitsPixelLimit($frameOutput[0], $frameOutput[1], 1, $pixelLimit)
                ) {
                    return null;
                }
                if (
                    class_exists(\Imagick::class) && !(defined('TEST_NO_IMAGICK') && TEST_NO_IMAGICK)
                    && ImageHelper::is_animated_gif($inputSnapshot)
                ) {
                    $animatedOutput = [];
                    foreach ([[$original[0], $original[1]], $firstFrame] as [$width, $height]) {
                        $dimensions = $this->animatedDimensions($recipe, $width, $height);
                        if (
                            $dimensions === null
                            || !$this->fitsPixelLimit($dimensions[0], $dimensions[1], $frames, $pixelLimit)
                        ) {
                            return null;
                        }
                        $animatedOutput[] = $dimensions;
                    }
                }
            }
            if ($expected === null || !$this->fitsPixelLimit($expected[0], $expected[1], 1, $pixelLimit)) {
                return null;
            }
            // Allocate editor staging only after source and inferred output dimensions pass policy.
            $output = $proxy->stageUpload($target);
            if ($output === null) {
                return null;
            }
            $operation = new Resize($recipe['width'], $recipe['height'], $recipe['crop']);
            if (!$operation->run($inputSnapshot, $output)) {
                return null;
            }
            // Editors have already written at this point. Validate their owned bytes before publication.
            $byteLimit = wp_max_upload_size();
            clearstatcache(true, $output);
            $outputStat = TemporaryFile::owns($output) ? @lstat($output) : false;
            if (
                !is_int($byteLimit) || $byteLimit < 1 || $byteLimit === PHP_INT_MAX
                || !is_array($outputStat) || ($outputStat['mode'] & 0170077) !== 0100000
                || $outputStat['nlink'] !== 1 || $outputStat['size'] < 1 || $outputStat['size'] > $byteLimit
                || !is_readable($output)
            ) {
                return null;
            }
            // Native Timber can ignore a crop error and save the original despite reporting success.
            $image = wp_getimagesize($output);
            if (
                !is_array($image) || ($image['mime'] ?? null) !== $type
                || !is_int($image[0]) || !is_int($image[1])
                || !$this->fitsPixelLimit($image[0], $image[1], 1, $pixelLimit)
            ) {
                return null;
            }
            $dimensions = [$image[0], $image[1]];
            $staticMatch = $dimensions === $expected;
            if ($type === 'image/gif') {
                $outputFrames = $this->gifFrames($output, $image[0], $image[1], $pixelLimit);
                $staticMatch = $outputFrames === 1 && ($staticMatch || $dimensions === $frameOutput);
                $animatedMatch = $animatedOutput !== null && $outputFrames === $frames
                    && in_array($dimensions, $animatedOutput, true);
                if (!$staticMatch && !$animatedMatch) {
                    return null;
                }
            } elseif (!$staticMatch) {
                return null;
            }
            if ($proxy->storeUpload($target, $output, $sourceExpiresAt)) {
                return $proxy->openUpload($target, $missing, $expiresAt);
            }
        } catch (\Throwable) {
            // Return a controlled image error, never original bytes or an exception's internal details.
        } finally {
            $reader->close();
            if ($inputSnapshot !== null) {
                TemporaryFile::remove($inputSnapshot);
            }
            if ($output !== null) {
                TemporaryFile::remove($output);
            }
        }
        return null;
    }

    /**
     * Copy an opened source inode into one private, immutable-for-this-request editor input.
     *
     * @param MediaFile $reader    Newly opened source reader; its mutable pathname is never used.
     * @param string    $extension Validated original source extension required by native image handling.
     * @param integer   $byteLimit Current source-byte ceiling.
     * @return string|null Complete request-owned snapshot path, or null on any short or unsafe copy.
     */
    private function sourceSnapshot(MediaFile $reader, string $extension, int $byteLimit): ?string
    {
        if ($reader->size < 1 || $reader->size > $byteLimit || !rewind($reader->stream)) {
            return null;
        }
        $snapshot = TemporaryFile::create($extension);
        if ($snapshot === null) {
            return null;
        }
        $complete = false;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exact bounded copying requires an owned native stream.
        $output = @fopen($snapshot, 'r+b');
        try {
            if (!is_resource($output)) {
                return null;
            }
            $remaining = $reader->size;
            while ($remaining > 0) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Copy only the validated opened reader, never its pathname.
                $chunk = fread($reader->stream, min($remaining, 8192));
                if (!is_string($chunk) || $chunk === '') {
                    return null;
                }
                $offset = 0;
                $length = strlen($chunk);
                while ($offset < $length) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write only to the exclusively allocated private snapshot.
                    $written = fwrite($output, substr($chunk, $offset));
                    if (!is_int($written) || $written < 1) {
                        return null;
                    }
                    $offset += $written;
                }
                $remaining -= $length;
            }
            $flushed = fflush($output);
            $stat = $flushed ? fstat($output) : false;
            $complete = is_array($stat)
                && TemporaryFile::owns($snapshot) && ($stat['mode'] & 0170777) === 0100600
                && $stat['nlink'] === 1 && $stat['size'] === $reader->size;
        } finally {
            if (is_resource($output)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the owned snapshot writer.
                fclose($output);
            }
            if (!$complete) {
                TemporaryFile::remove($snapshot);
            }
        }
        if (!$complete) {
            return null;
        }
        clearstatcache(true, $snapshot);
        $pathStat = @lstat($snapshot);
        if (
            !is_array($pathStat) || ($pathStat['mode'] & 0170777) !== 0100600 || $pathStat['nlink'] !== 1
            || $pathStat['size'] !== $reader->size || $pathStat['dev'] !== $stat['dev']
            || $pathStat['ino'] !== $stat['ino']
        ) {
            TemporaryFile::remove($snapshot);
            return null;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make the verified private snapshot immutable before native readers reopen it.
        if (!@chmod($snapshot, 0400)) {
            TemporaryFile::remove($snapshot);
            return null;
        }
        clearstatcache(true, $snapshot);
        $readOnlyStat = @lstat($snapshot);
        if (
            !is_array($readOnlyStat) || ($readOnlyStat['mode'] & 0170777) !== 0100400
            || $readOnlyStat['nlink'] !== 1 || $readOnlyStat['size'] !== $reader->size
            || $readOnlyStat['dev'] !== $stat['dev'] || $readOnlyStat['ino'] !== $stat['ino']
            || !is_readable($snapshot)
        ) {
            TemporaryFile::remove($snapshot);
            return null;
        }
        return $snapshot;
    }

    /**
     * Resolve this generation attempt's aggregate canvas budget.
     *
     * The hard ceiling borrows Core's default big-image dimensions as a conservative plugin safety budget; it does
     * not reproduce Core's upload-scaling behavior. The filter may disable generation or lower that ceiling only.
     *
     * @return integer|null Positive pixel budget, or null when local fallback generation is disabled.
     */
    private function pixelLimit(): ?int
    {
        $limit = apply_filters('ask_the_origin_timber_pixel_limit', self::DEFAULT_PIXEL_LIMIT);
        return is_int($limit) && $limit > 0 && $limit <= self::DEFAULT_PIXEL_LIMIT ? $limit : null;
    }

    /**
     * Reject an explicit two-axis request before retrieving its source when every applicable backend result is unsafe.
     *
     * @param array<string,mixed> $recipe    Validated resize instructions.
     * @param string              $type      Validated source and target MIME type.
     * @param integer             $limit     Current aggregate pixel budget.
     * @return boolean Whether source-dependent validation may continue.
     */
    private function explicitOutputFits(array $recipe, string $type, int $limit): bool
    {
        $width = (float) $recipe['width'];
        $height = (float) $recipe['height'];
        if ($width == 0.0 || $height == 0.0) {
            return true;
        }
        $staticWidth = $this->integerDimension($width, false);
        $staticHeight = $this->integerDimension($height, false);
        if (
            $staticWidth !== null && $staticHeight !== null
            && $this->fitsPixelLimit($staticWidth, $staticHeight, 1, $limit)
        ) {
            return true;
        }
        if ($type !== 'image/gif') {
            return false;
        }
        // A GIF's frame count is intentionally learned from the bounded source, not by decoding it.
        $animatedWidth = $this->integerDimension($width, true);
        $animatedHeight = $this->integerDimension($height, true);
        return $animatedWidth !== null && $animatedHeight !== null
            && $this->fitsPixelLimit($animatedWidth, $animatedHeight, 1, $limit);
    }

    /**
     * Derive the target dimensions passed by Timber to the static WordPress editor.
     *
     * @param array<string,mixed> $recipe       Validated resize instructions.
     * @param integer             $sourceWidth  Editor raster width.
     * @param integer             $sourceHeight Editor raster height.
     * @return array{0:int,1:int}|null Effective positive width and height, or null when not representable.
     */
    private function outputDimensions(array $recipe, int $sourceWidth, int $sourceHeight): ?array
    {
        $width = (float) $recipe['width'];
        $height = (float) $recipe['height'];
        $ratio = $sourceWidth / $sourceHeight;
        $crop = $recipe['crop'] ?? false;
        if ($width == 0.0) {
            $width = round($height * $ratio);
            // Without crop, both Core editors substitute the uncropped source width for a zero target width.
            if ($width == 0.0 && !$crop) {
                $width = $sourceWidth;
            }
        } elseif ($height == 0.0) {
            $height = round($width / $ratio);
            if ($height == 0.0 && !$crop) {
                $height = $sourceHeight;
            }
        }
        $w = $this->integerDimension($width, false);
        $h = $this->integerDimension($height, false);
        return $w !== null && $h !== null ? [$w, $h] : null;
    }

    /**
     * Predict Imagick's thumbnail dimensions after Timber's GIF crop, rather than applying static-editor rounding.
     *
     * @param array<string,mixed> $recipe Validated resize instructions.
     * @param integer             $width  Editor raster width used in Timber's crop calculation.
     * @param integer             $height Editor raster height used in Timber's crop calculation.
     * @return array{0:int,1:int}|null Positive thumbnail dimensions, or null when not representable.
     */
    private function animatedDimensions(array $recipe, int $width, int $height): ?array
    {
        $rawWidth = (float) $recipe['width'];
        $rawHeight = (float) $recipe['height'];
        $w = $rawWidth > 0.0 ? $this->integerDimension($rawWidth, true) : 0;
        $h = $rawHeight > 0.0 ? $this->integerDimension($rawHeight, true) : 0;
        if ($w === null || $h === null || ($w === 0 && $h === 0)) {
            return null;
        }
        if ($w > 0 && $h > 0) {
            return [$w, $h];
        }
        if ($recipe['crop']) {
            $ratio = $width / $height;
            $cropWidth = $w === 0 ? round($rawHeight * $ratio) : $rawWidth;
            $cropHeight = $h === 0 ? round($rawWidth / $ratio) : $rawHeight;
            if ($cropWidth <= 0 || $cropHeight <= 0) {
                return null;
            }
            $targetRatio = $cropWidth / $cropHeight;
            // Timber 1 rounds the crop rectangle; Timber 2 lets Imagick truncate it. Both thumbnail from that crop.
            $truncate = !str_starts_with((string) \Timber\Timber::$version, '1.');
            if ($targetRatio > $ratio) {
                $height = $this->integerDimension($width / $targetRatio, $truncate);
            } else {
                $width = $this->integerDimension($height * $targetRatio, $truncate);
            }
            if ($width === null || $height === null) {
                return null;
            }
        }
        $w = $w ?: $this->integerDimension(max(1.0, $h * ($width / $height)), false);
        $h = $h ?: $this->integerDimension(max(1.0, $w * ($height / $width)), false);
        return $w !== null && $h !== null ? [$w, $h] : null;
    }

    /**
     * Normalize one positive execution-time axis with the selected backend's coercion.
     *
     * @param float   $value    Finite numeric recipe value or inferred axis.
     * @param boolean $truncate Whether to model Imagick's integer parameter coercion instead of static round().
     * @return integer|null Positive representable axis, or null.
     */
    private function integerDimension(float $value, bool $truncate): ?int
    {
        $normalized = $truncate ? floor($value) : round($value);
        if (!is_finite($normalized) || $normalized < 1 || $normalized > self::DEFAULT_PIXEL_LIMIT) {
            return null;
        }
        $integer = (int) $normalized;
        return $integer > 0 ? $integer : null;
    }

    /**
     * Apply an axis, canvas and frame aggregate budget without overflowing integer multiplication.
     *
     * @param integer $width  Positive raster canvas width.
     * @param integer $height Positive raster canvas height.
     * @param integer $frames Positive frame count.
     * @param integer $limit  Positive aggregate pixel budget.
     * @return boolean Whether all axes and aggregate pixels fit.
     */
    private function fitsPixelLimit(int $width, int $height, int $frames, int $limit): bool
    {
        if (
            min($width, $height, $frames) < 1 || $width > $limit || $height > $limit || $frames > $limit
            || $width > intdiv($limit, $height)
        ) {
            return false;
        }
        $area = $width * $height;
        return $frames <= intdiv($limit, $area);
    }

    /**
     * Structurally validate a bounded GIF and count every image descriptor without decoding or coalescing frames.
     *
     * @param string  $file           Private bounded GIF path.
     * @param integer $expectedWidth  Width reported by WordPress's raster inspection.
     * @param integer $expectedHeight Height reported by WordPress's raster inspection.
     * @param integer $limit          Current aggregate pixel budget.
     * @param array{0:int,1:int}|null $firstFrame Receives the first descriptor's raster dimensions.
     * @return integer|null Positive frame count, or null for malformed, truncated or over-budget GIF data.
     */
    private function gifFrames(
        string $file,
        int $expectedWidth,
        int $expectedHeight,
        int $limit,
        ?array &$firstFrame = null
    ): ?int {
        $firstFrame = null;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming validation avoids decoding attacker-controlled GIF frames.
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) {
            return null;
        }
        try {
            $header = $this->gifRead($handle, 6);
            $screen = $this->gifRead($handle, 7);
            if (!in_array($header, ['GIF87a', 'GIF89a'], true) || $screen === null) {
                return null;
            }
            $width = unpack('vvalue', substr($screen, 0, 2))['value'];
            $height = unpack('vvalue', substr($screen, 2, 2))['value'];
            $packed = ord($screen[4]);
            if (
                $width !== $expectedWidth || $height !== $expectedHeight
                || !$this->fitsPixelLimit($width, $height, 1, $limit)
            ) {
                return null;
            }
            if (($packed & 0x80) !== 0 && !$this->gifSkip($handle, 3 * (2 ** (($packed & 0x07) + 1)))) {
                return null;
            }
            $frames = 0;
            $steps = 0;
            while (true) {
                $marker = $this->gifRead($handle, 1);
                if ($marker === null) {
                    return null;
                }
                if ($marker === "\x3b") {
                    // A complete GIF has one final trailer and no unparsed trailing bytes.
                    return $frames > 0 && $this->gifRead($handle, 1) === null ? $frames : null;
                }
                if (!$this->gifStep($steps)) {
                    return null;
                }
                if ($marker === "\x21") {
                    $label = $this->gifRead($handle, 1);
                    if ($label === null || !$this->gifExtension($handle, ord($label), $steps)) {
                        return null;
                    }
                    continue;
                }
                if ($marker !== "\x2c") {
                    return null;
                }
                $descriptor = $this->gifRead($handle, 9);
                if ($descriptor === null) {
                    return null;
                }
                $left = unpack('vvalue', substr($descriptor, 0, 2))['value'];
                $top = unpack('vvalue', substr($descriptor, 2, 2))['value'];
                $frameWidth = unpack('vvalue', substr($descriptor, 4, 2))['value'];
                $frameHeight = unpack('vvalue', substr($descriptor, 6, 2))['value'];
                $framePacked = ord($descriptor[8]);
                if (
                    $frameWidth < 1 || $frameHeight < 1 || $left > $width || $top > $height
                    || $frameWidth > $width - $left || $frameHeight > $height - $top
                ) {
                    return null;
                }
                if (
                    ($framePacked & 0x80) !== 0
                    && !$this->gifSkip($handle, 3 * (2 ** (($framePacked & 0x07) + 1)))
                ) {
                    return null;
                }
                $minimumCodeSize = $this->gifRead($handle, 1);
                if (
                    $minimumCodeSize === null || ord($minimumCodeSize) < 2 || ord($minimumCodeSize) > 8
                    || !$this->gifSubBlocks($handle, $steps)
                ) {
                    return null;
                }
                $firstFrame ??= [$frameWidth, $frameHeight];
                ++$frames;
                if (
                    $frames > self::MAX_GIF_FRAMES
                    || !$this->fitsPixelLimit($width, $height, $frames, $limit)
                ) {
                    return null;
                }
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the private streaming parser handle.
            fclose($handle);
        }
    }

    /** Validate one known GIF extension and consume its complete block structure. */
    private function gifExtension(mixed $handle, int $label, int &$steps): bool
    {
        $fixedLength = match ($label) {
            0xf9 => 4,
            0x01 => 12,
            0xff => 11,
            0xfe => 0,
            default => -1,
        };
        if ($fixedLength < 0) {
            return false;
        }
        if ($fixedLength > 0) {
            $length = $this->gifRead($handle, 1);
            if ($length === null || ord($length) !== $fixedLength || !$this->gifSkip($handle, $fixedLength)) {
                return false;
            }
            if ($label === 0xf9) {
                return $this->gifRead($handle, 1) === "\x00";
            }
        }
        return $this->gifSubBlocks($handle, $steps);
    }

    /** Consume a GIF data-block chain through its zero-length terminator. */
    private function gifSubBlocks(mixed $handle, int &$steps): bool
    {
        while (true) {
            if (!$this->gifStep($steps)) {
                return false;
            }
            $length = $this->gifRead($handle, 1);
            if ($length === null) {
                return false;
            }
            $length = ord($length);
            if ($length === 0) {
                return true;
            }
            if (!$this->gifSkip($handle, $length)) {
                return false;
            }
        }
    }

    /** Consume one bounded parser operation. */
    private function gifStep(int &$steps): bool
    {
        if ($steps >= self::MAX_GIF_STRUCTURE_STEPS) {
            return false;
        }
        ++$steps;
        return true;
    }

    /** Read exactly a small GIF structure field, returning null at EOF or on truncation. */
    private function gifRead(mixed $handle, int $length): ?string
    {
        if ($length < 1) {
            return null;
        }
        $data = '';
        while (strlen($data) < $length) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Private bounded streaming parser requires exact binary reads.
            $chunk = fread($handle, $length - strlen($data));
            if (!is_string($chunk) || $chunk === '') {
                return null;
            }
            $data .= $chunk;
        }
        return $data;
    }

    /** Skip an exact number of bytes from a private bounded GIF stream. */
    private function gifSkip(mixed $handle, int $length): bool
    {
        while ($length > 0) {
            $chunk = $this->gifRead($handle, min($length, 8192));
            if ($chunk === null) {
                return false;
            }
            $length -= strlen($chunk);
        }
        return true;
    }

    /**
     * Report a synthetic cache hit only within the operation that approved the URI.
     *
     * @param string $uri Synthetic Timber namespace URI requested by PHP.
     * @return array{size:1,mtime:0}|null Synthetic metadata, or null outside the approved scope.
     */
    public function stat(string $uri): ?array
    {
        $call = $this->operation();
        $view = $call === null ? null : ($this->operations[$call['op']] ?? null);
        if ($view === null || $view['blog'] !== get_current_blog_id() || !isset($view['paths'][$uri])) {
            return null;
        }
        // Synthetic cache-hit metadata, not the remote file's size or timestamps.
        return ['size' => 1, 'mtime' => 0];
    }

    /**
     * Require a safe raster-image path accepted by the current WordPress MIME policy.
     *
     * @param string $relative Decoded path relative to uploads.
     * @return string|null Allowed raster MIME type, or null for an ineligible path.
     */
    private function imageType(string $relative): ?string
    {
        $proxy = RemoteMediaProxy::getInstance();
        if (!$proxy->isValidPath($relative)) {
            return null;
        }
        $mime = $proxy->getMimeType($relative);
        return $mime !== null && str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml' ? $mime : null;
    }

    /**
     * Identify the active non-forced Resize operation through Timber's private call flow.
     *
     * @param boolean $pathLookup Whether to additionally require Timber's direct uploads path lookup.
     * @return array{src:string,op:Resize}|null Source and operation identity, or null outside the supported flow.
     */
    private function operation(bool $pathLookup = false): ?array
    {
        // Only Timber's direct path lookup within a non-forced Resize may see the synthetic filesystem.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Bounded native Resize detection requires structured arguments; the trace is never logged.
        $trace = debug_backtrace(0, 24);
        foreach ($trace as $index => $frame) {
            if ($pathLookup && ($frame['function'] ?? '') === 'wp_upload_dir') {
                $caller = $trace[$index + 1] ?? [];
                if (
                    ($caller['class'] ?? '') !== ImageHelper::class
                    || ($caller['function'] ?? '') !== '_get_file_path'
                ) {
                    return null;
                }
                $pathLookup = false;
            }
            if (($frame['class'] ?? '') === ImageHelper::class && ($frame['function'] ?? '') === '_operate') {
                $args = $frame['args'] ?? [];
                if (
                    $pathLookup || !is_string($args[0] ?? null) || !(($args[1] ?? null) instanceof Resize)
                    || $args[1]::class !== Resize::class || !empty($args[2])
                ) {
                    return null;
                }
                return ['src' => $args[0], 'op' => $args[1]];
            }
        }
        return null;
    }
}
