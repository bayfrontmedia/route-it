<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

namespace Bayfront\RouteIt;

use Bayfront\HttpRequest\Request;
use Bayfront\HttpResponse\Exceptions\HeadersSentException;
use Bayfront\HttpResponse\Exceptions\InvalidHeaderException;
use Bayfront\HttpResponse\Exceptions\InvalidStatusCodeException;
use Bayfront\HttpResponse\Exceptions\ResponseSentException;
use Bayfront\HttpResponse\Response;
use ReflectionClass;

/**
 * @phpstan-type RouteEntry array{destination?: mixed, params?: array<mixed>, name?: string, status?: int, internal?: bool}
 * @phpstan-type CompiledRoute array{raw?: list<string>, count: int, flexible: bool, first: string|null, segments: list<array{int, string}>|null}
 */
class Router
{

    /**
     * HTTP status codes which can be used with a redirect.
     */
    public const array REDIRECT_STATUS_CODES = [301, 302, 303, 307, 308];

    protected Request $request;
    protected Response $response;

    /**
     * @var array{class_namespace: string, files_root_path: string}
     */
    protected array $options;

    /**
     * Router constructor
     *
     * @param Request $request
     * @param Response $response
     * @param array{class_namespace?: string, files_root_path?: string} $options
     */
    public function __construct(Request $request, Response $response, array $options)
    {

        $this->request = $request;
        $this->response = $response;

        // Unknown options are ignored

        $this->options = [
            'class_namespace' => $options['class_namespace'] ?? '',
            'files_root_path' => $this->sanitizePath($options['files_root_path'] ?? '')
        ];

    }

    const string METHOD_ANY = 'ANY';

    protected string $host = '';

    /**
     * Host aliases: [alias => host].
     *
     * @var array<string, string>
     */
    protected array $host_aliases = [];

    protected string $route_prefix = '';

    /**
     * Routes: [method => [host => [path => route]]].
     *
     * @var array<string, array<string, array<string, array{destination?: mixed, params?: array<mixed>, name?: string}>>>
     */
    protected array $routes = [];

    /**
     * Redirects: [method => [host => [path => redirect]]].
     *
     * @var array<string, array<string, array<string, array{destination: string, status: int, internal?: bool}>>>
     */
    protected array $redirects = [];

    /**
     * Fallbacks: [method => fallback].
     *
     * @var array<string, array{destination: mixed, params: array<mixed>}>
     */
    protected array $fallbacks = [];

    private bool $routes_sorted = true;

    private bool $redirects_sorted = true;

    private bool $fallbacks_sorted = true;

    /**
     * Cached named route index (null when it needs to be rebuilt).
     *
     * @var array<string, array{destination?: mixed, params?: array<mixed>, url: string}>|null
     */
    private ?array $named_index = null;

    /**
     * Protocol used when the named route index was built.
     */
    private string $named_index_protocol = '';

    /**
     * Wildcards existing in each named route URL, by route name: [wildcard => param name].
     *
     * @var array<string, array<string, string>>
     */
    private array $named_wildcards = [];

    /**
     * Location of each route name: [name => [host, path]].
     *
     * @var array<string, array{string, string}>
     */
    private array $route_names = [];

    /**
     * Compiled route paths used for wildcard matching, by route path.
     *
     * @var array<string, CompiledRoute>
     */
    private array $compiled_routes = [];

    /*
     * Compiled segment kinds
     */

    private const int SEG_STATIC = 0;
    private const int SEG_ALPHA = 1;
    private const int SEG_NUM = 2;
    private const int SEG_ALPHANUM = 3;
    private const int SEG_ANY = 4; // *
    private const int SEG_CATCH_ALL = 5; // **
    private const int SEG_OPTIONAL = 6; // ?
    private const int SEG_UUID = 7;

    /**
     * Valid request methods, including "ANY", as keys.
     */
    private const array VALID_METHODS = [
        self::METHOD_ANY => true,
        Request::METHOD_CONNECT => true,
        Request::METHOD_DELETE => true,
        Request::METHOD_GET => true,
        Request::METHOD_HEAD => true,
        Request::METHOD_OPTIONS => true,
        Request::METHOD_PATCH => true,
        Request::METHOD_POST => true,
        Request::METHOD_PUT => true,
        Request::METHOD_TRACE => true
    ];

    /**
     * Invalidates caches which depend on the defined routes.
     *
     * @return void
     */
    protected function routesChanged(): void
    {
        $this->routes_sorted = false;
        $this->named_index = null;
    }

    /**
     * Returns the protocol of the current request.
     *
     * @return string
     */
    protected function getProtocol(): string
    {
        return $this->request->isHttps() ? 'https://' : 'http://';
    }

    /**
     * Ensures consistent path syntax
     *
     * Returned paths will always start with and never end with a forward slash.
     * Paths are case-sensitive, so their case is not changed.
     *
     * @param string $path
     * @return string
     */
    protected function sanitizePath(string $path): string
    {

        if ($path === '/' || $path === '') {
            return '';
        }

        return '/' . trim($path, '/');

    }

    /**
     * Returns a valid request method in uppercase, including "ANY".
     *
     * @param string $method
     * @return string
     * @throws RouteDefinitionException
     */
    protected function validateMethod(string $method): string
    {

        if (isset(self::VALID_METHODS[$method])) { // Already valid and uppercase
            return $method;
        }

        $method = strtoupper($method);

        if (isset(self::VALID_METHODS[$method])) {
            return $method;
        }

        throw new RouteDefinitionException('Invalid request method: ' . $method);

    }

    /**
     * Returns valid request method(s) in uppercase, including "ANY".
     *
     * All methods are validated before any are returned, so nothing is added if one is invalid.
     *
     * @param array<string>|string $methods
     * @return list<string>
     * @throws RouteDefinitionException
     */
    private function validateMethods(array|string $methods): array
    {

        if (is_string($methods)) {
            return [$this->validateMethod($methods)];
        }

        $valid_methods = [];

        foreach ($methods as $method) {
            $valid_methods[] = $this->validateMethod($method);
        }

        return $valid_methods;

    }

    /**
     * Registers the location of a route name, ensuring each name is only used by one path.
     *
     * The same name may be used by the same host and path for multiple request methods.
     *
     * @param string $name
     * @param string $host
     * @param string $path
     * @return void
     * @throws RouteDefinitionException
     */
    private function registerRouteName(string $name, string $host, string $path): void
    {

        if (isset($this->route_names[$name])) {

            [$existing_host, $existing_path] = $this->route_names[$name];

            if (($existing_host !== $host || $existing_path !== $path) && $this->routeNameExistsAt($name, $existing_host, $existing_path)) {
                throw new RouteDefinitionException('Route name already exists: ' . $name);
            }

        }

        $this->route_names[$name] = [$host, $path];

    }

    /**
     * Does a route name still exist at a given host and path (it may have been overwritten).
     *
     * @param string $name
     * @param string $host
     * @param string $path
     * @return bool
     */
    private function routeNameExistsAt(string $name, string $host, string $path): bool
    {

        foreach ($this->routes as $hosts) {

            if (($hosts[$host][$path]['name'] ?? null) === $name) {
                return true;
            }

        }

        return false;

    }

    /**
     * Sets the hostname for defined routes.
     *
     * @param string $host
     * @return self
     */
    public function setHost(string $host): self
    {
        $this->host = strtolower(trim($host, '/'));
        return $this;
    }

    /**
     * Retrieves the hostname for defined routes.
     *
     * @return string
     */
    public function getHost(): string
    {
        return $this->host;
    }

    /**
     * Adds host alias(es) for a host, allowing requests to the alias to match the routes
     * and redirects defined for the host.
     *
     * This is useful when the same routes need to be reachable from an internal hostname,
     * such as `127.0.0.1`.
     *
     * - Aliases must match the request host exactly, including the port, if used
     * (e.g. `127.0.0.1:8080`)
     * - Routes and redirects defined for the alias itself take precedence over those
     * of the aliased host
     * - Internal redirects matched using an alias will redirect to the alias
     * - Named routes always use the aliased host
     *
     * **NOTE:** The request host is sent by the client, so host aliases
     * should not be used to restrict access to routes.
     *
     * @param array<string>|string $aliases Alias(es), e.g. "127.0.0.1" or "127.0.0.1:8080"
     * @param string|null $host Host to alias, defaults to the current host
     * @return self
     */
    public function addHostAlias(array|string $aliases, ?string $host = null): self
    {

        $host = null === $host ? $this->getHost() : strtolower(trim($host, '/'));

        foreach ((array)$aliases as $alias) {

            $alias = strtolower(trim($alias, '/'));

            if ($alias !== '' && $alias !== $host) {
                $this->host_aliases[$alias] = $host;
            }

        }

        return $this;

    }

    /**
     * Returns array of defined host aliases: [alias => host].
     *
     * @return array<string, string>
     */
    public function getHostAliases(): array
    {
        return $this->host_aliases;
    }

    /**
     * Sets the route prefix for defined routes.
     *
     * @param string $prefix
     * @return self
     */
    public function setRoutePrefix(string $prefix): self
    {

        if ($prefix === '/') {
            $this->route_prefix = '';
        } else {
            $this->route_prefix = $this->sanitizePath($prefix);
        }

        return $this;

    }

    /**
     * Retrieves the route prefix for defined routes.
     *
     * @return string
     */
    public function getRoutePrefix(): string
    {
        return $this->route_prefix;
    }

    /**
     * Adds a fallback destination for given request method(s) when no route can be found.
     *
     * A 404 HTTP status code is set when dispatching to the fallback.
     *
     * @param array<string>|string $methods Request method(s) for which this fallback is valid, or "ANY"
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @return self
     * @throws RouteDefinitionException
     */
    public function addFallback(array|string $methods, mixed $destination, array $params = []): self
    {

        foreach ($this->validateMethods($methods) as $method) {

            $this->fallbacks[$method] = [
                'destination' => $destination,
                'params' => $params
            ];

            $this->fallbacks_sorted = false;

        }

        return $this;

    }

    /**
     * Returns array of defined fallbacks: [method => fallback].
     *
     * @return array<string, array{destination: mixed, params: array<mixed>}>
     */
    public function getFallbacks(): array
    {

        if (!$this->fallbacks_sorted) {
            ksort($this->fallbacks);
            $this->fallbacks_sorted = true;
        }

        return $this->fallbacks;

    }

    /**
     * Adds a redirect. Wildcards can be used in the path.
     *
     * @param array<string>|string $methods Request method(s) for which this redirect is valid, or "ANY"
     * @param string $path Request path
     * @param string $destination Can be an internal path or fully qualified URL
     * @param int $status HTTP status code used with the redirect: 301, 302, 303, 307 or 308
     * @return self
     * @throws RouteDefinitionException
     */
    public function addRedirect(array|string $methods, string $path, string $destination, int $status = 302): self
    {

        if (!in_array($status, self::REDIRECT_STATUS_CODES, true)) {
            throw new RouteDefinitionException('Unable to add redirect: invalid status code (' . $status . ')');
        }

        $redirect = [
            'destination' => $destination,
            'status' => $status
        ];

        if (!filter_var($destination, FILTER_VALIDATE_URL)) { // If an internal redirect
            $redirect['destination'] = $this->getProtocol() . $this->getHost() . $this->getRoutePrefix() . $this->sanitizePath($destination);
            $redirect['internal'] = true;
        }

        $full_path = $this->getRoutePrefix() . $this->sanitizePath($path);

        foreach ($this->validateMethods($methods) as $method) {

            $this->redirects[$method][$this->getHost()][$full_path] = $redirect;

            $this->redirects_sorted = false;

        }

        return $this;

    }

    /**
     * Returns array of defined redirects: [method => [host => [path => redirect]]].
     *
     * @return array<string, array<string, array<string, array{destination: string, status: int, internal?: bool}>>>
     */
    public function getRedirects(): array
    {

        if (!$this->redirects_sorted) {
            ksort($this->redirects);
            $this->redirects_sorted = true;
        }

        return $this->redirects;

    }

    /**
     * Adds a defined route. Wildcards can be used in the path.
     *
     * Destinations can be a callable, a named route, a file, or a public class method (see dispatchTo).
     * Each route can have its own predefined parameter(s), and parameters can also be defined dynamically by a
     * "wildcard".
     *
     * Route names must be unique. A RouteDefinitionException is thrown if a name is already used by a
     * different host and path.
     *
     * @param array<string>|string $methods Request method(s) for which this route is valid, or "ANY"
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function addRoute(array|string $methods, string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {

        $route = [
            'destination' => $destination,
            'params' => $params
        ];

        if (NULL !== $name) {
            $route['name'] = $name;
        }

        $full_path = $this->getRoutePrefix() . $this->sanitizePath($path);

        // Validate all methods before adding any

        $valid_methods = $this->validateMethods($methods);

        if (NULL !== $name) {
            $this->registerRouteName($name, $this->getHost(), $full_path);
        }

        foreach ($valid_methods as $method) {
            $this->routes[$method][$this->getHost()][$full_path] = $route;
        }

        if ($this->routes_sorted || null !== $this->named_index) { // Only invalidate when something is cached
            $this->routesChanged();
        }

        return $this;

    }

    /**
     * Adds route for the ANY request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function any(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute(self::METHOD_ANY, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the CONNECT request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function connect(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_CONNECT, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the DELETE request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function delete(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_DELETE, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the GET request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function get(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_GET, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the HEAD request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function head(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_HEAD, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the OPTIONS request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function options(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_OPTIONS, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the PATCH request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function patch(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_PATCH, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the POST request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function post(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_POST, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the PUT request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function put(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_PUT, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the TRACE request method.
     *
     * @param string $path Request path
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @param string|null $name An optional name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function trace(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_TRACE, $path, $destination, $params, $name);
    }

    /**
     * Returns array of defined routes: [method => [host => [path => route]]].
     *
     * Named routes added using addNamedRoute exist under the "named_routes" key.
     *
     * @return array<string, array<string, array<string, array{destination?: mixed, params?: array<mixed>, name?: string}>>>
     */
    public function getRoutes(): array
    {

        if (!$this->routes_sorted) {
            ksort($this->routes);
            $this->routes_sorted = true;
        }

        return $this->routes;

    }

    /**
     * Adds a specific path as a named route.
     *
     * This is helpful when wanting to reference a URL that is not defined as a route.
     *
     * Named routes are added onto the $this->routes array using the key "named_routes"
     * Because this key does not match any valid request method, these values will always
     * be ignored when getting normal routes.
     *
     * Route names must be unique. A RouteDefinitionException is thrown if a name is already used by a
     * different host and path.
     *
     * @param string $path Request path
     * @param string $name Name to assign to this route
     * @return self
     * @throws RouteDefinitionException
     */
    public function addNamedRoute(string $path, string $name): self
    {

        $full_path = $this->getRoutePrefix() . $this->sanitizePath($path);

        $this->registerRouteName($name, $this->getHost(), $full_path);

        $this->routes['named_routes'][$this->getHost()][$full_path]['name'] = $name;
        $this->routesChanged();
        return $this;

    }

    /**
     * Returns array of all route data for routes with a name: [name => route].
     *
     * @return array<string, array{destination?: mixed, params?: array<mixed>, url: string}>
     */
    protected function getAllNamedRoutes(): array
    {

        $protocol = $this->getProtocol();

        /*
         * The protocol is part of each URL, so the index is rebuilt if it changes
         * (e.g. long-running processes serving both HTTP and HTTPS requests).
         */

        if (null !== $this->named_index && $this->named_index_protocol === $protocol) {
            return $this->named_index;
        }

        $names = [];

        foreach ($this->getRoutes() as $methods) {

            foreach ($methods as $host => $paths) {

                foreach ($paths as $path => $info) {

                    if (isset($info['name'])) { // If route has a name

                        $name = $info['name']; // Make "name" the key, and remove from array
                        unset($info['name']);

                        $info['url'] = $protocol . $host . $path; // Determine the URL

                        $names[$name] = $info;

                    }

                }

            }

        }

        ksort($names);

        // Index wildcards existing in each named route URL

        $named_wildcards = [];

        foreach ($names as $name => $route) {

            if (!str_contains($route['url'], '{')) {
                continue;
            }

            preg_match_all("/{[^}]*}/", $route['url'], $wildcards);

            foreach ($wildcards[0] as $wildcard) {

                $exp = explode(':', $wildcard, 2);

                if (isset($exp[1])) {

                    $param = rtrim($exp[1], '}');

                    $named_wildcards[$name][$wildcard] = $param;

                }

            }

        }

        $this->named_index = $names;
        $this->named_index_protocol = $protocol;
        $this->named_wildcards = $named_wildcards;

        return $names;

    }

    /**
     * Returns the URL of a named route existing in the named route index,
     * replacing wildcards with matching parameters.
     *
     * Only scalar parameter values are used.
     *
     * @param string $name
     * @param string $url
     * @param array<mixed> $params
     * @return string
     */
    private function replaceNamedWildcards(string $name, string $url, array $params): string
    {

        if (!isset($this->named_wildcards[$name])) {
            return $url;
        }

        foreach ($this->named_wildcards[$name] as $wildcard => $param) {

            $value = $params[$param] ?? null;

            if (is_scalar($value)) {
                $url = str_replace($wildcard, (string)$value, $url);
            }

        }

        return $url;

    }

    /**
     * Returns array of named routes: [name => URL].
     *
     * Automatically replaces wildcards with resolved parameters.
     *
     * @param array<mixed> $params Additional parameters used to replace wildcards in the named route
     * @return array<string, string>
     */
    public function getNamedRoutes(array $params = []): array
    {

        $named_routes = $this->getAllNamedRoutes();

        $params = array_merge($this->getResolvedParameters(), $params);

        $return = [];

        foreach ($named_routes as $name => $route) {

            /*
             * Replace any wildcards existing in the named route
             * with matching resolved parameter, if existing.
             */

            $return[$name] = $this->replaceNamedWildcards($name, $route['url'], $params);

        }

        return $return;

    }

    /**
     * Returns URL of a named route.
     *
     * Automatically replaces wildcards with resolved parameters.
     * Parameters given in $params overwrite resolved parameters of the same key, and only scalar values are used.
     *
     * @param string $name
     * @param string $default Default value to return if named route does not exist
     * @param array<mixed> $params Additional parameters used to replace wildcards in the named route
     * @return string
     */
    public function getNamedRoute(string $name, string $default = '', array $params = []): string
    {

        $named_routes = $this->getAllNamedRoutes();

        if (!isset($named_routes[$name])) {
            return $default;
        }

        return $this->replaceNamedWildcards($name, $named_routes[$name]['url'], array_merge($this->getResolvedParameters(), $params));

    }

    /**
     * Resolves the incoming HTTP request by searching for a matching redirect, route, or fallback.
     * Destination-specific parameters will overwrite global parameters of the same key.
     *
     * The returned array consists of the following keys:
     *
     * - type
     * - destination
     * - status (HTTP status code)
     * - params (array, empty for redirects)
     *
     * The destination will vary based on type:
     *
     * - redirect: URL
     * - route: Defined destination
     * - fallback: Defined destination
     *
     * A DispatchException will be thrown if no redirect, route or fallback matches the request.
     *
     * @param array<mixed> $params Global parameters to pass to all destinations
     * @return array{type: 'redirect', destination: string, status: int, params: array{}}|array{type: 'route'|'fallback', destination: mixed, status: int, params: array<mixed>}
     * @throws DispatchException
     */
    public function resolve(array $params = []): array
    {

        $this_request = $this->request->getRequestParts();

        // -------------------- Check redirects --------------------

        $redirect = $this->getMatchingRoute($this->getRedirects(), $this_request);

        $redirect_destination = $redirect['destination'] ?? null;

        if (is_string($redirect_destination)) {

            if (isset($redirect['internal'])) {
                $redirect_destination = $this->getAliasedDestination($redirect_destination, $this_request[Request::PART_PROTOCOL], $this_request[Request::PART_HOST]);
            }

            // If not redirecting to self

            if ($this_request[Request::PART_PROTOCOL] . $this_request[Request::PART_HOST] . $this_request[Request::PART_PATH] !== $redirect_destination) {

                $query = '';

                if ($this_request[Request::PART_QUERY_STRING] !== '') {
                    $query = '?' . $this_request[Request::PART_QUERY_STRING];
                }

                return [
                    'type' => 'redirect',
                    'destination' => $redirect_destination . $query,
                    'status' => $redirect['status'] ?? 302,
                    'params' => []
                ];

            }

        }

        // -------------------- Check routes --------------------

        $route = $this->getMatchingRoute($this->getRoutes(), $this_request);

        if (!empty($route)) { // A valid route was found

            $this->resolved_params = array_merge($params, $route['params'] ?? []); // Destination parameters overwrite global parameters

            return [
                'type' => 'route',
                'destination' => $route['destination'] ?? null,
                'status' => 200,
                'params' => $this->resolved_params
            ];

        }

        // -------------------- Fallback --------------------

        $fallback = $this->getFallback($this_request[Request::PART_METHOD]);

        if (null === $fallback) {
            throw new DispatchException('Unable to dispatch: invalid destination');
        }

        $this->resolved_params = array_merge($params, $fallback['params']); // Destination parameters overwrite global parameters

        return [
            'type' => 'fallback',
            'destination' => $fallback['destination'],
            'status' => 404,
            'params' => $this->resolved_params
        ];

    }

    /**
     * Resolves and dispatches the incoming HTTP request.
     *
     * Destination-specific parameters will overwrite global parameters of the same key.
     * If the request resolves to a redirect, the redirect response is sent and true is returned.
     * Script execution is not stopped, so return early when true is returned if nothing else should run.
     *
     * @param array<mixed> $params Global parameters to pass to all destinations
     * @return mixed
     * @throws DispatchException
     */
    public function dispatch(array $params = []): mixed
    {

        $resolve = $this->resolve($params);

        if ($resolve['type'] === 'redirect') { // Parameters are irrelevant
            $this->redirect($resolve['destination'], $resolve['status']);
            return true;
        }

        if ($resolve['type'] === 'fallback') { // Status is irrelevant for routes
            $this->setFallbackStatus($resolve['status']);
        }

        return $this->dispatchTo($resolve['destination'], $resolve['params']);

    }

    /**
     * Dispatches to a specific destination.
     *
     * Destinations can be:
     *
     * - A callable which is not a string (Closure, first-class callable, [object, 'method'] array, or invokable object)
     * - A named route
     * - A file, prefixed with "@", relative to the "files_root_path" option
     * - A public method of a class, as "Class:method"
     *
     * Strings are never treated as callables, so a named route can never be mistaken for a function.
     *
     * @param mixed $destination
     * @param array<mixed> $params Parameters to pass to the destination
     * @return mixed
     * @throws DispatchException
     */
    public function dispatchTo(mixed $destination, array $params = []): mixed
    {
        return $this->dispatchToDestination($destination, $params, []);
    }

    /**
     * Dispatches to a specific destination, tracking named routes already followed to prevent loops.
     *
     * @param mixed $destination
     * @param array<mixed> $params
     * @param array<string, true> $followed_names Named routes already followed, as keys
     * @return mixed
     * @throws DispatchException
     * @noinspection PhpDocMissingThrowsInspection
     */
    private function dispatchToDestination(mixed $destination, array $params, array $followed_names): mixed
    {

        // If callable (strings are never treated as callables)

        if (!is_string($destination) && is_callable($destination)) {

            $this->resolved_params = $params;

            return call_user_func($destination, $params);

        }

        if (!is_string($destination)) {
            throw new DispatchException('Unable to dispatch: invalid destination');
        }

        // If to a named route

        $named_routes = $this->getAllNamedRoutes();

        if (isset($named_routes[$destination])) {

            if (!array_key_exists('destination', $named_routes[$destination])) { // Added using addNamedRoute
                throw new DispatchException('Unable to dispatch: named route has no destination (' . $destination . ')');
            }

            if (isset($followed_names[$destination])) {
                throw new DispatchException('Unable to dispatch: named route loop (' . $destination . ')');
            }

            $followed_names[$destination] = true;

            $this->resolved_params = $named_routes[$destination]['params'] ?? [];

            return $this->dispatchToDestination($named_routes[$destination]['destination'], $this->resolved_params, $followed_names);

        }

        // If to a file

        if (str_starts_with($destination, '@')) {

            $file = $this->options['files_root_path'] . '/' . ltrim($destination, '@');

            if (is_file($file)) {

                $this->resolved_params = $params;

                include($file);

                return true;

            }

            throw new DispatchException('Unable to dispatch: file does not exist (' . $destination . ')');

        }

        // If to a Class:method

        $loc = explode(':', $destination, 2);

        if (isset($loc[1])) { // Dispatch to Class:method

            if ($this->options['class_namespace'] == '' || str_starts_with($loc[0], $this->options['class_namespace'])) {
                $class_name = $loc[0];
            } else {
                $class_name = $this->options['class_namespace'] . '\\' . $loc[0];
            }

            $method = $loc[1];

            /*
             * Only valid class and method names are checked, to avoid passing arbitrary
             * strings to the autoloader.
             *
             * Do not throw an exception if the class does not exist, as the colon may otherwise be a valid part
             * of the destination, and since there are no more possible destinations, an exception is about to be
             * thrown anyway.
             */

            if (preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $class_name)
                && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $method)
                && class_exists($class_name)) {

                $class = new ReflectionClass($class_name);

                if (!$class->isInstantiable()
                    || ($class->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
                    throw new DispatchException('Unable to dispatch: class cannot be instantiated without arguments (' . $class_name . ')');
                }

                if (!$class->hasMethod($method)
                    || !$class->getMethod($method)->isPublic()
                    || str_starts_with($method, '__')) {
                    throw new DispatchException('Unable to dispatch: method is not a public, non-magic method (' . $class_name . ':' . $method . ')');
                }

                /** @noinspection PhpUnhandledExceptionInspection */
                $instance = $class->newInstance();

                $this->resolved_params = $params;

                return $instance->$method($params);

            }

        }

        throw new DispatchException('Unable to dispatch: invalid destination');

    }

    /**
     * If the request host is an alias, replaces the host it is an alias of with the request host
     * in an internal redirect destination, so internal redirects remain on the alias.
     *
     * @param string $destination
     * @param string $protocol Request protocol
     * @param string $request_host
     * @return string
     */
    private function getAliasedDestination(string $destination, string $protocol, string $request_host): string
    {

        $host = $this->host_aliases[strtolower($request_host)] ?? null;

        if (null === $host) {
            return $destination;
        }

        $pos = strpos($destination, '://');

        if (false === $pos) {
            return $destination;
        }

        $rest = substr($destination, $pos + 3);

        if ($rest !== $host && !str_starts_with($rest, $host . '/')) { // Not a destination on the aliased host
            return $destination;
        }

        return $protocol . $request_host . substr($rest, strlen($host));

    }

    /**
     * Returns the first fallback valid for a given request method, or null if none exist.
     *
     * @param string $method
     * @return array{destination: mixed, params: array<mixed>}|null
     */
    private function getFallback(string $method): ?array
    {

        foreach ($this->getFallbacks() as $fallback_method => $fallback) { // Sorted, so "ANY" is first

            if ($fallback_method === self::METHOD_ANY || $fallback_method === $method) {
                return $fallback;
            }

        }

        return null;

    }

    /**
     * Dispatches to fallback for current request method, or throws exception.
     * A 404 HTTP status code is set on the response, and sent natively.
     *
     * Fallback-specific parameters defined using the "addFallback" method will overwrite these parameters of the same
     * key, as with resolve and dispatch.
     *
     * @param array<mixed> $params Parameters to pass to the destination
     * @return mixed
     * @throws DispatchException
     */
    public function dispatchToFallback(array $params = []): mixed
    {

        $fallback = $this->getFallback($this->request->getMethod());

        if (null === $fallback) { // No valid fallbacks exist with this request method

            throw new DispatchException('Unable to dispatch');

        }

        $this->setFallbackStatus(404);

        $fallback['params'] = array_merge($params, $fallback['params']);

        $this->resolved_params = $fallback['params'];

        return $this->dispatchTo($fallback['destination'], $fallback['params']); // Dispatch the first matching fallback

    }

    /**
     * Sets the HTTP status code of a fallback response.
     *
     * The status code is set on the response, and sent natively so destinations which output directly,
     * without sending the response, also use it.
     *
     * @param int $status
     * @return void
     * @throws DispatchException
     */
    private function setFallbackStatus(int $status): void
    {

        try {
            $this->response->setStatusCode($status);
        } catch (InvalidStatusCodeException $e) {
            throw new DispatchException('Unable to dispatch: invalid status code (' . $status . ')', 0, $e);
        }

        http_response_code($status);

    }

    /**
     * Sends a redirect response to a given URL using a given status code.
     *
     * Headers already set on the response, such as cookies, are sent with the redirect. Any body is not sent.
     * Script execution is not stopped after the response is sent.
     *
     * @param string $url Fully qualified URL
     * @param int $status HTTP status code to return: 301, 302, 303, 307 or 308
     * @return void
     * @throws DispatchException
     */
    public function redirect(string $url, int $status = 302): void
    {

        if ($this->request->getUrl(true) === $url) { // If redirecting to self
            throw new DispatchException('Unable to redirect: cannot redirect to self (' . $url . ')');
        }

        if (!in_array($status, self::REDIRECT_STATUS_CODES, true)) {
            throw new DispatchException('Unable to redirect: invalid status code (' . $status . ')');
        }

        try {
            $this->response->redirect($url, $status);
        } catch (InvalidStatusCodeException $e) {
            throw new DispatchException('Unable to redirect: invalid status code (' . $status . ')', 0, $e);
        } catch (InvalidHeaderException $e) {
            throw new DispatchException('Unable to redirect: invalid header (' . $url . ')', 0, $e);
        } catch (HeadersSentException|ResponseSentException $e) {
            throw new DispatchException('Unable to redirect: response already sent', 0, $e);
        }

    }

    /**
     * Searches any route array with the following structure:
     *
     * [
     *     'REQUEST_METHOD' => [
     *         'HOST' => [
     *             'PATH' => [] <-- Returns this array
     *         ]
     *     ]
     * ]
     *
     * Both $this->getRedirects() and $this->getRoutes() arrays are
     * set up like this. An empty array is returned if no match is found.
     *
     * @param array<string, array<string, array<string, RouteEntry>>> $routes
     * @param array{method: string, host: string, path: string} $this_request See Request::getRequestParts
     * @return RouteEntry
     */
    protected function getMatchingRoute(array $routes, array $this_request): array
    {

        $routes = array_intersect_key($routes, [
            self::METHOD_ANY => true,
            $this_request[Request::PART_METHOD] => true
        ]);

        if (empty($routes)) { // No valid destinations exist with this request method
            return [];
        }

        $request_host = strtolower($this_request[Request::PART_HOST]);

        if ($request_host === '') {
            return [];
        }

        /*
         * Request path segments are URL-decoded after splitting, so an encoded slash (%2F)
         * remains part of its segment. Paths are matched case-sensitively (RFC 3986).
         */

        $path = trim($this_request[Request::PART_PATH], '/');

        $request_segments = array_map('rawurldecode', explode('/', $path));

        $request_path = $path === '' ? '' : '/' . implode('/', $request_segments);

        // An exact match is impossible if a decoded segment contains a slash

        $exact_match_possible = $path === '' || count($request_segments) === substr_count($request_path, '/');

        /*
         * Routes defined for the request host take precedence over routes
         * defined for the host it is an alias of.
         */

        $hosts = [$request_host];

        if (isset($this->host_aliases[$request_host])) {
            $hosts[] = $this->host_aliases[$request_host];
        }

        foreach ($hosts as $host) {

            foreach ($routes as $hosts_arr) { // For each array of routes for a given request method

                if (!isset($hosts_arr[$host])) { // No valid destinations exist for this host
                    continue;
                }

                $paths = $hosts_arr[$host];

                // Check for exact match

                if ($exact_match_possible && isset($paths[$request_path])) {
                    return $paths[$request_path];
                }

                // Check for wildcard match

                $matching_route = $this->getWildcardMatch($paths, $request_segments);

                if (!empty($matching_route)) {
                    return $matching_route;
                }

            }

        }

        return [];

    }

    /**
     * Compiles the header of a route path, used to quickly reject routes before compiling their segments.
     *
     * The returned array has the following keys:
     *
     * - raw (array): route segments
     * - count (int): number of segments
     * - flexible (bool): if the last segment contains a "catch-all" or "optional" wildcard
     * - first (string|null): first segment, if it is static
     * - segments (null): compiled segments (see compileRouteSegments)
     *
     * @param string $route
     * @return CompiledRoute
     */
    private function compileRouteHeader(string $route): array
    {

        $route_segments = explode('/', trim($route, '/'));

        $last = end($route_segments);

        return [
            'raw' => $route_segments,
            'count' => count($route_segments),
            'flexible' => str_contains($last, '{**:') || str_contains($last, '{?:'),
            'first' => str_contains($route_segments[0], '{') ? null : $route_segments[0],
            'segments' => null
        ];

    }

    /**
     * Compiles the segments of a route path, returning an array of [kind, value]
     * where value is the literal segment (static) or the parameter name (wildcard).
     *
     * An empty array is returned if the route can never match a wildcard request
     * (it contains no wildcards, or contains an invalid wildcard).
     *
     * @param list<string> $route_segments
     * @return list<array{int, string}>
     */
    private function compileRouteSegments(array $route_segments): array
    {

        $compiled = [];

        $has_wildcard = false;

        foreach ($route_segments as $route_segment) {

            /*
             * Locate the first wildcard in the segment (equivalent to the first match of /{[^}]*}/).
             * Only the first wildcard in a segment is used, and it represents the entire segment.
             */

            $start = strpos($route_segment, '{');

            $end = false === $start ? false : strpos($route_segment, '}', $start);

            if (false === $end) {
                $compiled[] = [self::SEG_STATIC, $route_segment];
                continue;
            }

            $exp_wildcard = explode(':', substr($route_segment, $start, $end - $start + 1), 2);

            if (!isset($exp_wildcard[1])) { // Invalid wildcard syntax
                return [];
            }

            $kind = match (strtolower(ltrim($exp_wildcard[0], '{'))) { // Types are case-insensitive
                'alpha' => self::SEG_ALPHA,
                'num' => self::SEG_NUM,
                'alphanum' => self::SEG_ALPHANUM,
                'uuid' => self::SEG_UUID,
                '*' => self::SEG_ANY,
                '**' => self::SEG_CATCH_ALL,
                '?' => self::SEG_OPTIONAL,
                default => null
            };

            if (null === $kind) {

                /*
                 * An invalid type never matches, unless an optional segment is missing,
                 * which only applies to the "?" type.
                 */

                return [];

            }

            $compiled[] = [$kind, rtrim($exp_wildcard[1], '}')];

            $has_wildcard = true;

        }

        if (!$has_wildcard) { // Routes without wildcards are only matched exactly
            return [];
        }

        return $compiled;

    }

    /**
     * Searches an array of routes (path => route settings) for a wildcard match.
     *
     * Static segments are compared case-sensitively.
     *
     * @param array<string, RouteEntry> $route_arr
     * @param list<string> $request_segments URL-decoded request path segments
     * @return RouteEntry
     */
    private function matchCompiledRoutes(array $route_arr, array $request_segments): array
    {

        $request_count = count($request_segments);

        foreach ($route_arr as $route => $route_settings) { // For each route on array

            $compiled = $this->compiled_routes[$route] ??= $this->compileRouteHeader($route);

            /*
             * If number of segments do not match, and route does not end with
             * a "catch-all" or "optional" wildcard
             */

            if ($compiled['count'] !== $request_count && !$compiled['flexible']) { // Match impossibility
                continue;
            }

            if (null !== $compiled['first'] && $compiled['first'] !== $request_segments[0]) { // First static segment does not match
                continue;
            }

            if (null === $compiled['segments']) { // Compile segments only once the route is a candidate

                $compiled['segments'] = $this->compileRouteSegments($compiled['raw'] ?? []);
                unset($compiled['raw']);

                $this->compiled_routes[$route] = $compiled;

            }

            if (empty($compiled['segments'])) { // Route can never match a wildcard request
                continue;
            }

            $wildcard_params = []; // Matching wildcard values to return

            foreach ($compiled['segments'] as $k => [$kind, $value]) { // For each route segment

                if (!isset($request_segments[$k])) { // Request segment does not exist

                    if ($kind === self::SEG_OPTIONAL) { // Optional segment doesn't exist, but that's okay
                        $wildcard_params[$value] = NULL;
                        continue;
                    }

                    continue 2; // This route does not match - continue to next route

                }

                $segment = $request_segments[$k];

                switch ($kind) {

                    case self::SEG_STATIC:

                        if ($value !== $segment) {
                            continue 3; // This route does not match - continue to next route
                        }

                        break;

                    case self::SEG_ALPHA:

                        if (!ctype_alpha($segment)) {
                            continue 3;
                        }

                        $wildcard_params[$value] = $segment;

                        break;

                    case self::SEG_NUM:

                        if (!ctype_digit($segment)) {
                            continue 3;
                        }

                        $wildcard_params[$value] = $segment;

                        break;

                    case self::SEG_ALPHANUM:

                        if (!ctype_alnum($segment)) {
                            continue 3;
                        }

                        $wildcard_params[$value] = $segment;

                        break;

                    case self::SEG_UUID:

                        // Format only (8-4-4-4-12 hexadecimal characters), any version and case

                        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $segment)) {
                            continue 3;
                        }

                        $wildcard_params[$value] = $segment;

                        break;

                    case self::SEG_ANY:

                        if ($segment === '' || preg_match('/\s/', $segment)) { // Must be non-whitespace
                            continue 3;
                        }

                        $wildcard_params[$value] = $segment;

                        break;

                    case self::SEG_CATCH_ALL: // Return the rest of the request path as a string

                        $wildcard_params[$value] = implode('/', array_slice($request_segments, $k));

                        break;

                    case self::SEG_OPTIONAL:

                        if (isset($request_segments[$k + 1])) { // Must be at the end of the request
                            continue 3;
                        }

                        $wildcard_params[$value] = $segment;

                        break;

                }

            }

            /*
             * Nonexistent optional wildcard will have value of NULL.
             * This needs to be removed in order not to overwrite default parameter values.
             */

            foreach ($wildcard_params as $name => $v) {

                if (NULL === $v) {
                    unset($wildcard_params[$name]);
                }

            }

            if (isset($route_settings['params'])) { // Only exists on routes, not redirects
                $route_settings['params'] = array_merge($route_settings['params'], $wildcard_params); // Wildcards overwrite predefined parameters
            } else {
                $route_settings['params'] = $wildcard_params;
            }

            return $route_settings; // Matching route with wildcard parameters

        }

        return []; // Return empty array if no matches

    }

    /**
     * Compares defined routes with the current request path segments
     * looking for wildcard matches, and adding them as parameters.
     *
     * Wildcard values are URL-decoded and keep their original case.
     *
     * Valid wildcard syntax:
     *
     *      * = Any non-whitespace character in this segment of the request
     *      alpha = Any alphabetic characters in this segment of the request
     *      num = Any numeric characters in this segment of the request
     *      alphanum = Any alphanumeric characters in this segment of the request
     *      uuid = A UUID in this segment of the request (8-4-4-4-12 hexadecimal characters, any version)
     *      ** = Everything else that may exist on the request path (catch-all)
     *      ? = Optionally existing in this segment of the request (can only be used at the last segment)
     *
     * @param array<string, RouteEntry> $route_arr Routes, as path => route settings
     * @param list<string> $request_segments URL-decoded request path segments
     * @return RouteEntry
     */
    protected function getWildcardMatch(array $route_arr, array $request_segments): array
    {
        return $this->matchCompiledRoutes($route_arr, $request_segments);
    }

    /**
     * @var array<mixed>
     */
    private array $resolved_params = [];

    /**
     * Get array of all parameters present for the current route once resolved/dispatched.
     *
     * @return array<mixed>
     */
    public function getResolvedParameters(): array
    {
        return $this->resolved_params;
    }

}