<?php

declare(strict_types=1);

namespace BEAR\Swoole;

use BEAR\Resource\Module\ResourceModule;
use BEAR\Resource\Module\ResourceObjectModule;
use BEAR\Resource\ResourceInterface;
use BEAR\Sunday\Extension\Server\ServerContextInterface;
use BEAR\Sunday\Module\SundayModule;
use BEAR\SwooleFake\Resource\Page\WebContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use Swoole\Coroutine\WaitGroup;
use Swoole\Http\Request;

use function array_flip;
use function array_intersect_key;

class Psr7SwooleModuleTest extends TestCase
{
    public function testToGlobalsWithContentTypeAndContentLength(): void
    {
        $request = new Request();
        $request->server = ['request_method' => 'POST'];
        $request->header = [
            'content-type' => 'application/json',
            'content-length' => '123',
            'x-custom' => 'value',
        ];

        $server = SwooleServerRequestConverter::toGlobals($request);

        $this->assertSame('application/json', $server['CONTENT_TYPE']);
        $this->assertSame('123', $server['CONTENT_LENGTH']);
        $this->assertSame('value', $server['HTTP_X_CUSTOM']);
    }

    public function testToGlobalsExposesRawBodyAsHttpRawPostData(): void
    {
        $request = new FakeRawRequest();
        $request->server = ['request_method' => 'PUT'];
        $request->header = ['content-type' => 'application/json'];
        $request->rawBody = '{"title":"x"}';

        $server = SwooleServerRequestConverter::toGlobals($request);

        $this->assertSame('{"title":"x"}', $server['HTTP_RAW_POST_DATA']);
    }

    public function testToGlobalsDropsSpoofedRawPostDataHeader(): void
    {
        $request = new FakeRawRequest();
        $request->server = ['request_method' => 'PUT'];
        // Maps to HTTP_RAW_POST_DATA; must not be honoured as the body.
        $request->header = ['raw-post-data' => 'injected'];
        $request->rawBody = false;

        $server = SwooleServerRequestConverter::toGlobals($request);

        $this->assertArrayNotHasKey('HTTP_RAW_POST_DATA', $server);
    }

    public function testToGlobalsGivesPortsAsStrings(): void
    {
        $request = new Request();
        $request->server = ['server_port' => 8080, 'remote_port' => 51355, 'request_time' => 1700000000];

        $server = SwooleServerRequestConverter::toGlobals($request);

        $this->assertSame('8080', $server['SERVER_PORT']);
        $this->assertSame('51355', $server['REMOTE_PORT']);
        $this->assertSame(1700000000, $server['REQUEST_TIME']);
    }

    /**
     * Expected values measured with `php -S` and php-cgi.
     *
     * @return array<string, array{string, array<string, string>}>
     */
    public static function authorizationProvider(): array
    {
        return [
            'basic' => ['Basic YWxpY2U6czNjcmV0', ['PHP_AUTH_USER' => 'alice', 'PHP_AUTH_PW' => 's3cret']],
            'scheme is case-insensitive' => ['BASIC YWxpY2U6czNjcmV0', ['PHP_AUTH_USER' => 'alice', 'PHP_AUTH_PW' => 's3cret']],
            'whitespace in credentials' => ['Basic   YWxp Y2U6czNjcmV0', ['PHP_AUTH_USER' => 'alice', 'PHP_AUTH_PW' => 's3cret']],
            'password keeps later colons' => ['Basic YTpiOmM=', ['PHP_AUTH_USER' => 'a', 'PHP_AUTH_PW' => 'b:c']],
            'empty user' => ['Basic OnB3', ['PHP_AUTH_USER' => '', 'PHP_AUTH_PW' => 'pw']],
            'empty password' => ['Basic dTo=', ['PHP_AUTH_USER' => 'u']],
            'empty user and password' => ['Basic Og==', ['PHP_AUTH_USER' => '']],
            'no colon' => ['Basic YWxpY2U=', []],
            'broken base64' => ['Basic !!!notbase64', []],
            'no credentials' => ['Basic', []],
            'digest' => ['digest username="bob", realm="r"', ['PHP_AUTH_DIGEST' => 'username="bob", realm="r"']],
            'other scheme' => ['Bearer abc.def', []],
        ];
    }

    /** @param array<string, string> $expected */
    #[DataProvider('authorizationProvider')]
    public function testToGlobalsDerivesPhpAuthValues(string $authorization, array $expected): void
    {
        $request = new Request();
        $request->server = [];
        $request->header = ['authorization' => $authorization];

        $server = SwooleServerRequestConverter::toGlobals($request);

        $actual = array_intersect_key($server, array_flip(['PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST']));
        $this->assertSame($expected, $actual);
        $this->assertSame($authorization, $server['HTTP_AUTHORIZATION']);
    }

    public function testServerContextGivesPortAndAuthValues(): void
    {
        $values = [];
        // Assert outside the coroutine: a failure thrown inside Co\run is fatal to the PHPUnit process.
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(static function () use (&$values): void {
            $request = new Request();
            $request->server = ['server_port' => 8080];
            $request->header = ['authorization' => 'Basic YWxpY2U6czNjcmV0'];
            SwooleRequestProvider::seed($request);

            $context = new SwooleServerContext();
            foreach (['SERVER_PORT', 'PHP_AUTH_USER', 'PHP_AUTH_PW'] as $key) {
                $values[$key] = $context->get($key);
            }
        });

        $this->assertSame(['SERVER_PORT' => '8080', 'PHP_AUTH_USER' => 'alice', 'PHP_AUTH_PW' => 's3cret'], $values);
    }

    public function testCreateFromSwooleWithHttps(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $injector = new Injector(new SwooleModule());
            $request = new Request();
            $request->get = [];
            $request->post = [];
            $request->server = [
                'request_method' => 'GET',
                'request_uri' => '/secure',
                'https' => 'on',
                'server_port' => 443,
            ];
            $request->header = ['host' => 'example.com'];
            $request->cookie = [];

            SwooleRequestProvider::seed($request);
            $serverRequest = $injector->getInstance(ServerRequestInterface::class);

            $this->assertSame('https', $serverRequest->getUri()->getScheme());
        });
    }

    public function testCreateFromSwooleWithXForwardedProto(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $injector = new Injector(new SwooleModule());
            $request = new Request();
            $request->get = [];
            $request->post = [];
            $request->server = [
                'request_method' => 'GET',
                'request_uri' => '/proxy',
            ];
            $request->header = [
                'host' => 'example.com',
                'x-forwarded-proto' => 'https',
            ];
            $request->cookie = [];

            SwooleRequestProvider::seed($request);
            $serverRequest = $injector->getInstance(ServerRequestInterface::class);

            $this->assertSame('https', $serverRequest->getUri()->getScheme());
        });
    }

    public function testCreateFromSwooleWithServerName(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $injector = new Injector(new SwooleModule());
            $request = new Request();
            $request->get = [];
            $request->post = [];
            $request->server = [
                'request_method' => 'GET',
                'request_uri' => '/',
                'server_name' => 'fallback.example.com',
                'server_port' => 8080,
            ];
            $request->header = [];
            $request->cookie = [];

            SwooleRequestProvider::seed($request);
            $serverRequest = $injector->getInstance(ServerRequestInterface::class);

            $this->assertSame('fallback.example.com', $serverRequest->getUri()->getHost());
            $this->assertSame(8080, $serverRequest->getUri()->getPort());
        });
    }

    public function testCreateFromSwooleWithoutRequestMethod(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $injector = new Injector(new SwooleModule());
            $request = new Request();
            $request->get = [];
            $request->post = [];
            $request->server = [
                'request_uri' => '/',
            ];
            $request->header = [];
            $request->cookie = [];

            SwooleRequestProvider::seed($request);
            $serverRequest = $injector->getInstance(ServerRequestInterface::class);

            $this->assertSame('GET', $serverRequest->getMethod());
        });
    }

    public function testPsr7SwooleModule(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $injector = new Injector(new SwooleModule());
            $requestProvider = $injector->getInstance(SwooleRequestProvider::class);
            $request = new Request();
            $request->get = [];
            $request->post = [];
            $request->server = [
                'request_method' => 'GET',
                'request_uri' => '/',
                'path_info' => '/',
            ];
            $request->header = [];
            $request->cookie = [];
            SwooleRequestProvider::seed($request);
            $this->assertInstanceOf(RequestInterface::class, $requestProvider->get());

            // New bindings
            $instance1 = $injector->getInstance(ServerRequestInterface::class);
            $instance2 = $injector->getInstance(ServerRequestInterface::class);
            $this->assertInstanceOf(ServerRequestInterface::class, $instance1);
            $this->assertSame($instance1, $instance2); // Should be same in same coroutine due to context caching
            $this->assertInstanceOf(UriInterface::class, $injector->getInstance(UriInterface::class));

            // Child coroutine mobility test
            $childRequest = null;
            $wg = new WaitGroup();
            $wg->add();
            go(static function () use (&$childRequest, $injector, $wg): void {
                $childRequest = $injector->getInstance(ServerRequestInterface::class);
                $wg->done();
            });
            $wg->wait();

            $this->assertInstanceOf(ServerRequestInterface::class, $childRequest);
            $this->assertSame($instance1->getMethod(), $childRequest->getMethod());
        });
    }

    public function testConcurrentRequestIsolation(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $injector = new Injector(new SwooleModule());
            $iterations = 100;
            $results = [];
            $wg = new WaitGroup();

            for ($i = 0; $i < $iterations; $i++) {
                $wg->add();
                $index = $i;
                $isPost = $i % 2 === 0;

                go(static function () use (&$results, $injector, $index, $isPost, $wg): void {
                    $request = new Request();
                    $request->get = $isPost ? [] : ['id' => (string) $index];
                    $request->post = $isPost ? ['id' => (string) $index] : [];
                    $request->server = [
                        'request_method' => $isPost ? 'POST' : 'GET',
                        'request_uri' => '/test/' . $index,
                        'path_info' => '/test/' . $index,
                    ];
                    $request->header = [];
                    $request->cookie = [];

                    SwooleRequestProvider::seed($request);

                    // Add small random delay to increase chance of race condition
                    usleep(random_int(0, 1000));

                    $serverRequest = $injector->getInstance(ServerRequestInterface::class);

                    $parsedBody = $serverRequest->getParsedBody();
                    $postId = is_array($parsedBody) ? ($parsedBody['id'] ?? null) : null;

                    $results[$index] = [
                        'expected_method' => $isPost ? 'POST' : 'GET',
                        'actual_method' => $serverRequest->getMethod(),
                        'expected_uri' => '/test/' . $index,
                        'actual_uri' => $serverRequest->getUri()->getPath(),
                        'expected_id' => (string) $index,
                        'actual_id' => $isPost
                            ? $postId
                            : ($serverRequest->getQueryParams()['id'] ?? null),
                    ];

                    $wg->done();
                });
            }

            $wg->wait();

            // Verify all requests maintained isolation
            $this->assertCount($iterations, $results);

            foreach ($results as $index => $result) {
                $this->assertSame(
                    $result['expected_method'],
                    $result['actual_method'],
                    "Request {$index}: Method mismatch - expected {$result['expected_method']}, got {$result['actual_method']}"
                );
                $this->assertSame(
                    $result['expected_uri'],
                    $result['actual_uri'],
                    "Request {$index}: URI mismatch"
                );
                $this->assertSame(
                    $result['expected_id'],
                    $result['actual_id'],
                    "Request {$index}: ID mismatch - expected {$result['expected_id']}, got " . ($result['actual_id'] ?? 'null')
                );
            }
        });
    }

    public function testSundayServerContextIsBoundToSwooleServerContext(): void
    {
        $module = new class extends AbstractModule {
            protected function configure(): void
            {
                // SwooleModule must be installed first (Ray.Di uses first-wins for bindings)
                $this->install(new SwooleModule());
                $this->install(new SundayModule());
                $this->install(new ResourceModule('BEAR\SwooleFake'));
                $this->install(new ResourceObjectModule([WebContext::class]));
            }
        };

        $context = (new Injector($module))->getInstance(ServerContextInterface::class);

        $this->assertInstanceOf(SwooleServerContext::class, $context);
    }

    public function testWebContextParamIsolation(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $module = new class extends AbstractModule {
                protected function configure(): void
                {
                    // SwooleModule must be installed first (Ray.Di uses first-wins for bindings)
                    $this->install(new SwooleModule());
                    $this->install(new ResourceModule('BEAR\SwooleFake'));
                    $this->install(new ResourceObjectModule([WebContext::class]));
                }
            };
            $injector = new Injector($module);
            $resource = $injector->getInstance(ResourceInterface::class);

            $iterations = 50;
            $results = [];
            $wg = new WaitGroup();

            for ($i = 0; $i < $iterations; $i++) {
                $wg->add();
                $index = $i;

                go(static function () use (&$results, $resource, $index, $wg): void {
                    $request = new Request();
                    $request->get = ['q' => 'query' . $index];
                    $request->post = ['f' => 'form' . $index];
                    $request->server = [
                        'request_method' => 'POST',
                        'request_uri' => '/web-context',
                    ];
                    $request->header = [];
                    $request->cookie = ['c' => 'cookie' . $index];

                    SwooleRequestProvider::seed($request);

                    // Add small random delay to increase chance of race condition
                    usleep(random_int(0, 1000));

                    $ro = $resource->post('page://self/web-context');
                    $body = $ro->body;
                    assert(is_array($body));

                    $results[$index] = [
                        'expected_query' => 'query' . $index,
                        'actual_query' => $body['query'],
                        'expected_form' => 'form' . $index,
                        'actual_form' => $body['form'],
                        'expected_cookie' => 'cookie' . $index,
                        'actual_cookie' => $body['cookie'],
                        'expected_method' => 'POST',
                        'actual_method' => $body['method'],
                    ];

                    $wg->done();
                });
            }

            $wg->wait();

            // Verify all requests maintained isolation
            $this->assertCount($iterations, $results);

            foreach ($results as $index => $result) {
                $this->assertSame(
                    $result['expected_query'],
                    $result['actual_query'],
                    "Request {$index}: Query mismatch"
                );
                $this->assertSame(
                    $result['expected_form'],
                    $result['actual_form'],
                    "Request {$index}: Form mismatch"
                );
                $this->assertSame(
                    $result['expected_cookie'],
                    $result['actual_cookie'],
                    "Request {$index}: Cookie mismatch"
                );
                $this->assertSame(
                    $result['expected_method'],
                    $result['actual_method'],
                    "Request {$index}: Method mismatch"
                );
            }
        });
    }

    public function testHostWithPort(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $injector = new Injector(new SwooleModule());
            $request = new Request();
            $request->get = [];
            $request->post = [];
            $request->server = [
                'request_method' => 'GET',
                'request_uri' => '/',
            ];
            $request->header = ['host' => 'example.com:8080'];
            $request->cookie = [];

            SwooleRequestProvider::seed($request);
            $serverRequest = $injector->getInstance(ServerRequestInterface::class);

            $this->assertSame('example.com', $serverRequest->getUri()->getHost());
            $this->assertSame(8080, $serverRequest->getUri()->getPort());
        });
    }

    public function testRequestUriWithQueryString(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $injector = new Injector(new SwooleModule());
            $request = new Request();
            $request->get = ['foo' => 'bar'];
            $request->post = [];
            $request->server = [
                'request_method' => 'GET',
                'request_uri' => '/path?foo=bar&baz=qux',
                'query_string' => 'foo=bar&baz=qux',
            ];
            $request->header = ['host' => 'example.com'];
            $request->cookie = [];

            SwooleRequestProvider::seed($request);
            $serverRequest = $injector->getInstance(ServerRequestInterface::class);

            // Path should not contain query string
            $this->assertSame('/path', $serverRequest->getUri()->getPath());
            $this->assertSame('foo=bar&baz=qux', $serverRequest->getUri()->getQuery());
        });
    }

    /**
     * Guards the specific way the original bug shipped: Responder::__invoke reading a
     * `$this->response` field instead of the seeded coroutine context. seed()/find() alone
     * (below) can't catch a regression that reintroduces such a field but leaves seed()
     * untouched, since that test never calls __invoke.
     */
    public function testResponderCarriesNoMutablePerRequestState(): void
    {
        $this->assertSame([], (new \ReflectionClass(Responder::class))->getProperties());
    }

    public function testResponderReadsResponseFromOwnCoroutineContext(): void
    {
        /** @phpstan-ignore-next-line function.notFound */
        \Co\run(function (): void {
            $iterations = 50;
            $wg = new WaitGroup();
            $matched = [];

            for ($i = 0; $i < $iterations; $i++) {
                $wg->add();
                $index = $i;
                go(static function () use (&$matched, $index, $wg): void {
                    $response = new \Swoole\Http\Response();
                    Responder::seed($response);

                    // Widen the window in which a shared field would be clobbered by a sibling.
                    usleep(random_int(0, 1000));

                    $matched[$index] = CoroutineContextFinder::find(\Swoole\Http\Response::class, \Swoole\Http\Response::class) === $response;
                    $wg->done();
                });
            }

            $wg->wait();

            // A go() closure that silently never ran must fail the test, not vacuously pass it.
            $this->assertCount($iterations, $matched);
            $this->assertNotContains(false, $matched, 'Every coroutine must read back its own seeded Response, never a sibling\'s');
        });
    }
}
