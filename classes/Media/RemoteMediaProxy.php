<?php

namespace AskTheOrigin\Media;

use AskTheOrigin\Features\OptionsMedia;

defined('ABSPATH') || exit;

/** Coordinate local-first media access, fresh cached downloads and validated remote requests. */
final class RemoteMediaProxy
{
    /** Maximum reuse time for a validated download, shared with its browser response. */
    private const int MAX_AGE = 300;

    /** @var array<string,array{path:string,size:int,type:string,expires:int}|null> Unpublished downloads and failed GETs. */
    private array $downloads = [];

    /** @var array<string, array{size: int, type: string}|null> Request-local metadata and failed HEADs. */
    private array $metadata = [];

    /** @var array<string,true> Failed GET identities with a confirmed remote HTTP 404 response. */
    private array $missing = [];

    /** @var self|null Shared backend for the current PHP request. */
    private static ?RemoteMediaProxy $instance = null;

    /** @var boolean Guard against reentrant retrieval through hooks or stream callbacks. */
    private bool $fetching = false;

    /** Keep construction private so request-local caches have a single owner. */
    private function __construct()
    {
    }

    /**
     * Obtain the request's shared media backend.
     *
     * @return self Lazily created backend instance.
     */
    public static function getInstance(): RemoteMediaProxy
    {
        return self::$instance ??= new self();
    }

    /**
     * Open a local-first reader, preferring fresh cached bytes before fetching remotely.
     *
     * @param string       $relativePath Path relative to the current site's uploads directory.
     * @param boolean      $missing      Receives true only for a confirmed remote HTTP 404.
     * @param integer|null $expiresAt    Receives the remote bytes' deadline, or null for a physical local file.
     * @return MediaFile|null Independent reader owned by the caller, or null when unavailable.
     */
    public function openUpload(
        string $relativePath,
        bool &$missing = false,
        ?int &$expiresAt = null
    ): ?MediaFile {
        $expiresAt = null;
        $file = $this->fetch($relativePath, false, $missing);
        if ($file === null) {
            return null;
        }
        $expiresAt = $file['expires'] ?? null;
        $handle = $file['reader'] ?? MediaFile::open($file['path'], $file['type']);
        if ($handle !== null && $handle->size !== $file['size']) {
            $handle->close();
            return null;
        }
        return $handle;
    }

    /**
     * Inspect metadata without downloading a file body. Null means unavailable or rejected.
     *
     * @param string $relativePath Path relative to the current site's uploads directory.
     * @return array{size:int,type:string}|null Validated metadata, or null when unavailable.
     */
    public function statUpload(string $relativePath): ?array
    {
        return $this->fetch($relativePath, true);
    }

    /**
     * Guard a metadata lookup or file retrieval against reentrant requests.
     *
     * @param string  $relativePath Upload-relative path to validate and resolve.
     * @param boolean $metadataOnly Whether the caller needs metadata rather than file bytes.
     * @param boolean $missing      Receives whether a body request returned HTTP 404.
     * @return array{size:int,type:string,path?:string,reader?:MediaFile,expires?:int}|null Validated metadata or bytes.
     */
    private function fetch(string $relativePath, bool $metadataOnly, bool &$missing = false): ?array
    {
        $missing = false;
        if ($this->fetching) {
            return null;
        }
        $this->fetching = true;
        try {
            return $this->requestUpload($relativePath, $metadataOnly, $missing);
        } finally {
            $this->fetching = false;
        }
    }

    /**
     * Prefer local files, then reuse or fetch media isolated by site, source and credentials.
     *
     * @param string  $relativePath Upload-relative path to validate and resolve.
     * @param boolean $metadataOnly Whether to inspect metadata without downloading a body.
     * @param boolean $missing      Receives whether a body request returned HTTP 404.
     * @return array{size:int,type:string,path?:string,reader?:MediaFile,expires?:int}|null Validated metadata or bytes.
     */
    private function requestUpload(string $relativePath, bool $metadataOnly, bool &$missing): ?array
    {
        if (!$this->isValidPath($relativePath)) {
            return null;
        }
        $mimeType = $this->getMimeType($relativePath);
        if ($mimeType === null) {
            return null;
        }
        $uploads = wp_get_upload_dir();
        $local = $uploads['basedir'] . '/' . $relativePath;
        if (file_exists($local)) {
            $size = is_file($local) ? filesize($local) : false;
            if (!is_int($size) || $size < 0) {
                return null;
            }
            return $metadataOnly
                ? ['size' => $size, 'type' => $mimeType]
                : ['path' => $local, 'size' => $size, 'type' => $mimeType];
        }
        $remote = $this->remoteIdentity($relativePath, $mimeType);
        if ($remote === null) {
            return null;
        }
        ['key' => $key, 'url' => $remoteUrl, 'headers' => $headers] = $remote;
        $maxResponseSize = wp_max_upload_size();
        if (!is_int($maxResponseSize) || $maxResponseSize < 1 || $maxResponseSize === PHP_INT_MAX) {
            return null;
        }
        $cache = new FileCache(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)));
        $cached = $this->cachedUpload($cache, $key, $mimeType, $metadataOnly, $maxResponseSize);
        if ($cached !== null) {
            return $cached;
        }
        if (isset($this->downloads[$key]) && $this->downloads[$key]['expires'] <= time()) {
            unset($this->downloads[$key], $this->metadata[$key]);
        }
        if (isset($this->downloads[$key])) {
            $file = $this->downloads[$key];
            clearstatcache(true, $file['path']);
            if (
                $file['size'] > $maxResponseSize
                || !is_file($file['path']) || @filesize($file['path']) !== $file['size']
            ) {
                // Do not reopen an oversized, externally removed or truncated request snapshot.
                return null;
            }
            return $metadataOnly ? ['size' => $file['size'], 'type' => $file['type']] : $file;
        }
        if ($metadataOnly && array_key_exists($key, $this->metadata)) {
            $metadata = $this->metadata[$key];
            return $metadata !== null && $metadata['size'] > $maxResponseSize ? null : $metadata;
        }
        if (!$metadataOnly && array_key_exists($key, $this->downloads)) {
            $missing = isset($this->missing[$key]);
            return null;
        }
        // Negative results are scoped to this operation: a failed HEAD must not prevent a usable GET.
        if ($metadataOnly) {
            $this->metadata[$key] = null;
            return $this->metadata[$key] = $this->requestRemote(
                $remoteUrl,
                $headers,
                $mimeType,
                true,
                $missing,
                $maxResponseSize
            );
        }
        $this->downloads[$key] = null;
        $file = $this->requestRemote($remoteUrl, $headers, $mimeType, false, $missing, $maxResponseSize);
        if ($missing) {
            $this->missing[$key] = true;
        }
        if ($file !== null) {
            $this->metadata[$key] = ['size' => $file['size'], 'type' => $file['type']];
            if ($cache->publish($key, $file['path']) !== null) {
                unset($this->downloads[$key]);
                return $this->cachedUpload($cache, $key, $mimeType, false, $maxResponseSize);
            }
            // Unavailable cache storage must not prevent delivery of a completed, validated download.
            $this->downloads[$key] = $file;
        }
        return $file;
    }

    /**
     * Allocate a private staging filename for a supported upload producer.
     *
     * @param string $relativePath Upload-relative destination that determines the native editor's extension.
     * @return string|null Request-owned staging file, or null when unsupported or storage is unavailable.
     */
    public function stageUpload(string $relativePath): ?string
    {
        if (!$this->isValidPath($relativePath) || $this->getMimeType($relativePath) === null) {
            return null;
        }
        return (new FileCache())->stage(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)));
    }

    /**
     * Retain a producer-validated upload in the same cache used by browser and PHP readers.
     *
     * @param string       $relativePath Upload-relative identity of the completed derivative.
     * @param string       $file         Validated private staging file owned by this request.
     * @param integer|null $expiresAt    Source deadline that must not be extended by generation.
     * @return boolean Whether the completed file was adopted; failure leaves it request-owned.
     */
    public function storeUpload(string $relativePath, string $file, ?int $expiresAt = null): bool
    {
        $type = $this->getMimeType($relativePath);
        if (!$this->isValidPath($relativePath) || $type === null || ($expiresAt !== null && $expiresAt <= time())) {
            return false;
        }
        $remote = $this->remoteIdentity($relativePath, $type);
        $uploads = wp_get_upload_dir();
        if ($remote === null || file_exists($uploads['basedir'] . '/' . $relativePath)) {
            return false;
        }
        $cache = new FileCache(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)));
        $createdAt = $expiresAt === null ? null : $expiresAt - self::MAX_AGE;
        return $cache->publish($remote['key'], $file, $createdAt) !== null;
    }

    /**
     * Resolve source headers and one cache identity for downloaded or generated bytes.
     *
     * @param string $relativePath Validated upload-relative path.
     * @param string $mimeType     MIME type allowed by the current WordPress context.
     * @return array{key:string,url:string,headers:array<string,string>}|null Source context, or null when disabled.
     */
    private function remoteIdentity(string $relativePath, string $mimeType): ?array
    {
        if (!empty($_SERVER['HTTP_X_ASK_THE_ORIGIN'])) {
            return null;
        }
        $options = $this->getConfiguredOptions();
        if ($options === null) {
            return null;
        }
        $uploads = wp_get_upload_dir();
        $uploadsPath = rtrim((string) wp_parse_url($uploads['baseurl'], PHP_URL_PATH), '/');
        $homePath = rtrim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');
        if ($homePath !== '' && str_starts_with($uploadsPath, $homePath . '/')) {
            $uploadsPath = substr($uploadsPath, strlen($homePath));
        }
        $url = rtrim($options['url'], '/') . '/' . trim($uploadsPath, '/') . '/'
            . implode('/', array_map(rawurlencode(...), explode('/', $relativePath)));
        $headers = ['Accept-Encoding' => 'identity', 'X-Ask-The-Origin' => '1'];
        if ($options['username'] !== '') {
            $headers['Authorization'] = 'Basic ' . base64_encode($options['username'] . ':' . $options['password']);
        }
        $key = hash_hmac('sha256', serialize([
            get_current_blog_id(), $uploads['basedir'] . '/' . $relativePath, $url, $headers, $mimeType,
        ]), wp_salt('auth'));
        return ['key' => $key, 'url' => $url, 'headers' => $headers];
    }

    /**
     * Read cache metadata or transfer an independently opened reader to the caller.
     *
     * @param FileCache $cache           Generic cache scoped to remote downloads.
     * @param string    $key             Site, source, credentials and MIME-policy identity.
     * @param string    $type            MIME type allowed by the current WordPress context.
     * @param boolean   $metadataOnly    Whether to close the reader after inspecting its metadata.
     * @param integer   $maxResponseSize Current native upload limit for remote content.
     * @return array{size:int,type:string,reader?:MediaFile,expires?:int}|null Fresh metadata or bytes, or a miss.
     */
    private function cachedUpload(
        FileCache $cache,
        string $key,
        string $type,
        bool $metadataOnly,
        int $maxResponseSize
    ): ?array {
        $reader = $cache->open($key, $type, self::MAX_AGE, $expiresAt);
        if ($reader === null) {
            return null;
        }
        if ($reader->size > $maxResponseSize) {
            $reader->close();
            return null;
        }
        $file = ['size' => $reader->size, 'type' => $reader->type];
        if ($metadataOnly) {
            $reader->close();
            return $file;
        }
        return $file + ['reader' => $reader, 'expires' => $expiresAt];
    }

    /**
     * Validate a remote response; complete body files remain request-owned until cache publication.
     *
     * @param string               $remoteUrl       Source URL with individually encoded upload path segments.
     * @param array<string,string> $headers         Source request headers, including configured authentication.
     * @param string               $mimeType        Expected MIME type allowed by the current WordPress context.
     * @param boolean              $metadataOnly    Whether to send HEAD instead of downloading with GET.
     * @param boolean              $missing         Receives whether the remote returned HTTP 404,
     *                                              never a transport error.
     * @param integer              $maxResponseSize Maximum accepted metadata or staged response size.
     * @return array{size:int,type:string,path?:string,expires?:int}|null Validated result, or null on failure.
     */
    private function requestRemote(
        string $remoteUrl,
        array $headers,
        string $mimeType,
        bool $metadataOnly,
        bool &$missing,
        int $maxResponseSize
    ): ?array {
        $requestArgs = [
            'redirection' => 0,
            'sslverify' => true,
            'decompress' => false,
            'headers' => $headers,
        ];
        // Use the host's configured limit as a fetch policy, not a remaining-time estimate.
        $timeout = (int) ini_get('max_execution_time');
        if ($timeout > 0) {
            $requestArgs['timeout'] = $timeout;
        }
        $temporary = $metadataOnly ? null : ((new FileCache())->stage() ?? TemporaryFile::create());
        if (!$metadataOnly && $temporary === null) {
            return null;
        }
        $complete = false;
        try {
            if ($temporary !== null) {
                $requestArgs['stream'] = true;
                $requestArgs['filename'] = $temporary;
                // Fetch one sentinel byte beyond the policy so an unknown-length overflow cannot look complete.
                $requestArgs['limit_response_size'] = $maxResponseSize + 1;
            }
            $response = $metadataOnly
                ? wp_safe_remote_head($remoteUrl, $requestArgs)
                : wp_safe_remote_get($remoteUrl, $requestArgs);
            if (is_wp_error($response)) {
                return null;
            }
            $status = wp_remote_retrieve_response_code($response);
            $missing = $status === 404;
            if ($status !== 200) {
                return null;
            }
            $contentType = wp_remote_retrieve_header($response, 'content-type');
            $contentLength = wp_remote_retrieve_header($response, 'content-length');
            $encoding = wp_remote_retrieve_header($response, 'content-encoding');
            if (!is_string($contentType) || !is_string($contentLength) || !is_string($encoding)) {
                return null;
            }
            $contentType = strtolower(trim(explode(';', $contentType)[0]));
            if (
                !in_array($contentType, [$mimeType, 'application/octet-stream'], true)
                || !in_array($encoding, ['', 'identity'], true)
            ) {
                return null;
            }
            $declaredSize = $contentLength === ''
                ? null
                : self::contentLength($contentLength, $maxResponseSize);
            if ($metadataOnly) {
                return $declaredSize === null ? null : ['size' => $declaredSize, 'type' => $mimeType];
            }
            if ($contentLength !== '' && $declaredSize === null) {
                return null;
            }
            clearstatcache(true, $temporary);
            $size = @filesize($temporary);
            if (
                !is_int($size) || $size < 1 || $size > $maxResponseSize
                || ($declaredSize !== null && $declaredSize !== $size)
            ) {
                return null;
            }
            $complete = true;
            return ['path' => $temporary, 'size' => $size, 'type' => $mimeType, 'expires' => time() + self::MAX_AGE];
        } finally {
            if ($temporary !== null && !$complete) {
                TemporaryFile::remove($temporary);
            }
        }
    }

    /**
     * Parse a positive decimal response length without integer coercion or overflow.
     *
     * @param string  $value   Untrusted Content-Length header value.
     * @param integer $maximum Largest accepted response size.
     * @return integer|null Valid in-range byte count, or null for malformed, zero or oversized values.
     */
    private static function contentLength(string $value, int $maximum): ?int
    {
        if (!ctype_digit($value)) {
            return null;
        }
        $value = ltrim($value, '0');
        $maximumString = (string) $maximum;
        if (
            $value === '' || strlen($value) > strlen($maximumString)
            || (strlen($value) === strlen($maximumString) && strcmp($value, $maximumString) > 0)
        ) {
            return null;
        }
        return (int) $value;
    }

    /**
     * Check local configuration only, without probing the remote source.
     *
     * @return boolean Whether enabled, usable configuration exists for a different source hostname.
     */
    public function isConfigured(): bool
    {
        return $this->getConfiguredOptions() !== null;
    }

    /**
     * Require enabled settings, readable credentials and a valid, different source hostname.
     *
     * @return array{enabled:true,url:string,username:string,password:string,...}|null Usable configuration.
     */
    private function getConfiguredOptions(): ?array
    {
        $optionsMedia = OptionsMedia::getInstance();
        $options = $optionsMedia->getOptions();
        if (
            !$options['enabled'] || !isset($options['url'], $options['username'], $options['password'])
            || !is_string($options['url']) || !is_string($options['username']) || !is_string($options['password'])
            || !$optionsMedia->isValidUrl($options['url'])
            || ($options['username'] !== '' && wp_parse_url($options['url'], PHP_URL_SCHEME) !== 'https')
            || strtolower((string) wp_parse_url($options['url'], PHP_URL_HOST))
                === strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST))
        ) {
            return null;
        }
        return $options;
    }

    /**
     * Determine file type using WordPress's current allowed MIME policy.
     *
     * @param string $relativePath Upload-relative filename whose extension determines the type.
     * @return string|null Allowed MIME type, or null for unsupported extensions.
     */
    public function getMimeType(string $relativePath): ?string
    {
        $fileType = wp_check_filetype($relativePath, get_allowed_mime_types());
        return $fileType['type'] ?: null;
    }

    /**
     * Reject unsafe paths without sanitizing them into different valid filenames.
     *
     * @param string $relativePath Decoded upload-relative path to check.
     * @return boolean Whether the path contains only permitted segments and bytes.
     */
    public function isValidPath(string $relativePath): bool
    {
        if (
            $relativePath === '' || strlen($relativePath) > 2048
            || preg_match('/[\x00-\x1f\x7f\\\\%?#]/', $relativePath)
        ) {
            return false;
        }
        foreach (explode('/', $relativePath) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                return false;
            }
        }
        return true;
    }
}
