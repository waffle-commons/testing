<?php

declare(strict_types=1);

namespace Waffle\Commons\Testing\Kernel;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

use function array_key_exists;
use function explode;
use function is_array;
use function json_decode;
use function json_last_error;
use function mb_trim;
use function parse_str;
use function parse_url;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function strtoupper;
use function substr;
use function urldecode;

/**
 * Builds the server request a worker would receive, as the production
 * `GlobalsFactory` derives it: CGI server parameters, headers, query
 * parameters, cookies and the parsed body (see {@see KernelClient}).
 *
 * The request headers and the CGI server parameters come from one header set,
 * so the two always agree, `Host` and `Content-Length` included.
 *
 * @internal The implementation of {@see KernelClient::createRequest()}.
 */
final readonly class ServerRequestBuilder
{
    /**
     * The attribute the production factory reports a body it did not decode with, and its values: utils'
     * `RequestBodyError`, spelled out because this component does not require utils. They never change within v1
     * (contracts' BC-POLICY.md §7), and a test on each side asserts them.
     */
    private const string BODY_ERROR = 'waffle.body_error';
    private const string MALFORMED_JSON = 'malformed_json';
    private const string TOO_LARGE = 'too_large';

    /** The production factory's default limits: a JSON body past them is not decoded. */
    private const int MAX_JSON_BYTES = 1_048_576;
    private const int MAX_JSON_DEPTH = 64;

    public function __construct(
        private ServerRequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
    ) {}

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $server  Server parameters that replace the defaults.
     *
     * @throws InvalidArgumentException When `$uri` is neither a path nor an absolute URI, or the body is multipart.
     */
    public function build(
        string $method,
        string $uri,
        array $headers,
        string $body,
        array $server,
    ): ServerRequestInterface {
        $method = strtoupper($method);
        $target = str_starts_with($uri, '/') ? 'http://' . KernelClient::DEFAULT_HOST . $uri : $uri;
        $parts = self::uriParts($uri, $target);
        $headers = self::headerSet($parts['authority'], $headers, $body);

        $request = $this->requestFactory->createServerRequest($method, $target, [
            ...self::serverParams($method, $parts, $headers),
            ...$server,
        ]);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $queryParams = [];
        parse_str($parts['query'], $queryParams);
        $request = $request
            ->withQueryParams($queryParams)
            ->withCookieParams(self::cookies($request->getHeaderLine('cookie')));

        if ($body !== '') {
            $request = $request->withBody($this->streamFactory->createStream($body));
        }

        [$parsedBody, $error] = self::parsedBody($method, $request->getHeaderLine('content-type'), $body);
        $request = $request->withParsedBody($parsedBody);

        return $error === null ? $request : $request->withAttribute(self::BODY_ERROR, $error);
    }

    /**
     * The parts of the request target the server parameters need.
     *
     * @return array{scheme: string, host: string, port: string, authority: string, path: string, query: string}
     *
     * @throws InvalidArgumentException When `$target` has no host.
     */
    private static function uriParts(string $uri, string $target): array
    {
        $parts = parse_url($target);
        if ($parts === false || !array_key_exists('host', $parts)) {
            throw new InvalidArgumentException(
                'The request URI must be a path or an absolute URI with a host, got "' . $uri . '".',
            );
        }

        $scheme = $parts['scheme'] ?? 'http';
        $port = $parts['port'] ?? null;

        return [
            'scheme' => $scheme,
            'host' => $parts['host'],
            'port' => (string) ($port ?? ($scheme === 'https' ? 443 : 80)),
            'authority' => $port === null ? $parts['host'] : $parts['host'] . ':' . $port,
            'path' => $parts['path'] ?? '/',
            'query' => $parts['query'] ?? '',
        ];
    }

    /**
     * The request's headers: the target's `Host`, the body's `Content-Length`,
     * then the test's headers, which win.
     *
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    private static function headerSet(string $authority, array $headers, string $body): array
    {
        $defaults = ['host' => $authority];
        if ($body !== '') {
            $defaults['content-length'] = (string) strlen($body);
        }

        return [...$defaults, ...$headers];
    }

    /**
     * The CGI server parameters of the request, its headers included.
     *
     * @param array{scheme: string, host: string, port: string, authority: string, path: string, query: string} $parts
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    private static function serverParams(string $method, array $parts, array $headers): array
    {
        $query = $parts['query'];
        $params = [
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $query === '' ? $parts['path'] : $parts['path'] . '?' . $query,
            'QUERY_STRING' => $query,
            'SERVER_NAME' => $parts['host'],
            'SERVER_PORT' => $parts['port'],
            'REMOTE_ADDR' => KernelClient::DEFAULT_REMOTE_ADDR,
        ];
        if ($parts['scheme'] === 'https') {
            $params['HTTPS'] = 'on';
        }

        foreach ($headers as $name => $value) {
            $params[self::cgiName($name)] = $value;
        }

        return $params;
    }

    /**
     * The CGI name of a request header: `Content-Type` is `CONTENT_TYPE`, any
     * other header `HTTP_` plus its name (`X-Api-Key` is `HTTP_X_API_KEY`).
     */
    private static function cgiName(string $header): string
    {
        $name = strtoupper(str_replace('-', '_', $header));

        return $name === 'CONTENT_TYPE' || $name === 'CONTENT_LENGTH' ? $name : 'HTTP_' . $name;
    }

    /**
     * Parses a `Cookie` header (`a=1; b=two%20words`) into the cookie
     * parameters: values URL-decoded, the first cookie of a name kept.
     *
     * @return array<string, string>
     */
    private static function cookies(string $header): array
    {
        $cookies = [];
        foreach (explode(';', $header) as $pair) {
            $separator = strpos($pair, '=');
            if ($separator === false) {
                continue;
            }

            $name = mb_trim(substr($pair, 0, $separator));
            if ($name === '' || array_key_exists($name, $cookies)) {
                continue;
            }

            $cookies[$name] = urldecode(substr($pair, $separator + 1));
        }

        return $cookies;
    }

    /**
     * The parsed body as the production `GlobalsFactory` derives it, and the error it reports for a JSON body it
     * does not decode.
     *
     * @return array{0: array|null, 1: string|null}
     *
     * @throws InvalidArgumentException When the body is `multipart/form-data`, which the bridge does not build.
     */
    private static function parsedBody(string $method, string $contentType, string $body): array
    {
        if ($method !== 'POST') {
            return [null, null];
        }

        $mime = mb_trim(strtolower(explode(';', $contentType)[0]));
        if ($mime === 'application/x-www-form-urlencoded') {
            $form = [];
            parse_str($body, $form);

            return [$form, null];
        }

        if ($mime === 'multipart/form-data') {
            throw new InvalidArgumentException('The testing bridge does not build multipart/form-data bodies.');
        }

        return $mime === 'application/json' && $body !== '' ? self::parsedJson($body) : [null, null];
    }

    /** @return array{0: array|null, 1: string|null} */
    private static function parsedJson(string $body): array
    {
        if (strlen($body) > self::MAX_JSON_BYTES) {
            return [null, self::TOO_LARGE];
        }

        // json_decode() returns its result untyped: it is kept in a one-element
        // list and narrowed in place, never bound on its own.
        $decoded = [json_decode($body, true, self::MAX_JSON_DEPTH)];
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [null, self::MALFORMED_JSON];
        }

        return [is_array($decoded[0]) ? $decoded[0] : null, null];
    }
}
