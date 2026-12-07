<?php

declare(strict_types=1);

namespace Bayfront\RouteIt\Tests;

use Bayfront\HttpRequest\Request;
use Bayfront\HttpResponse\Response;
use Bayfront\HttpResponse\Exceptions\HeadersSentException;
use Bayfront\HttpResponse\Exceptions\ResponseSentException;
use Bayfront\RouteIt\DispatchException;
use Bayfront\RouteIt\RouteDefinitionException;
use Bayfront\RouteIt\RouteItException;
use Bayfront\RouteIt\Router;
use Bayfront\RouteIt\Tests\Fixtures\RecordingEmitter;
use Bayfront\RouteIt\Tests\Fixtures\RequiresArguments;
use Bayfront\RouteIt\Tests\Fixtures\TestController;
use Closure;
use PHPUnit\Framework\TestCase;

class RouterTest extends TestCase
{

    /**
     * @param string $uri
     * @param string $method
     * @param string $host
     * @param array{class_namespace?: string, files_root_path?: string} $options
     * @param array<string, mixed> $server
     * @param Response|null $response (Defaults to a response using a RecordingEmitter)
     * @return Router
     */
    private function router(string $uri = '/', string $method = 'GET', string $host = 'example.com', array $options = [], array $server = [], ?Response $response = null): Router
    {

        $query_string = (string)parse_url($uri, PHP_URL_QUERY);

        $request = new Request(
            server: array_merge([
                'REQUEST_METHOD' => $method,
                'HTTP_HOST' => $host,
                'REQUEST_URI' => $uri,
                'QUERY_STRING' => $query_string,
                'REMOTE_ADDR' => '1.2.3.4'
            ], $server),
            get: [],
            post: [],
            cookie: [],
            files: [],
            body: '',
            headers: null
        );

        return (new Router($request, $response ?? new Response(new RecordingEmitter()), $options))->setHost('example.com');

    }

    /**
     * A destination which returns the parameters passed to it.
     *
     * @return Closure
     */
    private function echoParams(): Closure
    {
        return static fn(mixed $params): mixed => $params;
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

        $this->assertSame('/api/v1', $router->setRoutePrefix('api/v1/')->getRoutePrefix());
        $this->assertSame('', $router->setRoutePrefix('/')->getRoutePrefix());

    }

    public function testRoutesAreStoredByMethodHostAndPath(): void
    {

        $router = $this->router()->setRoutePrefix('/Api')->get('/Users/', 'A', ['a' => 1], 'users');

        $this->assertSame([
            'GET' => [
                'example.com' => [
                    '/Api/Users' => [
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

    public function testMethodsAreCaseInsensitive(): void
    {

        $router = $this->router('/a', 'POST')->addRoute(['get', 'post'], '/a', 'A');

        $this->assertSame(['GET', 'POST'], array_keys($router->getRoutes()));
        $this->assertSame('A', $this->destination($router));

    }

    public function testInvalidMethodThrows(): void
    {

        foreach (['addRoute', 'addRedirect', 'addFallback'] as $method) {

            try {

                match ($method) {
                    'addRoute' => $this->router()->addRoute(['GET', 'INVALID'], '/a', 'A'),
                    'addRedirect' => $this->router()->addRedirect('INVALID', '/a', '/b'),
                    default => $this->router()->addFallback('INVALID', 'A')
                };

                $this->fail('Expected exception for ' . $method);

            } catch (RouteDefinitionException) {
                $this->addToAssertionCount(1);
            }

        }

    }

    public function testInvalidMethodAddsNoRoutes(): void
    {

        $router = $this->router();

        try {
            $router->addRoute(['GET', 'INVALID'], '/a', 'A');
        } catch (RouteDefinitionException) {
        }

        $this->assertSame([], $router->getRoutes());

    }

    public function testRouteForOtherMethodDoesNotMatch(): void
    {
        $this->assertSame('fallback', $this->destination($this->router('/a', 'POST')->get('/a', 'A')));
    }

    public function testAnyRouteMatchesAllMethods(): void
    {
        $this->assertSame('A', $this->destination($this->router('/a', 'DELETE')->any('/a', 'A')));
    }

    public function testAnyRouteTakesPrecedence(): void
    {
        $this->assertSame('ANY', $this->destination($this->router('/a')->get('/a', 'GET')->any('/a', 'ANY')));
    }

    /*
     * Exact matching
     */

    public function testRootRoute(): void
    {

        foreach (['/', '', '//'] as $path) {
            $this->assertSame('root', $this->destination($this->router($path)->get('/', 'root')), $path);
        }

    }

    public function testExactMatch(): void
    {

        $this->assertSame('A', $this->destination($this->router('/users/list/')->get('users/list', 'A')));
        $this->assertSame('fallback', $this->destination($this->router('/users')->get('/users/list', 'A')));

    }

    public function testPathsAreCaseSensitive(): void
    {

        $this->assertSame('A', $this->destination($this->router('/About')->get('/About', 'A')));
        $this->assertSame('fallback', $this->destination($this->router('/about')->get('/About', 'A')));
        $this->assertSame('fallback', $this->destination($this->router('/ABOUT')->get('/about', 'A')));
        $this->assertSame('B', $this->destination($this->router('/about')->get('/About', 'A')->get('/about', 'B')));

    }

    public function testHostsAreCaseInsensitive(): void
    {
        $this->assertSame('A', $this->destination($this->router('/a', 'GET', 'EXAMPLE.com')->get('/a', 'A')));
    }

    public function testOtherHostDoesNotMatch(): void
    {
        $this->assertSame('fallback', $this->destination($this->router('/a', 'GET', 'other.com')->get('/a', 'A')));
    }

    public function testQueryStringIsIgnored(): void
    {
        $this->assertSame('A', $this->destination($this->router('/a?b=c')->get('/a', 'A')));
    }

    public function testEncodedPathMatchesExactly(): void
    {
        $this->assertSame('A', $this->destination($this->router('/caf%C3%A9')->get('/café', 'A')));
    }

    /*
     * Wildcards
     */

    /**
     * @param string $uri
     * @param string $route
     * @return mixed
     */
    private function wildcardParams(string $uri, string $route): mixed
    {

        $router = $this->router($uri)->get($route, 'A', ['default' => 'value'])->addFallback('ANY', 'fallback');

        $resolved = $router->resolve();

        return $resolved['destination'] === 'A' ? $resolved['params'] : 'fallback';

    }

    public function testAnyWildcard(): void
    {

        $this->assertSame(['default' => 'value', 'slug' => 'My-Post'], $this->wildcardParams('/posts/My-Post', '/posts/{*:slug}'));
        $this->assertSame('fallback', $this->wildcardParams('/posts/a%20b', '/posts/{*:slug}'));
        $this->assertSame('fallback', $this->wildcardParams('/posts', '/posts/{*:slug}'));

    }

    public function testAlphaWildcard(): void
    {

        $this->assertSame(['default' => 'value', 'name' => 'abc'], $this->wildcardParams('/n/abc', '/n/{alpha:name}'));
        $this->assertSame('fallback', $this->wildcardParams('/n/abc1', '/n/{alpha:name}'));

    }

    public function testNumWildcard(): void
    {

        $this->assertSame(['default' => 'value', 'id' => '42'], $this->wildcardParams('/n/42', '/n/{num:id}'));
        $this->assertSame('fallback', $this->wildcardParams('/n/4a', '/n/{num:id}'));
        $this->assertSame('fallback', $this->wildcardParams('/n/-1', '/n/{num:id}'));

    }

    public function testAlphanumWildcard(): void
    {

        $this->assertSame(['default' => 'value', 'code' => 'Ab12'], $this->wildcardParams('/n/Ab12', '/n/{alphanum:code}'));
        $this->assertSame('fallback', $this->wildcardParams('/n/Ab-12', '/n/{alphanum:code}'));

    }

    public function testUuidWildcard(): void
    {

        $valid = [
            '0192f4a8-7c3e-7b21-9d4f-3a6e8c1b2d5f', // v7
            '550E8400-E29B-41D4-A716-446655440000', // v4, uppercase
            '00000000-0000-0000-0000-000000000000', // Nil
            'ffffffff-ffff-ffff-ffff-ffffffffffff', // Max
            '1ec9414c-232a-6b00-b3c8-9e6bdeced846' // v6
        ];

        foreach ($valid as $uuid) {
            $this->assertSame(['default' => 'value', 'id' => $uuid], $this->wildcardParams('/u/' . $uuid, '/u/{uuid:id}'), $uuid);
        }

        $invalid = [
            '0192f4a8-7c3e-7b21-9d4f-3a6e8c1b2d5', // Too short
            '0192f4a8-7c3e-7b21-9d4f-3a6e8c1b2d5f0', // Too long
            '0192f4a87c3e-7b21-9d4f-3a6e8c1b2d5f0', // Misplaced hyphen
            '0192f4a8-7c3e-7b21-9d4f-3a6e8c1b2d5g', // Not hexadecimal
            '0192f4a87c3e7b219d4f3a6e8c1b2d5f', // No hyphens
            '0192f4a8-7c3e-7b21-9d4f-3a6e8c1b2d5f%0A', // Trailing newline
            '%7B0192f4a8-7c3e-7b21-9d4f-3a6e8c1b2d5f%7D' // Braces
        ];

        foreach ($invalid as $uuid) {
            $this->assertSame('fallback', $this->wildcardParams('/u/' . $uuid, '/u/{uuid:id}'), $uuid);
        }

    }

    public function testCatchAllWildcard(): void
    {

        $this->assertSame(['default' => 'value', 'path' => 'a/B/c'], $this->wildcardParams('/files/a/B/c', '/files/{**:path}'));
        $this->assertSame(['default' => 'value', 'path' => 'a'], $this->wildcardParams('/files/a', '/files/{**:path}'));

    }

    public function testOptionalWildcard(): void
    {

        $this->assertSame(['default' => 'value', 'page' => '2'], $this->wildcardParams('/list/2', '/list/{?:page}'));
        $this->assertSame(['default' => 'value'], $this->wildcardParams('/list', '/list/{?:page}'));
        $this->assertSame('fallback', $this->wildcardParams('/list/2/3', '/list/{?:page}'));

    }

    public function testWildcardOverwritesRouteParameter(): void
    {
        $this->assertSame(['default' => 'wildcard'], $this->wildcardParams('/d/wildcard', '/d/{*:default}'));
    }

    public function testOptionalWildcardKeepsRouteParameterWhenMissing(): void
    {
        $this->assertSame(['default' => 'value'], $this->wildcardParams('/d', '/d/{?:default}'));
    }

    public function testWildcardNamesKeepCase(): void
    {
        $this->assertSame(['default' => 'value', 'userId' => '42', 'postSlug' => 'My-Post'], $this->wildcardParams('/users/42/posts/My-Post', '/users/{num:userId}/posts/{*:postSlug}'));
    }

    public function testWildcardTypesAreCaseInsensitive(): void
    {
        $this->assertSame(['default' => 'value', 'theName' => 'abc'], $this->wildcardParams('/n/abc', '/n/{ALPHA:theName}'));
    }

    public function testWildcardStaticSegmentsAreCaseSensitive(): void
    {

        $this->assertSame('fallback', $this->wildcardParams('/users/42', '/Users/{num:id}'));
        $this->assertSame('fallback', $this->wildcardParams('/u/42/Posts', '/u/{num:id}/posts'));

    }

    public function testStaticSegmentsAreComparedStrictly(): void
    {

        $this->assertSame('fallback', $this->wildcardParams('/1e1/x', '/10/{*:a}'));
        $this->assertSame('fallback', $this->wildcardParams('/x/01/y', '/x/1/{*:a}'));
        $this->assertSame(['default' => 'value', 'a' => 'y'], $this->wildcardParams('/x/1/y', '/x/1/{*:a}'));

    }

    public function testWildcardValuesAreDecodedPerSegment(): void
    {

        $this->assertSame(['default' => 'value', 'tag' => 'café'], $this->wildcardParams('/tags/caf%C3%A9', '/tags/{*:tag}'));
        $this->assertSame(['default' => 'value', 'name' => 'a/b'], $this->wildcardParams('/files/a%2Fb', '/files/{*:name}'));
        $this->assertSame(['default' => 'value', 'q' => 'a+b'], $this->wildcardParams('/s/a+b', '/s/{*:q}'));

    }

    public function testInvalidWildcardNeverMatches(): void
    {

        $this->assertSame('fallback', $this->wildcardParams('/x/abc', '/x/{invalid:name}'));
        $this->assertSame('fallback', $this->wildcardParams('/x/abc', '/x/{name}'));

    }

    public function testExactMatchTakesPrecedenceOverWildcard(): void
    {
        $this->assertSame('exact', $this->destination($this->router('/users/me')->get('/users/{*:id}', 'wildcard')->get('/users/me', 'exact')));
    }

    /*
     * Host aliases
     */

    public function testAliasMatchesHostRoutes(): void
    {
        $this->assertSame('A', $this->destination($this->router('/a', 'GET', '127.0.0.1:8080')->get('/a', 'A')->addHostAlias('127.0.0.1:8080')));
    }

    public function testAliasRoutesTakePrecedence(): void
    {

        $router = $this->router('/a', 'GET', 'localhost')
            ->get('/a', 'host')
            ->addHostAlias('localhost')
            ->setHost('localhost')
            ->get('/a', 'alias');

        $this->assertSame('alias', $this->destination($router));

    }

    public function testAliasPortMustMatch(): void
    {
        $this->assertSame('fallback', $this->destination($this->router('/a', 'GET', '127.0.0.1:9000')->get('/a', 'A')->addHostAlias('127.0.0.1:8080')));
    }

    /*
     * Redirects
     */

    public function testRedirect(): void
    {

        $router = $this->router('/old?a=b')->addRedirect('GET', '/old', '/new', 301);

        $this->assertSame([
            'type' => 'redirect',
            'destination' => 'http://example.com/new?a=b',
            'status' => 301,
            'params' => []
        ], $router->resolve());

    }

    public function testRedirectDefaultStatus(): void
    {
        $this->assertSame(302, $this->router('/old')->addRedirect('GET', '/old', '/new')->resolve()['status']);
    }

    public function testExternalRedirect(): void
    {

        $router = $this->router('/old')->addRedirect('ANY', '/old', 'https://elsewhere.com/new');

        $this->assertSame('https://elsewhere.com/new', $router->resolve()['destination']);
        $this->assertSame([
            'ANY' => [
                'example.com' => [
                    '/old' => [
                        'destination' => 'https://elsewhere.com/new',
                        'status' => 302
                    ]
                ]
            ]
        ], $router->getRedirects());

    }

    public function testInternalRedirectIsMarked(): void
    {
        $this->assertSame([
            'destination' => 'http://example.com/prefix/new',
            'status' => 302,
            'internal' => true
        ], $this->router()->setRoutePrefix('/prefix')->addRedirect('GET', '/old', '/new')->getRedirects()['GET']['example.com']['/prefix/old']);
    }

    public function testRedirectWithWildcard(): void
    {
        $this->assertSame('http://example.com/new', $this->router('/old/42')->addRedirect('GET', '/old/{num:id}', '/new')->resolve()['destination']);
    }

    public function testRedirectPathIsCaseSensitive(): void
    {
        $this->assertSame('fallback', $this->destination($this->router('/old')->addRedirect('GET', '/Old', '/new')));
    }

    public function testRedirectTakesPrecedenceOverRoute(): void
    {
        $this->assertSame('redirect', $this->router('/a')->get('/a', 'A')->addRedirect('GET', '/a', '/b')->resolve()['type']);
    }

    public function testRedirectToSelfIsIgnored(): void
    {
        $this->assertSame('A', $this->destination($this->router('/a')->get('/a', 'A')->addRedirect('GET', '/a', '/a')));
    }

    public function testInternalRedirectStaysOnAlias(): void
    {

        $router = $this->router('/old', 'GET', '127.0.0.1:8080')->addRedirect('GET', '/old', '/new')->addHostAlias('127.0.0.1:8080');

        $this->assertSame('http://127.0.0.1:8080/new', $router->resolve()['destination']);

    }

    public function testRedirectUsesHttpsWhenRequestIsHttps(): void
    {
        $this->assertSame('https://example.com/new', $this->router('/old', 'GET', 'example.com', [], ['HTTPS' => 'on'])->addRedirect('GET', '/old', '/new')->resolve()['destination']);
    }

    /*
     * Fallbacks
     */

    public function testFallback(): void
    {

        $router = $this->router('/missing')->addFallback('GET', 'fallback', ['a' => 'fallback']);

        $this->assertSame([
            'type' => 'fallback',
            'destination' => 'fallback',
            'status' => 404,
            'params' => ['a' => 'fallback', 'b' => 'global']
        ], $router->resolve(['a' => 'global', 'b' => 'global']));

    }

    public function testAnyFallbackTakesPrecedence(): void
    {
        $this->assertSame('any', $this->router('/missing')->addFallback('GET', 'get')->addFallback('ANY', 'any')->resolve()['destination']);
    }

    public function testFallbackForOtherMethodIsNotUsed(): void
    {

        $this->expectException(DispatchException::class);

        $this->router('/missing')->addFallback('POST', 'fallback')->resolve();

    }

    public function testGetFallbacks(): void
    {
        $this->assertSame([
            'ANY' => ['destination' => 'any', 'params' => []],
            'GET' => ['destination' => 'get', 'params' => ['a' => 1]]
        ], $this->router()->addFallback('GET', 'get', ['a' => 1])->addFallback('ANY', 'any')->getFallbacks());
    }

    public function testNoMatchWithoutFallbackThrows(): void
    {

        $this->expectException(DispatchException::class);

        $this->router('/missing')->resolve();

    }

    /*
     * Resolving and parameters
     */

    public function testResolveRoute(): void
    {

        $router = $this->router('/a')->get('/a', 'A', ['a' => 'route']);

        $this->assertSame([
            'type' => 'route',
            'destination' => 'A',
            'status' => 200,
            'params' => ['a' => 'route', 'b' => 'global']
        ], $router->resolve(['a' => 'global', 'b' => 'global']));

        $this->assertSame(['a' => 'route', 'b' => 'global'], $router->getResolvedParameters());

    }

    /*
     * Named routes
     */

    public function testGetNamedRoute(): void
    {

        $router = $this->router()->get('/users/{num:userId}', 'A', [], 'user')->addNamedRoute('/about', 'about');

        $this->assertSame('http://example.com/users/7', $router->getNamedRoute('user', '', ['userId' => 7]));
        $this->assertSame('http://example.com/users/{num:userId}', $router->getNamedRoute('user'));
        $this->assertSame('http://example.com/about', $router->getNamedRoute('about'));
        $this->assertSame('default', $router->getNamedRoute('missing', 'default'));

    }

    public function testNamedRouteUsesResolvedParameters(): void
    {

        $router = $this->router('/users/42')->get('/users/{num:userId}', 'A', [], 'user');
        $router->resolve();

        $this->assertSame('http://example.com/users/42', $router->getNamedRoute('user'));
        $this->assertSame('http://example.com/users/7', $router->getNamedRoute('user', '', ['userId' => 7]));

    }

    public function testNamedRouteWildcardNamesAreCaseSensitive(): void
    {
        $this->assertSame('http://example.com/users/{num:userId}', $this->router()->get('/users/{num:userId}', 'A', [], 'user')->getNamedRoute('user', '', ['userid' => 7]));
    }

    public function testNamedRouteUsesCanonicalHost(): void
    {
        $this->assertSame('http://example.com/a', $this->router('/a', 'GET', '127.0.0.1')->addHostAlias('127.0.0.1')->get('/a', 'A', [], 'a')->getNamedRoute('a'));
    }

    public function testNamedRouteUsesRequestProtocol(): void
    {
        $this->assertSame('https://example.com/a', $this->router('/', 'GET', 'example.com', [], ['HTTPS' => 'on'])->get('/a', 'A', [], 'a')->getNamedRoute('a'));
    }

    public function testGetNamedRoutes(): void
    {

        $router = $this->router()->get('/b/{*:id}', 'B', [], 'b')->get('/a', 'A', [], 'a');

        $this->assertSame([
            'a' => 'http://example.com/a',
            'b' => 'http://example.com/b/1'
        ], $router->getNamedRoutes(['id' => '1']));

    }

    public function testDuplicateRouteNameThrows(): void
    {

        $this->expectException(RouteDefinitionException::class);

        $this->router()->get('/a', 'A', [], 'name')->get('/b', 'B', [], 'name');

    }

    public function testDuplicateNamedRouteNameThrows(): void
    {

        $this->expectException(RouteDefinitionException::class);

        $this->router()->get('/a', 'A', [], 'name')->addNamedRoute('/b', 'name');

    }

    public function testRouteNameCanBeUsedForMultipleMethods(): void
    {

        $router = $this->router()->get('/a', 'A', [], 'name')->post('/a', 'A', [], 'name');

        $this->assertSame('http://example.com/a', $router->getNamedRoute('name'));

    }

    public function testOverwrittenRouteNameCanBeReused(): void
    {

        $router = $this->router()->get('/a', 'A', [], 'name')->get('/a', 'A')->get('/b', 'B', [], 'name');

        $this->assertSame('http://example.com/b', $router->getNamedRoute('name'));

    }

    /*
     * Dispatching
     */

    public function testDispatchRoute(): void
    {

        $router = $this->router('/users/42')->get('/users/{num:id}', $this->echoParams(), ['a' => 'route']);

        $this->assertSame(['a' => 'route', 'b' => 'global', 'id' => '42'], $router->dispatch(['a' => 'global', 'b' => 'global']));

    }

    public function testDispatchFallback(): void
    {

        $router = $this->router('/missing')->addFallback('ANY', $this->echoParams(), ['a' => 'fallback']);

        $this->assertSame(['a' => 'fallback'], $router->dispatch(['a' => 'global']));

    }

    public function testDispatchRedirectReturnsTrue(): void
    {

        $emitter = new RecordingEmitter();
        $router = $this->router('/old', response: new Response($emitter))->addRedirect('GET', '/old', '/new', 301);

        $this->assertTrue($router->dispatch());
        $this->assertSame(301, $emitter->status);
        $this->assertSame(['Location: http://example.com/new'], $emitter->headers);

    }

    public function testDispatchFallbackSetsResponseStatus(): void
    {

        $response = new Response(new RecordingEmitter());

        $this->router('/missing', response: $response)->addFallback('ANY', $this->echoParams())->dispatch();

        $this->assertSame(404, $response->getStatusCode());

    }

    public function testDispatchToFallbackSetsResponseStatus(): void
    {

        $response = new Response(new RecordingEmitter());

        $this->router('/a', response: $response)->get('/a', 'A')->addFallback('ANY', $this->echoParams())->dispatchToFallback();

        $this->assertSame(404, $response->getStatusCode());

    }

    public function testDispatchToFallback(): void
    {

        $router = $this->router('/a')->addFallback('GET', $this->echoParams(), ['a' => 'fallback']);

        $this->assertSame(['a' => 'fallback', 'b' => 'given'], $router->dispatchToFallback(['a' => 'given', 'b' => 'given']));
        $this->assertSame(['a' => 'fallback', 'b' => 'given'], $router->getResolvedParameters());

    }

    public function testDispatchToFallbackWithoutFallbackThrows(): void
    {

        $this->expectException(DispatchException::class);

        $this->router()->dispatchToFallback();

    }

    public function testDispatchToCallables(): void
    {

        $router = $this->router();

        $this->assertSame(['a' => 1], $router->dispatchTo($this->echoParams(), ['a' => 1]));
        $this->assertSame(['show' => ['a' => 1]], $router->dispatchTo([new TestController(), 'show'], ['a' => 1]));
        $this->assertSame('static', $router->dispatchTo(TestController::staticMethod(...)));

    }

    public function testStringIsNeverCalled(): void
    {

        $this->expectException(DispatchException::class);

        $this->router()->dispatchTo('strtoupper');

    }

    public function testInvalidDestinationThrows(): void
    {

        foreach ([[new TestController(), 'missing', 'extra'], 123, null] as $destination) {

            try {
                $this->router()->dispatchTo($destination);
                $this->fail('Expected exception');
            } catch (DispatchException) {
                $this->addToAssertionCount(1);
            }

        }

    }

    public function testDispatchToNamedRoute(): void
    {

        $router = $this->router()->get('/a', $this->echoParams(), ['a' => 'named'], 'a');

        $this->assertSame(['a' => 'named'], $router->dispatchTo('a', ['a' => 'given']));
        $this->assertSame(['a' => 'named'], $router->getResolvedParameters());

    }

    public function testDispatchToNamedRouteWithoutDestinationThrows(): void
    {

        $this->expectException(DispatchException::class);
        $this->expectExceptionMessage('named route has no destination (about)');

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

        $GLOBALS['route_it_test_file_included'] = false;

        $router = $this->router('/', 'GET', 'example.com', ['files_root_path' => __DIR__ . '/files/']);

        $this->assertTrue($router->dispatchTo('@page.php', ['a' => 1]));
        $this->assertTrue($GLOBALS['route_it_test_file_included']);
        $this->assertSame(['a' => 1], $router->getResolvedParameters());

    }

    public function testMissingFileThrowsWithoutAbsolutePath(): void
    {

        $this->expectException(DispatchException::class);
        $this->expectExceptionMessage('Unable to dispatch: file does not exist (@missing.php)');

        $this->router('/', 'GET', 'example.com', ['files_root_path' => __DIR__ . '/files'])->dispatchTo('@missing.php');

    }

    public function testDispatchToClassMethod(): void
    {

        $this->assertSame(['show' => ['a' => 1]], $this->router()->dispatchTo(TestController::class . ':show', ['a' => 1]));
        $this->assertSame('static', $this->router()->dispatchTo(TestController::class . ':staticMethod'));

    }

    public function testDispatchToClassMethodWithNamespace(): void
    {

        $router = $this->router('/', 'GET', 'example.com', ['class_namespace' => 'Bayfront\RouteIt\Tests\Fixtures']);

        $this->assertSame(['show' => []], $router->dispatchTo('TestController:show'));
        $this->assertSame(['show' => []], $router->dispatchTo(TestController::class . ':show'));

    }

    public function testDispatchToClassMethodRestrictions(): void
    {

        $destinations = [
            TestController::class . ':hidden', // Private
            TestController::class . ':__call', // Magic
            TestController::class . ':missing', // Does not exist
            RequiresArguments::class . ':show', // Requires constructor arguments
            'Missing\Controller:show', // Class does not exist
            '../Invalid:show' // Invalid class name
        ];

        foreach ($destinations as $destination) {

            try {
                $this->router()->dispatchTo($destination);
                $this->fail('Expected exception for ' . $destination);
            } catch (DispatchException) {
                $this->addToAssertionCount(1);
            }

        }

    }

    /*
     * Redirecting
     */

    public function testRedirectSendsStatusAndLocation(): void
    {

        $emitter = new RecordingEmitter();

        $this->router(response: new Response($emitter))->redirect('https://elsewhere.com', 307);

        $this->assertSame(307, $emitter->status);
        $this->assertSame(['Location: https://elsewhere.com'], $emitter->headers);
        $this->assertSame('', $emitter->body);

    }

    public function testRedirectKeepsHeadersSetOnResponse(): void
    {

        $emitter = new RecordingEmitter();
        $response = (new Response($emitter))->setHeaders(['Set-Cookie' => 'session=abc'])->setBody('Ignored');

        $this->router(response: $response)->redirect('https://elsewhere.com');

        $this->assertSame(302, $emitter->status);
        $this->assertSame(['Set-Cookie: session=abc', 'Location: https://elsewhere.com'], $emitter->headers);
        $this->assertSame('', $emitter->body);

    }

    public function testRedirectWithInvalidStatusThrows(): void
    {

        foreach ([200, 300, 304, 305, 306, 400] as $status) {

            try {
                $this->router()->redirect('https://elsewhere.com', $status);
                $this->fail('Expected DispatchException for status ' . $status);
            } catch (DispatchException $e) {
                $this->assertSame('Unable to redirect: invalid status code (' . $status . ')', $e->getMessage());
            }

        }

    }

    public function testAddRedirectWithInvalidStatusThrows(): void
    {

        $this->expectException(RouteDefinitionException::class);
        $this->expectExceptionMessage('Unable to add redirect: invalid status code (304)');

        $this->router()->addRedirect('GET', '/old', '/new', 304);

    }

    public function testRedirectToSelfThrows(): void
    {

        $this->expectException(DispatchException::class);

        $this->router('/a')->redirect('http://example.com/a');

    }

    public function testRedirectWithInvalidHeaderValueThrows(): void
    {

        $this->expectException(DispatchException::class);
        $this->expectExceptionMessage('Unable to redirect: invalid header');

        $this->router()->redirect("https://elsewhere.com\r\nSet-Cookie: injected=1");

    }

    public function testRedirectWhenResponseAlreadySentThrows(): void
    {

        $router = $this->router();
        $router->redirect('https://elsewhere.com');

        try {
            $router->redirect('https://elsewhere.com/again');
            $this->fail('Expected DispatchException');
        } catch (DispatchException $e) {
            $this->assertSame('Unable to redirect: response already sent', $e->getMessage());
            $this->assertInstanceOf(ResponseSentException::class, $e->getPrevious());
        }

    }

    public function testRedirectWhenHeadersAlreadySentThrows(): void
    {

        $router = $this->router(response: new Response(new RecordingEmitter('index.php:1')));

        try {
            $router->redirect('https://elsewhere.com');
            $this->fail('Expected DispatchException');
        } catch (DispatchException $e) {
            $this->assertSame('Unable to redirect: response already sent', $e->getMessage());
            $this->assertInstanceOf(HeadersSentException::class, $e->getPrevious());
        }

    }

    /*
     * Exceptions
     */

    public function testAllExceptionsExtendRouteItException(): void
    {

        $cases = [
            'invalid method' => fn() => $this->router()->get('/a', 'A')->addRoute('INVALID', '/a', 'A'),
            'duplicate name' => fn() => $this->router()->get('/a', 'A', [], 'name')->get('/b', 'B', [], 'name'),
            'no match' => fn() => $this->router('/missing')->resolve(),
            'invalid destination' => fn() => $this->router()->dispatchTo(123),
            'invalid redirect' => fn() => $this->router()->redirect('https://elsewhere.com', 200)
        ];

        foreach ($cases as $label => $case) {

            try {
                $case();
                $this->fail('Expected exception for ' . $label);
            } catch (RouteItException) {
                $this->addToAssertionCount(1);
            }

        }

    }

    public function testExceptionHierarchy(): void
    {

        $this->assertInstanceOf(RouteItException::class, new RouteDefinitionException());
        $this->assertInstanceOf(RouteItException::class, new DispatchException());

    }

}
