<?php

namespace Bayfront\RouteIt\Tests;

use Bayfront\RouteIt\DispatchException;
use Bayfront\RouteIt\RouteItException;
use Bayfront\RouteIt\Router;
use Bayfront\RouteIt\Tests\Fixtures\AbstractController;
use Bayfront\RouteIt\Tests\Fixtures\RequiresArguments;
use Bayfront\RouteIt\Tests\Fixtures\StringableValue;
use Bayfront\RouteIt\Tests\Fixtures\TestController;
use Closure;
use PHPUnit\Framework\TestCase;

class RouterTest extends TestCase
{

    /**
     * @var array<mixed>
     */
    private array $server;

    /**
     * @var array<mixed>
     */
    private array $get;

    protected function setUp(): void
    {

        $this->server = $_SERVER;
        $this->get = $_GET;

        // Ensure fixture classes are loaded, so case-insensitive class lookups work on any filesystem

        class_exists(TestController::class);
        class_exists(AbstractController::class);
        class_exists(RequiresArguments::class);

    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = $this->get;
    }

    /**
     * Sets the current request, and returns a new router for the "example.com" host.
     *
     * @param string $uri
     * @param string $method
     * @param string $host
     * @param array{automapping_enabled?: bool, automapping_namespace?: string, automapping_route_prefix?: string, class_namespace?: string, files_root_path?: string, force_lowercase_url?: bool} $options
     * @param array<string, string> $query
     * @return Router
     */
    private function router(string $uri = '/', string $method = 'GET', string $host = 'example.com', array $options = [], array $query = []): Router
    {

        unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['SERVER_NAME']);

        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['HTTP_HOST'] = $host;
        $_SERVER['REQUEST_URI'] = $uri;
        $_GET = $query;

        return (new Router($options))->setHost('example.com');

    }

    /**
     * A destination which returns the parameters passed to it.
     *
     * @return Closure
     */
    private function echoParams(): Closure
    {
        return static function (array $params): array {
            return $params;
        };
    }

    /**
     * Returns the resolved destination, or "fallback" if the request resolves to the fallback.
     *
     * @param Router $router
     * @return mixed
     */
    private function destination(Router $router): mixed
    {

        $router->addFallback('ANY', 'fallback');

        return $router->resolve()['destination'];

    }

    /*
     * Configuration
     */

    public function testHostIsLowercaseAndTrimmed(): void
    {
        $this->assertSame('example.org', $this->router()->setHost('/Example.ORG/')->getHost());
    }

    public function testRoutePrefixIsSanitized(): void
    {

        $router = $this->router();

        $this->assertSame('/api/v1', $router->setRoutePrefix('Api/V1/')->getRoutePrefix());
        $this->assertSame('', $router->setRoutePrefix('/')->getRoutePrefix());
        $this->assertSame('', $router->setRoutePrefix('//')->getRoutePrefix());

    }

    public function testRoutesAreStoredByMethodHostAndPath(): void
    {

        $router = $this->router()->setRoutePrefix('/api')->get('/Users/', 'A', ['a' => 1], 'users');

        $this->assertSame([
            'GET' => [
                'example.com' => [
                    '/api/users' => [
                        'destination' => 'A',
                        'params' => ['a' => 1],
                        'name' => 'users'
                    ]
                ]
            ]
        ], $router->getRoutes());

    }

    public function testHostAliases(): void
    {

        $router = $this->router()->addHostAlias(['127.0.0.1:8080', 'EXAMPLE.com', ''])->addHostAlias('localhost', 'other.com');

        $this->assertSame([
            '127.0.0.1:8080' => 'example.com',
            'localhost' => 'other.com'
        ], $router->getHostAliases());

    }

    public function testExceptionsExtendBaseException(): void
    {
        $this->assertInstanceOf(RouteItException::class, new DispatchException());
    }

    /*
     * Request methods
     */

    public function testRouteHelpersUseTheirMethod(): void
    {

        $router = $this->router()
            ->any('/a', 'A')
            ->connect('/a', 'A')
            ->delete('/a', 'A')
            ->get('/a', 'A')
            ->head('/a', 'A')
            ->options('/a', 'A')
            ->patch('/a', 'A')
            ->post('/a', 'A')
            ->put('/a', 'A')
            ->trace('/a', 'A');

        $this->assertSame(['ANY', 'CONNECT', 'DELETE', 'GET', 'HEAD', 'OPTIONS', 'PATCH', 'POST', 'PUT', 'TRACE'], array_keys($router->getRoutes()));

    }

    public function testLowercaseMethodsMatch(): void
    {

        $this->assertSame('A', $this->destination($this->router('/a', 'POST')->addRoute('post', '/a', 'A')));
        $this->assertSame('A', $this->destination($this->router('/a', 'PUT')->addRoute('any', '/a', 'A')));

    }

    public function testInvalidMethodDefaultsToGet(): void
    {

        $router = $this->router()->addRoute('INVALID', '/a', 'A');

        $this->assertSame(['GET'], array_keys($router->getRoutes()));

    }

    /*
     * Matching
     */

    public function testExactRouteMatches(): void
    {

        $router = $this->router('/users/list')->get('/users/list', 'A', ['a' => 1]);

        $this->assertSame([
            'type' => 'route',
            'destination' => 'A',
            'status' => 200,
            'params' => ['global' => true, 'a' => 1]
        ], $router->resolve(['global' => true]));

        $this->assertSame(['global' => true, 'a' => 1], $router->getResolvedParameters());

    }

    public function testRootRouteMatches(): void
    {

        $this->assertSame('root', $this->destination($this->router('/')->get('/', 'root')));
        $this->assertSame('root', $this->destination($this->router('')->get('/', 'root')));

    }

    public function testPathContainingOnlySlashesMatchesRoot(): void
    {
        $this->assertSame('root', $this->destination($this->router('//')->get('/', 'root')));
    }

    public function testRoutesAreHostSpecific(): void
    {

        $router = $this->router('/a', 'GET', 'other.com')->get('/a', 'A');

        $this->assertSame('fallback', $this->destination($router));

    }

    public function testHostAliasMatchesRoutes(): void
    {

        $router = $this->router('/a', 'GET', '127.0.0.1:8080')->get('/a', 'A')->addHostAlias('127.0.0.1:8080');

        $this->assertSame('A', $this->destination($router));

    }

    public function testRoutesForAliasTakePrecedence(): void
    {

        $router = $this->router('/a', 'GET', 'localhost')
            ->get('/a', 'host')
            ->addHostAlias('localhost')
            ->setHost('localhost')
            ->get('/a', 'alias');

        $this->assertSame('alias', $this->destination($router));

    }

    public function testRequestPathsAreCaseInsensitive(): void
    {
        $this->assertSame('A', $this->destination($this->router('/Users')->get('/users', 'A')));
    }

    public function testNumericStaticSegmentsAreComparedStrictly(): void
    {

        // First segment

        $this->assertSame('fallback', $this->destination($this->router('/01/b')->get('/1/{*:a}', 'A')));
        $this->assertSame('fallback', $this->destination($this->router('/1e0/b')->get('/1/{*:a}', 'A')));

        // Other segments

        $this->assertSame('fallback', $this->destination($this->router('/x/01/b')->get('/x/1/{*:a}', 'A')));
        $this->assertSame('fallback', $this->destination($this->router('/b/01')->get('/{*:a}/1', 'A')));

        $this->assertSame('A', $this->destination($this->router('/1/b')->get('/1/{*:a}', 'A')));

    }

    /**
     * @return array<string, array{string, string, array<mixed>|null}>
     */
    public static function wildcardProvider(): array
    {
        return [
            'any' => ['/a/{*:v}', '/a/x-y_z.1', ['v' => 'x-y_z.1']],
            'alpha' => ['/a/{alpha:v}', '/a/abc', ['v' => 'abc']],
            'alpha invalid' => ['/a/{alpha:v}', '/a/abc1', null],
            'num' => ['/a/{num:v}', '/a/123', ['v' => '123']],
            'num invalid' => ['/a/{num:v}', '/a/12a', null],
            'alphanum' => ['/a/{alphanum:v}', '/a/abc123', ['v' => 'abc123']],
            'alphanum invalid' => ['/a/{alphanum:v}', '/a/abc-123', null],
            'uuid' => ['/a/{uuid:v}', '/a/0F8FAD5B-D9CB-469F-A165-70867728950E', ['v' => '0f8fad5b-d9cb-469f-a165-70867728950e']],
            'uuid invalid' => ['/a/{uuid:v}', '/a/0f8fad5b-d9cb-469f-a165-70867728950', null],
            'uuid uppercase type' => ['/a/{UUID:v}', '/a/0f8fad5b-d9cb-469f-a165-70867728950e', ['v' => '0f8fad5b-d9cb-469f-a165-70867728950e']],
            'catch-all' => ['/a/{**:v}', '/a/b/c/d', ['v' => 'b/c/d']],
            'optional present' => ['/a/{?:v}', '/a/b', ['v' => 'b']],
            'optional missing' => ['/a/{?:v}', '/a', []],
            'optional not last' => ['/a/{?:v}', '/a/b/c', null],
            'invalid type' => ['/a/{invalid:v}', '/a/b', null],
            'invalid syntax' => ['/a/{v}', '/a/b', null],
            'too many segments' => ['/a/{*:v}', '/a/b/c', null]
        ];
    }

    /**
     * @dataProvider wildcardProvider
     *
     * @param string $route
     * @param string $uri
     * @param array<mixed>|null $expected_params (Null when the route does not match)
     * @return void
     * @throws DispatchException
     */
    public function testWildcards(string $route, string $uri, ?array $expected_params): void
    {

        $router = $this->router($uri)->get($route, $this->echoParams())->addFallback('ANY', 'fallback');

        $resolved = $router->resolve();

        if (null === $expected_params) {
            $this->assertSame('fallback', $resolved['type']);
            return;
        }

        $this->assertSame('route', $resolved['type']);
        $this->assertSame($expected_params, $resolved['params']);

    }

    public function testWildcardsOverwritePredefinedParameters(): void
    {

        $router = $this->router('/a/5')->get('/a/{num:id}', 'A', ['id' => 1, 'b' => 2]);

        $this->assertSame(['id' => '5', 'b' => 2], $router->resolve()['params']);

    }

    public function testMissingOptionalWildcardKeepsPredefinedParameter(): void
    {

        $router = $this->router('/a')->get('/a/{?:page}', 'A', ['page' => 1]);

        $this->assertSame(['page' => 1], $router->resolve()['params']);

    }

    /*
     * Redirects
     */

    public function testInternalRedirect(): void
    {

        $router = $this->router('/old', 'GET', 'example.com', [], ['a' => 'b'])->addRedirect('GET', '/old', '/new', 301);

        $this->assertSame([
            'GET' => [
                'example.com' => [
                    '/old' => [
                        'destination' => 'http://example.com/new',
                        'status' => 301,
                        'internal' => true
                    ]
                ]
            ]
        ], $router->getRedirects());

        $this->assertSame([
            'type' => 'redirect',
            'destination' => 'http://example.com/new?a=b',
            'status' => 301,
            'params' => []
        ], $router->resolve());

    }

    public function testExternalRedirectWithWildcard(): void
    {

        $router = $this->router('/old/5')->addRedirect('ANY', '/old/{num:id}', 'https://example.org/new');

        $resolved = $router->resolve();

        $this->assertSame('https://example.org/new', $resolved['destination']);
        $this->assertSame(302, $resolved['status']);

    }

    public function testInternalRedirectRemainsOnAlias(): void
    {

        $router = $this->router('/old', 'GET', '127.0.0.1:8080')
            ->addRedirect('GET', '/old', '/new')
            ->addHostAlias('127.0.0.1:8080');

        $this->assertSame('http://127.0.0.1:8080/new', $router->resolve()['destination']);

    }

    public function testRedirectToSelfIsIgnored(): void
    {

        $router = $this->router('/a')->addRedirect('GET', '/a', '/a')->get('/a', 'A');

        $this->assertSame('route', $router->resolve()['type']);

    }

    public function testForceLowercaseRedirect(): void
    {

        $router = $this->router('/Users', 'GET', 'example.com', ['force_lowercase_url' => true], ['A' => 'B']);

        $this->assertSame([
            'type' => 'redirect',
            'destination' => 'http://example.com/users?A=B',
            'status' => 301,
            'params' => []
        ], $router->resolve());

    }

    /*
     * Fallbacks
     */

    public function testFallback(): void
    {

        $router = $this->router('/missing', 'POST')
            ->addFallback('GET', 'get')
            ->addFallback(['post'], 'post', ['a' => 1, 'b' => 1]);

        $this->assertSame([
            'type' => 'fallback',
            'destination' => 'post',
            'status' => 404,
            'params' => ['a' => 1, 'b' => 2]
        ], $router->resolve(['b' => 2]));

        $this->assertSame(['GET', 'POST'], array_keys($router->getFallbacks()));

    }

    public function testAnyFallbackTakesPrecedence(): void
    {

        $router = $this->router('/missing')->addFallback('GET', 'get')->addFallback('ANY', 'any');

        $this->assertSame('any', $router->resolve()['destination']);

    }

    public function testResolveWithoutMatchThrows(): void
    {

        $this->expectException(DispatchException::class);

        $this->router('/missing')->resolve();

    }

    /**
     * Runs in a separate process, as http_response_code cannot be set once output has started.
     *
     * @runInSeparateProcess
     * @return void
     * @throws DispatchException
     */
    public function testDispatchToFallback(): void
    {

        $router = $this->router('/missing')->addFallback('ANY', $this->echoParams(), ['a' => 1, 'b' => 1]);

        $this->assertSame(['b' => 1, 'a' => 1], $router->dispatchToFallback(['b' => 2]));

    }

    public function testDispatchToFallbackWithoutFallbackThrows(): void
    {

        $this->expectException(DispatchException::class);

        $this->router('/missing')->dispatchToFallback();

    }

    /*
     * Named routes
     */

    public function testNamedRoutes(): void
    {

        $router = $this->router('/users/5')
            ->get('/users/{num:id}', 'A', [], 'user')
            ->get('/users/{num:id}/posts/{num:post}', 'B', [], 'post')
            ->addNamedRoute('/about', 'about');

        $router->resolve();

        $this->assertSame([
            'about' => 'http://example.com/about',
            'post' => 'http://example.com/users/5/posts/{num:post}',
            'user' => 'http://example.com/users/5'
        ], $router->getNamedRoutes());

        $this->assertSame('http://example.com/users/5/posts/7', $router->getNamedRoute('post', '', ['post' => 7]));
        $this->assertSame('default', $router->getNamedRoute('missing', 'default'));

    }

    public function testNamedRoutesUseCurrentProtocol(): void
    {

        $router = $this->router()->get('/a', 'A', [], 'name');

        // The protocol changes between calls (e.g. a long-running process), so the cached URLs must be rebuilt

        $urls = ['http' => $router->getNamedRoute('name')];

        $_SERVER['HTTPS'] = 'on';

        $urls['https'] = $router->getNamedRoute('name');

        $_SERVER['HTTPS'] = 'off';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

        $urls['forwarded'] = $router->getNamedRoute('name');

        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);

        $urls['http again'] = $router->getNamedRoute('name');

        $this->assertSame([
            'http' => 'http://example.com/a',
            'https' => 'https://example.com/a',
            'forwarded' => 'https://example.com/a',
            'http again' => 'http://example.com/a'
        ], $urls);

    }

    public function testInternalRedirectUsesCurrentProtocol(): void
    {

        $_SERVER['HTTPS'] = 'on';

        $router = (new Router([]))->setHost('example.com')->addRedirect('GET', '/old', '/new');

        $this->assertSame('https://example.com/new', $router->getRedirects()['GET']['example.com']['/old']['destination']);

    }

    public function testNamedRouteWildcardsUseOnlyScalarAndStringableValues(): void
    {

        $router = $this->router()->get('/a/{*:a}/{*:b}/{*:c}', 'A', [], 'name');

        $this->assertSame('http://example.com/a/{*:a}/stringable/1', $router->getNamedRoute('name', '', [
            'a' => ['array'],
            'b' => new StringableValue(),
            'c' => true
        ]));

    }

    /*
     * Dispatching
     */

    public function testDispatchToRoute(): void
    {

        $router = $this->router('/a/5')->get('/a/{num:id}', $this->echoParams(), ['b' => 1]);

        $this->assertSame(['g' => 1, 'b' => 1, 'id' => '5'], $router->dispatch(['g' => 1]));

    }

    public function testDispatchToNamedRoute(): void
    {

        $router = $this->router()->get('/a', $this->echoParams(), ['a' => 1], 'name');

        $this->assertSame(['a' => 1], $router->dispatchTo('name', ['ignored' => true]));
        $this->assertSame(['a' => 1], $router->getResolvedParameters());

    }

    public function testDispatchToNamedRouteWithoutDestinationThrows(): void
    {

        $this->expectException(DispatchException::class);
        $this->expectExceptionMessage('named route has no destination');

        $this->router()->addNamedRoute('/about', 'about')->dispatchTo('about');

    }

    public function testDispatchToNamedRouteLoopThrows(): void
    {

        $this->expectException(DispatchException::class);
        $this->expectExceptionMessage('named route loop');

        $this->router()->get('/a', 'b', [], 'a')->get('/b', 'a', [], 'b')->dispatchTo('a');

    }

    public function testDispatchToFile(): void
    {

        $router = $this->router('/', 'GET', 'example.com', ['files_root_path' => __DIR__ . '/files/']);

        ob_start();
        $result = $router->dispatchTo('@page.php');
        $output = ob_get_clean();

        $this->assertTrue($result);
        $this->assertSame('page', $output);

    }

    public function testDispatchToMissingFileDoesNotExposePath(): void
    {

        $router = $this->router('/', 'GET', 'example.com', ['files_root_path' => __DIR__ . '/files']);

        try {
            $router->dispatchTo('@missing.php');
            $this->fail('DispatchException was not thrown');
        } catch (DispatchException $e) {
            $this->assertSame('Unable to dispatch: file does not exist (@missing.php)', $e->getMessage());
        }

    }

    public function testDispatchToClassMethod(): void
    {

        $router = $this->router('/', 'GET', 'example.com', ['class_namespace' => 'Bayfront\\RouteIt\\Tests\\Fixtures']);

        $this->assertSame(['show' => ['a' => 1]], $router->dispatchTo('TestController:show', ['a' => 1]));
        $this->assertSame(['show' => []], $router->dispatchTo(TestController::class . ':show'));
        $this->assertSame('static', $router->dispatchTo('TestController:staticMethod'));
        $this->assertSame('invoked', $router->dispatchTo('TestController:__invoke'));

    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidClassMethodProvider(): array
    {
        return [
            'private method' => ['TestController:hidden', 'method is not public'],
            'abstract class' => ['AbstractController:show', 'class cannot be instantiated without arguments'],
            'constructor arguments' => ['RequiresArguments:show', 'class cannot be instantiated without arguments'],
            'missing method' => ['TestController:missing', 'invalid destination'],
            'missing class' => ['Missing:show', 'invalid destination'],
            'invalid class name' => ['../TestController:show', 'invalid destination'],
            'invalid method name' => ['TestController:show()', 'invalid destination']
        ];
    }

    /**
     * @dataProvider invalidClassMethodProvider
     *
     * @param string $destination
     * @param string $message
     * @return void
     * @throws DispatchException
     */
    public function testDispatchToInvalidClassMethodThrows(string $destination, string $message): void
    {

        $this->expectException(DispatchException::class);
        $this->expectExceptionMessage($message);

        $this->router('/', 'GET', 'example.com', ['class_namespace' => 'Bayfront\\RouteIt\\Tests\\Fixtures'])->dispatchTo($destination);

    }

    public function testDispatchToInvalidDestinationThrows(): void
    {

        $this->expectException(DispatchException::class);

        $this->router()->dispatchTo(['not', 'callable']);

    }

    /*
     * Automapping
     */

    /**
     * @param string $uri
     * @return Router
     */
    private function automapRouter(string $uri): Router
    {

        return $this->router($uri, 'GET', 'example.com', [
            'automapping_enabled' => true,
            'automapping_namespace' => 'Bayfront\\RouteIt\\Tests\\Fixtures',
            'automapping_route_prefix' => '/app'
        ])->addFallback('ANY', 'fallback');

    }

    public function testAutomapping(): void
    {

        $this->assertSame([
            'type' => 'automap',
            'destination' => 'Bayfront\\RouteIt\\Tests\\Fixtures\\TestController:show',
            'status' => 200,
            'params' => ['id' => '5']
        ], $this->automapRouter('/app/TestController/show/5')->resolve());

        $this->assertSame('Bayfront\\RouteIt\\Tests\\Fixtures\\TestController:index', $this->automapRouter('/app/TestController')->resolve()['destination']);

    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidAutomapProvider(): array
    {
        return [
            'magic method' => ['/app/TestController/__construct'],
            'invoke' => ['/app/TestController/__invoke'],
            'private method' => ['/app/TestController/hidden'],
            'abstract class' => ['/app/AbstractController/show'],
            'constructor arguments' => ['/app/RequiresArguments/show'],
            'invalid class name' => ['/app/Test..Controller/show'],
            'outside prefix' => ['/TestController/show'],
            'too many segments' => ['/app/TestController/show/5/6']
        ];
    }

    /**
     * @dataProvider invalidAutomapProvider
     *
     * @param string $uri
     * @return void
     * @throws DispatchException
     */
    public function testInvalidAutomapResolvesToFallback(string $uri): void
    {
        $this->assertSame('fallback', $this->automapRouter($uri)->resolve()['type']);
    }

}
