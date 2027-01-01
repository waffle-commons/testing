<?php

declare(strict_types=1);

namespace Waffle\Commons\Testing\Kernel;

use Closure;
use InvalidArgumentException;
use JsonException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;
use Waffle\Commons\Contracts\Config\Exception\InvalidConfigurationExceptionInterface;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Core\TerminableInterface;
use Waffle\Commons\Testing\Exception\MissingServiceException;

use function json_encode;

/**
 * Sends requests through an application kernel in-process, as the FrankenPHP
 * worker does, with no web server and no network ([TEST-01]).
 *
 * `boot()` runs the kernel's boot sequence and gives the test one chance to
 * swap test doubles into the container, between `boot()` and `configure()`,
 * before the container locks ([CARRY-04]). A double reaches what the container
 * resolves (controllers and their dependencies), not a collaborator the
 * application's kernel factory built up front.
 *
 * Every request runs the worker's sequence: `handle()`, then `terminate()` when
 * the kernel is terminable, then `reset()` — even when the kernel throws. Sending
 * the same request twice therefore shows whether any state leaks from one
 * request into the next.
 *
 * Requests are built with the PSR-17 factories the kernel's container provides,
 * and carry what the production `GlobalsFactory` derives from a real request:
 * CGI server parameters, query parameters, cookies, and the parsed body. Like
 * production, a body is parsed only for `POST`: a urlencoded form into an array,
 * a JSON body into an array (`null` when it is empty, malformed or a scalar).
 * Any other method leaves the parsed body `null`, as it is in production today.
 */
final readonly class KernelClient
{
    public const string DEFAULT_HOST = 'localhost';

    public const string DEFAULT_REMOTE_ADDR = '127.0.0.1';

    private function __construct(
        private KernelInterface $kernel,
        private ServerRequestBuilder $requests,
    ) {}

    /**
     * Boots the kernel, lets `$configure` swap test doubles into its container,
     * then configures the kernel, which locks the container.
     *
     * @param null|Closure(ContainerInterface): void $configure
     *
     * @throws MissingServiceException                When the container provides no PSR-17 server-request or stream
     *                                                 factory.
     * @throws ContainerExceptionInterface            When the kernel cannot lock its container, or a registration fails.
     * @throws InvalidConfigurationExceptionInterface When the kernel's configuration cannot be used.
     */
    public static function boot(KernelInterface $kernel, ?Closure $configure = null): self
    {
        $kernel->boot();
        if ($configure !== null) {
            $configure($kernel->container);
        }

        $kernel->configure();

        return new self(
            $kernel,
            new ServerRequestBuilder(
                self::service($kernel->container, ServerRequestFactoryInterface::class),
                self::service($kernel->container, StreamFactoryInterface::class),
            ),
        );
    }

    /**
     * The kernel's container, to read a service after a request (a repository, a
     * double the kernel resolved). Its registrations are locked.
     */
    public function container(): ContainerInterface
    {
        return $this->kernel->container;
    }

    /**
     * Sends a request and returns the response.
     *
     * @param string                $uri     A path (`/users/42?expand=1`, served as `http://localhost`) or an absolute URI.
     * @param array<string, string> $headers
     * @param array<string, string> $server  Server parameters that replace the defaults, e.g. `REMOTE_ADDR`.
     *
     * @throws InvalidArgumentException               When `$uri` is neither a path nor an absolute URI, or the body is
     *                                                 multipart.
     * @throws ContainerExceptionInterface            When the kernel cannot resolve its request handler.
     * @throws InvalidConfigurationExceptionInterface When the kernel's configuration cannot be used.
     * @throws Throwable                              The first failure of the kernel's reset(), on which a worker ends.
     */
    public function request(
        string $method,
        string $uri,
        array $headers = [],
        string $body = '',
        array $server = [],
    ): TestResponse {
        return $this->send($this->createRequest($method, $uri, $headers, $body, $server));
    }

    /**
     * Sends `$data` as a JSON body, with `Content-Type` and `Accept` set to
     * `application/json` unless `$headers` says otherwise.
     *
     * @param array<string, string> $headers
     *
     * @throws JsonException                          When `$data` holds a value JSON cannot encode.
     * @throws InvalidArgumentException               When `$uri` is neither a path nor an absolute URI.
     * @throws ContainerExceptionInterface            When the kernel cannot resolve its request handler.
     * @throws InvalidConfigurationExceptionInterface When the kernel's configuration cannot be used.
     * @throws Throwable                              The first failure of the kernel's reset(), on which a worker ends.
     */
    public function jsonRequest(string $method, string $uri, array $data, array $headers = []): TestResponse
    {
        $json = json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return $this->request(
            $method,
            $uri,
            ['content-type' => 'application/json', 'accept' => 'application/json', ...$headers],
            $json,
        );
    }

    /**
     * Sends a prepared request through the worker's sequence: handle, terminate,
     * reset. The body is read before the kernel terminates, as the worker emits it.
     *
     * @throws ContainerExceptionInterface            When the kernel cannot resolve its request handler.
     * @throws InvalidConfigurationExceptionInterface When the kernel's configuration cannot be used.
     * @throws Throwable                              The first failure of the kernel's reset(), on which a worker ends.
     */
    public function send(ServerRequestInterface $request): TestResponse
    {
        try {
            $response = $this->kernel->handle($request);
            $received = new TestResponse($response, (string) $response->getBody());

            if ($this->kernel instanceof TerminableInterface) {
                $this->kernel->terminate($request, $response);
            }

            return $received;
        } finally {
            $this->kernel->reset();
        }
    }

    /**
     * Builds the request a worker would receive, without sending it.
     *
     * @param string                $uri     A path (served as `http://localhost`) or an absolute URI.
     * @param array<string, string> $headers
     * @param array<string, string> $server  Server parameters that replace the defaults, e.g. `REMOTE_ADDR`.
     *
     * @throws InvalidArgumentException When `$uri` is neither a path nor an absolute URI, or the body is multipart.
     */
    public function createRequest(
        string $method,
        string $uri,
        array $headers = [],
        string $body = '',
        array $server = [],
    ): ServerRequestInterface {
        return $this->requests->build($method, $uri, $headers, $body, $server);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     *
     * @throws MissingServiceException When the container has no `$id`, or what it returns is not one.
     */
    private static function service(ContainerInterface $container, string $id): object
    {
        if (!$container->has($id)) {
            throw new MissingServiceException($id);
        }

        try {
            // The container returns its entries untyped: the entry is kept in a
            // one-element list and narrowed in place, never bound on its own.
            $service = [$container->get($id)];
        } catch (ContainerExceptionInterface $exception) {
            throw new MissingServiceException($id, $exception);
        }

        if (!$service[0] instanceof $id) {
            throw new MissingServiceException($id);
        }

        return $service[0];
    }
}
