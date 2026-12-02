<?php

declare(strict_types=1);

namespace BEAR\Swoole;

use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Swoole\Http\Request;

use function array_change_key_case;
use function base64_decode;
use function explode;
use function is_array;
use function is_int;
use function is_scalar;
use function is_string;
use function parse_url;
use function str_contains;
use function str_replace;
use function strlen;
use function strncasecmp;
use function substr;

use const CASE_UPPER;
use const PHP_URL_PATH;

/** @SuppressWarnings(PHPMD.ExcessiveClassComplexity) */
final readonly class SwooleServerRequestConverter
{
    private const PORT_KEYS = ['SERVER_PORT', 'REMOTE_PORT'];
    private const BASIC_PREFIX = 'Basic ';
    private const DIGEST_PREFIX = 'Digest ';

    public function __construct(
        private ServerRequestFactoryInterface $serverRequestFactory,
        private UriFactoryInterface $uriFactory,
        private UploadedFileFactoryInterface $uploadedFileFactory,
        private StreamFactoryInterface $streamFactory
    ) {
    }

    public function createFromSwoole(Request $swooleRequest): ServerRequestInterface
    {
        $server = self::toGlobals($swooleRequest);
        $method = isset($server['REQUEST_METHOD']) && is_string($server['REQUEST_METHOD'])
            ? $server['REQUEST_METHOD']
            : 'GET';
        $headers = $swooleRequest->header ?? [];
        $uri = $this->parseUri($server);

        $serverRequest = $this->serverRequestFactory->createServerRequest(
            $method,
            $uri,
            $server
        );

        $serverRequest = $this->addHeaders($headers, $serverRequest);

        $content = is_string($swooleRequest->rawContent()) ? $swooleRequest->rawContent() : '';
        $stream = $this->streamFactory->createStream($content);
        $stream->rewind();

        return $serverRequest
            ->withProtocolVersion($this->parseProtocol($server))
            ->withCookieParams($swooleRequest->cookie ?? [])
            ->withQueryParams($swooleRequest->get ?? [])
            ->withParsedBody($swooleRequest->post ?? [])
            ->withBody($stream)
            ->withUploadedFiles($this->parseUploadedFiles($swooleRequest->files ?? []));
    }

    /**
     * @param array<string, string> $headers
     */
    private function addHeaders(array $headers, ServerRequestInterface $serverRequest): ServerRequestInterface
    {
        foreach ($headers as $name => $value) {
            if ($serverRequest->hasHeader($name)) {
                continue;
            }

            $serverRequest = $serverRequest->withAddedHeader($name, $value);
        }

        return $serverRequest;
    }

    /**
     * Convert Swoole request to a standard $_SERVER compatible array.
     *
     * @return array<string, mixed>
     */
    public static function toGlobals(Request $request): array
    {
        $server = self::stringifyPorts(array_change_key_case($request->server ?? [], CASE_UPPER));
        foreach ($request->header ?? [] as $name => $value) {
            $key = 'HTTP_' . str_replace('-', '_', strtoupper((string) $name));
            if ($name === 'content-type') {
                $key = 'CONTENT_TYPE';
            }
            if ($name === 'content-length') {
                $key = 'CONTENT_LENGTH';
            }
            $server[$key] = $value;
        }

        // Swoole does not populate php://input, so expose the raw request body
        // via HTTP_RAW_POST_DATA for BEAR.Sunday's router (JSON/form PUT/PATCH/DELETE).
        // Drop any client-supplied "Raw-Post-Data" header first: it maps to the same
        // key and would otherwise let a header inject the request body on an empty body.
        unset($server['HTTP_RAW_POST_DATA']);
        $rawContent = $request->rawContent();
        if (is_string($rawContent) && $rawContent !== '') {
            $server['HTTP_RAW_POST_DATA'] = $rawContent;
        }

        return self::addAuthValues($server);
    }

    /**
     * PHP fills these as strings; Swoole gives ints.
     *
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed>
     */
    private static function stringifyPorts(array $server): array
    {
        foreach (self::PORT_KEYS as $key) {
            if (is_int($server[$key] ?? null)) {
                $server[$key] = (string) $server[$key];
            }
        }

        return $server;
    }

    /**
     * Derive PHP_AUTH_* from the Authorization header as PHP does; Swoole leaves them out.
     *
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed>
     */
    private static function addAuthValues(array $server): array
    {
        $authorization = $server['HTTP_AUTHORIZATION'] ?? null;
        if (! is_string($authorization)) {
            return $server;
        }

        if (strncasecmp($authorization, self::DIGEST_PREFIX, strlen(self::DIGEST_PREFIX)) === 0) {
            $server['PHP_AUTH_DIGEST'] = substr($authorization, strlen(self::DIGEST_PREFIX));

            return $server;
        }

        if (strncasecmp($authorization, self::BASIC_PREFIX, strlen(self::BASIC_PREFIX)) !== 0) {
            return $server;
        }

        // Non-strict decoding, as PHP does: whitespace inside the credentials is skipped.
        $credentials = base64_decode(substr($authorization, strlen(self::BASIC_PREFIX)));
        if (! str_contains($credentials, ':')) {
            return $server;
        }

        [$user, $password] = explode(':', $credentials, 2);
        $server['PHP_AUTH_USER'] = $user;
        // PHP leaves PHP_AUTH_PW unset for an empty password.
        if ($password !== '') {
            $server['PHP_AUTH_PW'] = $password;
        }

        return $server;
    }

    /**
     * @param array<string, mixed> $server
     */
    private function parseProtocol(array $server): string
    {
        $defaultProtocol = '1.1';
        $protocol = $server['SERVER_PROTOCOL'] ?? null;

        return is_scalar($protocol) ? str_replace('HTTP/', '', (string) $protocol) : $defaultProtocol;
    }

    /**
     * @param array<string, mixed> $server
     */
    private function parseUri(array $server): UriInterface
    {
        $uri = $this->uriFactory->createUri();
        $uri = $uri->withScheme($this->detectScheme($server));
        [$uri, $portSet] = $this->applyHost($uri, $server);
        if (! $portSet) {
            $uri = $this->applyPort($uri, $server);
        }

        $uri = $this->applyPath($uri, $server);

        return $this->applyQuery($uri, $server);
    }

    /** @param array<string, mixed> $server */
    private function detectScheme(array $server): string
    {
        $xForwardedProto = $server['HTTP_X_FORWARDED_PROTO'] ?? null;
        if (is_scalar($xForwardedProto)) {
            return (string) $xForwardedProto;
        }

        $https = $server['HTTPS'] ?? null;
        if (is_scalar($https) && $https !== 'off') {
            return 'https';
        }

        return 'http';
    }

    /**
     * @param array<string, mixed> $server
     *
     * @return array{0: UriInterface, 1: bool} URI and whether port was set from HTTP_HOST
     */
    private function applyHost(UriInterface $uri, array $server): array
    {
        $httpHost = $server['HTTP_HOST'] ?? null;
        if (is_scalar($httpHost)) {
            $host = (string) $httpHost;
            $portSet = false;
            if (str_contains($host, ':')) {
                [$host, $port] = explode(':', $host, 2);
                $uri = $uri->withPort((int) $port);
                $portSet = true;
            }

            return [$uri->withHost($host), $portSet];
        }

        $serverName = $server['SERVER_NAME'] ?? null;
        if (is_scalar($serverName)) {
            return [$uri->withHost((string) $serverName), false];
        }

        return [$uri, false];
    }

    /** @param array<string, mixed> $server */
    private function applyPort(UriInterface $uri, array $server): UriInterface
    {
        $serverPort = $server['SERVER_PORT'] ?? null;

        return is_scalar($serverPort) ? $uri->withPort((int) $serverPort) : $uri;
    }

    /** @param array<string, mixed> $server */
    private function applyPath(UriInterface $uri, array $server): UriInterface
    {
        $requestUri = $server['REQUEST_URI'] ?? null;
        if (! is_scalar($requestUri)) {
            return $uri;
        }

        $path = parse_url((string) $requestUri, PHP_URL_PATH);

        return is_string($path) ? $uri->withPath($path) : $uri;
    }

    /** @param array<string, mixed> $server */
    private function applyQuery(UriInterface $uri, array $server): UriInterface
    {
        $queryString = $server['QUERY_STRING'] ?? null;

        return is_scalar($queryString) ? $uri->withQuery((string) $queryString) : $uri;
    }

    /**
     * @param array<string, mixed> $uploadedFiles
     *
     * @return array<string, mixed>
     *
     * @codeCoverageIgnore Requires actual file uploads
     */
    private function parseUploadedFiles(array $uploadedFiles): array
    {
        $parsed = [];
        foreach ($uploadedFiles as $key => $file) {
            $uploadedFile = $this->createUploadedFile($file);
            if ($uploadedFile !== null) {
                $parsed[$key] = $uploadedFile;
            }
        }

        return $parsed;
    }

    /**
     * @param mixed $file
     *
     * @codeCoverageIgnore Requires actual file uploads
     */
    private function createUploadedFile($file): ?\Psr\Http\Message\UploadedFileInterface
    {
        if (! $this->isValidUploadedFile($file)) {
            return null;
        }

        /** @var array{tmp_name: string, size?: mixed, error?: mixed, name?: mixed, type?: mixed} $file */
        return $this->uploadedFileFactory->createUploadedFile(
            $this->streamFactory->createStreamFromFile($file['tmp_name']),
            $this->extractInt($file, 'size'),
            $this->extractInt($file, 'error') ?? 0,
            $this->extractString($file, 'name'),
            $this->extractString($file, 'type')
        );
    }

    /**
     * @param mixed $file
     *
     * @codeCoverageIgnore Requires actual file uploads
     */
    private function isValidUploadedFile($file): bool
    {
        return is_array($file) && isset($file['tmp_name']) && is_string($file['tmp_name']);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @codeCoverageIgnore Requires actual file uploads
     */
    private function extractInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_scalar($value) ? (int) $value : null;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @codeCoverageIgnore Requires actual file uploads
     */
    private function extractString(array $data, string $key): ?string
    {
        return isset($data[$key]) && is_string($data[$key]) ? $data[$key] : null;
    }
}
