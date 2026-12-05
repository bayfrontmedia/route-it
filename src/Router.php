<?php

namespace Bayfront\RouteIt;

use Bayfront\ArrayHelpers\Arr;
use Bayfront\HttpRequest\Request;
use Bayfront\HttpResponse\InvalidStatusCodeException;
use Bayfront\HttpResponse\Response;

class Router
{

    protected Request $request;
    protected Response $response;

    protected array $options;

    /**
     * Router constructor
     *
     * @param Request $request
     * @param array $options
     */

    public function __construct(Request $request, array $options)
    {

        $this->request = $request;
        $this->response = new Response();

        $default_options = [
            'automapping_enabled' => false,
            'automapping_namespace' => '',
            'automapping_route_prefix' => '',
            'class_namespace' => '',
            'files_root_path' => '',
            'force_lowercase_url' => false
        ];

        // Overwrite default option values when defined

        $this->options = Arr::only(array_merge($default_options, $options), [
            'automapping_enabled',
            'automapping_namespace',
            'automapping_route_prefix',
            'class_namespace',
            'files_root_path',
            'force_lowercase_url']);

        // Sanitize paths

        $this->options['automapping_route_prefix'] = $this->_sanitizePath($this->options['automapping_route_prefix']);

        $this->options['files_root_path'] = $this->_sanitizePath($this->options['files_root_path'], false);

    }

    const METHOD_ANY = 'ANY';

    protected string $host = '';

    /**
     * Host aliases: [alias => host].
     */
    protected array $host_aliases = [];

    protected string $route_prefix = '';

    protected array $routes = [];

    protected array $redirects = [];

    protected array $fallbacks = [];

    private bool $routes_sorted = true;

    private bool $redirects_sorted = true;

    private bool $fallbacks_sorted = true;

    /**
     * Cached named route index (null when it needs to be rebuilt).
     */
    private ?array $named_index = null;

    /**
     * Protocol used when the named route index was built.
     */
    private string $named_index_protocol = '';

    /**
     * Wildcards existing in each named route URL, by route name: [wildcard => param name].
     */
    private array $named_wildcards = [];

    /**
     * Compiled route paths used for wildcard matching, by route path.
     */
    private array $compiled_routes = [];

    /*
     * Compiled segment kinds
     */

    private const SEG_STATIC = 0;
    private const SEG_ALPHA = 1;
    private const SEG_NUM = 2;
    private const SEG_ALPHANUM = 3;
    private const SEG_ANY = 4; // *
    private const SEG_CATCH_ALL = 5; // **
    private const SEG_OPTIONAL = 6; // ?

    /**
     * Invalidates caches which depend on the defined routes.
     *
     * @return void
     */
    protected function _routesChanged(): void
    {
        $this->routes_sorted = false;
        $this->named_index = null;
    }

    /**
     * Returns the protocol of the current request.
     *
     * @return string
     */
    protected function _getProtocol(): string
    {
        return $this->request->isHttps() ? 'https://' : 'http://';
    }

    /**
     * Ensures consistent path syntax
     *
     * Returned paths will always start with and never end with a forward slash
     *
     * @param string $path
     * @param bool $lowercase
     *
     * @return string
     */
    protected function _sanitizePath(string $path, bool $lowercase = true): string
    {

        if ($path === '/' || $path === '') {
            return '';
        }

        if (true === $lowercase) {
            return '/' . strtolower(trim($path, '/'));
        }

        return '/' . trim($path, '/');

    }

    /**
     * Returns a valid request method, including "ANY".
     * Defaults to "GET" if invalid.
     *
     * @param string $method
     * @return string
     */
    protected function _validateMethod(string $method): string
    {

        if (strtoupper($method) == self::METHOD_ANY) {
            return self::METHOD_ANY;
        }

        if (!$this->request->isValidMethod($method)) {
            return $this->request::METHOD_GET;
        }

        return $method;

    }

    /**
     * Sets the hostname for defined routes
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
     * Retrieves the hostname for defined routes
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
     * *NOTE:** The request host is sent by the client, so host aliases
     * should not be used to restrict access to routes.
     *
     * @param array|string $aliases (e.g. "127.0.0.1" or "127.0.0.1:8080")
     * @param string|null $host (Host to alias, defaults to the current host)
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
     * @return array
     */
    public function getHostAliases(): array
    {
        return $this->host_aliases;
    }

    /**
     * Sets the route prefix for defined routes
     *
     * @param string $prefix
     * @return self
     */
    public function setRoutePrefix(string $prefix): self
    {

        if ($prefix === '/') {
            $this->route_prefix = '';
        } else {
            $this->route_prefix = $this->_sanitizePath($prefix);
        }

        return $this;

    }

    /**
     * Retrieves the route prefix for defined routes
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
     * The response will be sent with a 404 HTTP status code.
     *
     * @param array|string $methods (Request method(s) for which this fallback is valid, or "ANY")
     * @param mixed $destination
     * @param array $params (Parameters to pass to the destination)
     * @return self
     */
    public function addFallback(array|string $methods, mixed $destination, array $params = []): self
    {

        foreach ((array)$methods as $method) {

            $this->fallbacks[$this->_validateMethod($method)] = [
                'destination' => $destination,
                'params' => $params
            ];

            $this->fallbacks_sorted = false;

        }

        return $this;

    }

    /**
     * Returns array of defined fallbacks
     *
     * @return array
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
     * @param array|string $methods (Request method(s) for which this redirect is valid, or "ANY")
     * @param string $path (Request path)
     * @param string $destination (Can be an internal path or fully qualified URL)
     * @param int $status (HTTP status code used with the redirect)
     * @return self
     */
    public function addRedirect(array|string $methods, string $path, string $destination, int $status = 302): self
    {

        $redirect = [
            'destination' => $destination,
            'status' => $status
        ];

        if (!filter_var($destination, FILTER_VALIDATE_URL)) { // If an internal redirect
            $redirect['destination'] = $this->_getProtocol() . $this->getHost() . $this->getRoutePrefix() . $this->_sanitizePath($destination);
            $redirect['internal'] = true;
        }

        $full_path = $this->getRoutePrefix() . $this->_sanitizePath($path);

        foreach ((array)$methods as $method) {

            $this->redirects[$this->_validateMethod($method)][$this->getHost()][$full_path] = $redirect;

            $this->redirects_sorted = false;

        }

        return $this;

    }

    /**
     * Returns array of defined redirects
     *
     * @return array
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
     * Destinations can be a callable function, a named route,  a file, or a `$class->method()`.
     * Each route can have its own predefined parameter(s), and parameters can also be defined dynamically by a
     * "wildcard".
     *
     * NOTE: Names should not be assigned to routes which include wildcards in the path. Named routes are only
     * intended to define specific URLs. Named route names must be unique, as names which already exist are
     * overwritten.
     *
     * @param array|string $methods (Request method(s) for which this route is valid, or "ANY")
     * @param string $path (Request path)
     * @param mixed $destination
     * @param array $params (Parameters to pass to the destination)
     * @param string|null $name (An optional name to assign to this route)
     * @return self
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

        $full_path = $this->getRoutePrefix() . $this->_sanitizePath($path);

        foreach ((array)$methods as $method) {
            $this->routes[$this->_validateMethod($method)][$this->getHost()][$full_path] = $route;
        }

        if ($this->routes_sorted || null !== $this->named_index) { // Only invalidate when something is cached
            $this->_routesChanged();
        }

        return $this;

    }

    /**
     * Adds route for ANY request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function any(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute(self::METHOD_ANY, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the CONNECT request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function connect(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_CONNECT, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the DELETE request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function delete(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_DELETE, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the GET request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function get(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_GET, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the HEAD request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function head(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_HEAD, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the OPTIONS request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function options(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_OPTIONS, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the PATCH request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function patch(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_PATCH, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the POST request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function post(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_POST, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the PUT request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function put(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_PUT, $path, $destination, $params, $name);
    }

    /**
     * Adds route for the TRACE request method
     *
     * @param string $path
     * @param mixed $destination
     * @param array $params
     * @param string|null $name
     * @return self
     */
    public function trace(string $path, mixed $destination, array $params = [], ?string $name = NULL): self
    {
        return $this->addRoute($this->request::METHOD_TRACE, $path, $destination, $params, $name);
    }

    /**
     * Returns array of defined routes
     *
     * @return array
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
     * Adds a specific path as a named route
     *
     * This is helpful when wanting to reference a URL that is not defined as a route.
     *
     * Named routes are added onto the $this->routes array using the key "named_routes"
     * Because this key does not match any valid request method, these values will always
     * be ignored when getting normal routes.
     *
     * @param string $path (Request path)
     * @param string $name (Name to assign to this route)
     * @return self
     */
    function addNamedRoute(string $path, string $name): self
    {

        $this->routes['named_routes'][$this->getHost()][$this->getRoutePrefix() . $this->_sanitizePath($path)]['name'] = $name;
        $this->_routesChanged();
        return $this;

    }

    /**
     * Returns array of all route data for routes with a name
     *
     * @return array
     */
    protected function _getAllNamedRoutes(): array
    {

        $protocol = $this->_getProtocol();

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

                        $info['url'] = $protocol . $host . $path; // Determine the URL

                        $names[$info['name']] = Arr::except($info, 'name'); // Make "name" the key, and remove from array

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
     * @param string $name
     * @param string $url
     * @param array $params
     * @return string
     */
    private function replaceNamedWildcards(string $name, string $url, array $params): string
    {

        if (!isset($this->named_wildcards[$name])) {
            return $url;
        }

        foreach ($this->named_wildcards[$name] as $wildcard => $param) {

            if (isset($params[$param])) {
                $url = str_replace($wildcard, $params[$param], $url);
            }

        }

        return $url;

    }

    /**
     * Returns array of named routes.
     *
     * Automatically replaces wildcards with resolved parameters.
     *
     * @param array $params (Additional parameters used to replace wildcards in the named route)
     * @return array
     */
    public function getNamedRoutes(array $params = []): array
    {

        $named_routes = $this->_getAllNamedRoutes();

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
     *
     * @param string $name
     * @param string $default (Default value to return if named route does not exist)
     * @param array $params (Additional parameters used to replace wildcards in the named route)
     * @return string
     */
    public function getNamedRoute(string $name, string $default = '', array $params = []): string
    {

        $named_routes = $this->_getAllNamedRoutes();

        if (!isset($named_routes[$name])) {
            return $default;
        }

        return $this->replaceNamedWildcards($name, $named_routes[$name]['url'], array_merge($this->getResolvedParameters(), $params));

    }

    /**
     * Resolves the incoming HTTP request by searching for a matching redirect, route, automapped location, or fallback.
     * Destination-specific parameters will overwrite global parameters of the same key.
     *
     * The returned array consists of the following keys:
     *
     * - type
     * - destination
     * - status (HTTP status code)
     * - params (Array)
     *
     * The destination will vary based on type:
     *
     * - redirect: URL
     * - route: Defined route
     * - automap: Class:method
     * - fallback: Defined callback
     *
     * A DispatchException will be thrown if the request is unable to be resolved.
     *
     * @param $params (Global parameters to pass to all destinations)
     * @return array
     * @throws DispatchException
     */
    public function resolve(array $params = []): array
    {

        $this_request = $this->request->getRequestParts();

        // -------------------- Force lowercase --------------------

        if ($this->options['force_lowercase_url'] && $this_request[$this->request::PART_URL] !== strtolower($this_request[$this->request::PART_URL])) {

            $redirect_url = strtolower($this_request[$this->request::PART_URL]);

            if ($this_request[$this->request::PART_QUERY_STRING] != '') {
                $redirect_url = $redirect_url . '?' . $this_request[$this->request::PART_QUERY_STRING];
            }

            return [
                'type' => 'redirect',
                'destination' => $redirect_url,
                'status' => 301,
                'params' => []
            ];

        }

        // -------------------- Check redirects --------------------

        $redirect = $this->_getMatchingRoute($this->getRedirects(), $this_request);

        if (!empty($redirect) && isset($redirect['internal'])) {
            $redirect['destination'] = $this->getAliasedDestination($redirect['destination'], $this_request);
        }

        /*
         * If a valid redirect was found, and not redirecting to self
         */

        if (!empty($redirect) && $this_request[$this->request::PART_PROTOCOL] . $this_request[$this->request::PART_HOST] . $this_request[$this->request::PART_PATH] != $redirect['destination']) {

            $query = '';

            if ($this_request[$this->request::PART_QUERY_STRING] != '') {
                $query = '?' . $this_request[$this->request::PART_QUERY_STRING];
            }

            return [
                'type' => 'redirect',
                'destination' => $redirect['destination'] . $query,
                'status' => $redirect['status'],
                'params' => []
            ];

        }

        // -------------------- Check routes --------------------

        $route = $this->_getMatchingRoute($this->getRoutes(), $this_request);

        if (!empty($route)) { // A valid route was found

            $this->resolved_params = array_merge($params, $route['params']);

            return [
                'type' => 'route',
                'destination' => $route['destination'],
                'status' => 200,
                'params' => $this->resolved_params
            ];

        }

        // -------------------- Check automap --------------------

        if (true === $this->options['automapping_enabled']) {

            $automap = $this->_getAutomapDestination($this_request);

            if (!empty($automap)) { // A valid automap destination was found

                /*
                 * $automap array keys:
                 * class
                 * method
                 * id (optional)
                 */

                if (isset($automap['id'])) {
                    $params['id'] = $automap['id'];
                }

                $this->resolved_params = $params;

                return [
                    'type' => 'automap',
                    'destination' => $automap['class'] . ':' . $automap['method'],
                    'status' => 200,
                    'params' => $params
                ];

            }

        }

        // -------------------- Fallback --------------------

        $fallback = $this->getFallback($this_request[$this->request::PART_METHOD]);

        if (null === $fallback) {
            throw new DispatchException('Unable to dispatch: invalid destination');
        }

        $return = Arr::only($fallback, [
            'destination',
            'params'
        ]);

        $return['type'] = 'fallback';
        $return['status'] = 404;
        $return['params'] = array_merge($return['params'], $params);

        $this->resolved_params = $return['params'];

        return $return;

    }

    /**
     * Resolves and dispatches the incoming HTTP request.
     *
     * Destination-specific parameters will overwrite global parameters of the same key.
     *
     * @param array $params (Global parameters to pass to all destinations)
     * @return mixed
     * @throws DispatchException
     */
    public function dispatch(array $params = []): mixed
    {

        $resolve = $this->resolve($params);

        switch ($resolve['type'] ?? null) {

            case 'redirect': // Parameters are irrelevant

                $this->redirect($resolve['destination'] ?? '', $resolve['status'] ?? 302);
                return true;

            case 'fallback':

                http_response_code((int)($resolve['status'] ?? 404));

                return $this->dispatchTo($resolve['destination'] ?? '', $resolve['params'] ?? []);

            case 'route':
            case 'automap': // Status is irrelevant

                return $this->dispatchTo($resolve['destination'] ?? '', $resolve['params'] ?? []);

        }

        return false;

    }

    /**
     * Dispatches to a specific destination
     *
     * Destinations can be a callable function, a named route, a file, or a $class->method()
     *
     * @param mixed $destination
     * @param array $params (Parameters to pass to the destination)
     * @return mixed
     * @throws DispatchException
     */
    public function dispatchTo(mixed $destination, array $params = []): mixed
    {

        // If callable

        if (is_callable($destination)) {

            $this->resolved_params = $params;

            return call_user_func($destination, $params);

        }

        // Remaining destinations must be strings

        if (is_array($destination) || is_object($destination)) {
            throw new DispatchException('Unable to dispatch: invalid destination');
        }

        $destination = (string)$destination;

        // If to a named route

        $named_routes = $this->_getAllNamedRoutes();

        if (isset($named_routes[$destination])) {

            $this->resolved_params = $named_routes[$destination]['params'];

            return $this->dispatchTo($named_routes[$destination]['destination'], $named_routes[$destination]['params']);

        }

        // If to a file

        if (str_starts_with($destination, '@')) {

            $file = $this->options['files_root_path'] . '/' . ltrim($destination, '@');

            if (is_file($file)) {

                $this->resolved_params = $params;

                include($file);

                return true;

            }

            throw new DispatchException('Unable to dispatch: file does not exist (' . $file . ')');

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

            if (class_exists($class_name) && method_exists($class_name, $method)) {

                $class = new $class_name();

                $this->resolved_params = $params;

                return $class->$method($params);

            }

            /*
             * Do not throw exception here as the semicolon may otherwise be a valid part of the destination,
             * and since there are no more possible destinations, an exception is about to be thrown anyway.
             */

        }

        throw new DispatchException('Unable to dispatch: invalid destination');

    }

    /**
     * If the request host is an alias, replaces the host it is an alias of with the request host
     * in an internal redirect destination, so internal redirects remain on the alias.
     *
     * @param string $destination
     * @param array $this_request
     * @return string
     */
    private function getAliasedDestination(string $destination, array $this_request): string
    {

        $request_host = is_string($this_request['host'] ?? null) ? $this_request['host'] : '';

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

        return $this_request['protocol'] . $request_host . substr($rest, strlen($host));

    }

    /**
     * Returns the first fallback valid for a given request method, or null if none exist.
     *
     * @param string $method
     * @return array|null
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
     *
     * Fallback-specific parameters defined using the "addFallback" method will overwrite these parameters of the same
     * key.
     *
     * @param array $params (Parameters to pass to the destination)
     * @return mixed
     * @throws DispatchException
     *
     */
    public function dispatchToFallback(array $params = []): mixed
    {

        $fallback = $this->getFallback($this->request->getMethod());

        if (null === $fallback) { // No valid fallbacks exist with this request method

            throw new DispatchException('Unable to dispatch');

        }

        http_response_code(404);

        $fallback['params'] = array_merge($params, $fallback['params']);

        $this->resolved_params = $fallback['params'];

        return $this->dispatchTo($fallback['destination'], $fallback['params']); // Dispatch the first matching fallback

    }

    /**
     * Redirects to a given URL using a given status code.
     *
     * @param string $url (Fully qualified URL)
     * @param int $status (HTTP status code to return)
     * @return void
     * @throws DispatchException
     */
    public function redirect(string $url, int $status = 302): void
    {

        if ($this->request->getUrl(true) === $url) { // If redirecting to self
            throw new DispatchException('Unable to redirect: cannot redirect to self (' . $url . ')');
        }

        try {

            $this->response->redirect($url, $status);

        } catch (InvalidStatusCodeException $e) {

            throw new DispatchException('Unable to redirect: invalid status code (' . $status . ')', 0, $e);

        }

    }

    /**
     * Searches for a valid automap destination for this request
     *
     * @param array $this_request
     * @return array
     */
    protected function _getAutomapDestination(array $this_request): array
    {

        if (str_starts_with($this_request[$this->request::PART_PATH], $this->options['automapping_route_prefix'])) {

            $segments = explode('/', trim(str_replace($this->options['automapping_route_prefix'], '', $this_request[$this->request::PART_PATH]), '/'));

            /*
             * For the time being, automapping will only work for URLs with no more than
             * three segments, ie: class/method/id
             */

            if (!isset($segments[3])) { // No more than 3 segments

                /*
                 * As tested, this performs a case-insensitive search for the class,
                 * however in certain environments, there is a chance the class would not be
                 * found should this perform a case-sensitive search.
                 */

                if (isset($segments[0]) && $segments[0] != '') {
                    $class = $segments[0];
                } else {
                    $class = 'Home';
                }

                if ($this->options['automapping_namespace'] == '') {
                    $class_name = $class;
                } else {
                    $class_name = $this->options['automapping_namespace'] . '\\' . $class;
                }

                if (class_exists($class_name)) {

                    $method = $segments[1] ?? 'index';

                    if (method_exists($class_name, $method)) {

                        $return = [
                            'class' => $class_name,
                            'method' => $method,
                        ];

                        if (isset($segments[2])) {

                            $return['id'] = $segments[2];

                        }

                        return $return;

                    }

                }

            }

        }

        return []; // No matching destination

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
     * set up like this.
     *
     * @param $routes array
     * @param $this_request array
     * @return array
     */
    protected function _getMatchingRoute(array $routes, array $this_request): array
    {

        $routes = array_intersect_key($routes, [
            self::METHOD_ANY => true,
            ($this_request[$this->request::PART_METHOD] ?? '') => true
        ]);

        if (empty($routes)) { // No valid destinations exist with this request method
            return [];
        }

        $request_host = $this_request[$this->request::PART_HOST] ?? '';

        if (is_string($request_host)) {
            $request_host = strtolower($request_host);
        } else {
            $request_host = '';
        }

        if ($request_host == '') {
            return [];
        }

        $request_path = $this->_sanitizePath($this_request[$this->request::PART_PATH] ?? '');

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

                if (isset($paths[$request_path])) {
                    return $paths[$request_path];
                }

                // Check for wildcard match

                $matching_route = $this->_getWildcardMatch($paths, $request_path);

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
     * @return array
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
     * @param array $route_segments
     * @return array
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

            $kind = match (ltrim($exp_wildcard[0], '{')) {
                'alpha' => self::SEG_ALPHA,
                'num' => self::SEG_NUM,
                'alphanum' => self::SEG_ALPHANUM,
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
     * @param array $route_arr
     * @param array $request_segments
     * @return array
     */
    private function matchCompiledRoutes(array $route_arr, array $request_segments): array
    {

        $request_count = count($request_segments);

        foreach ($route_arr as $route => $route_settings) { // For each route on array

            $compiled = $this->compiled_routes[$route] ??= $this->compileRouteHeader((string)$route);

            /*
             * If number of segments do not match, and route does not end with
             * a "catch-all" or "optional" wildcard
             */

            if ($compiled['count'] !== $request_count && !$compiled['flexible']) { // Match impossibility
                continue;
            }

            if (null !== $compiled['first'] && $compiled['first'] != $request_segments[0]) { // First static segment does not match
                continue;
            }

            if (null === $compiled['segments']) { // Compile segments only once the route is a candidate

                $compiled['segments'] = $this->compileRouteSegments($compiled['raw']);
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

                        if ($value != $segment) {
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
     * Compares a defined route with the current request path
     * looking for wildcard matches, and adding them as parameters.
     *
     * NOTE: Parameters can only be passed to a route, not a redirect
     *
     * Valid wildcard syntax:
     *
     *      * = Any non-whitespace character in this segment of the request
     *      alpha = Any alphabetic characters in this segment of the request
     *      num = Any numeric characters in this segment of the request
     *      alphanum = Any alphanumeric characters in this segment of the request
     *      ** = Everything else that may exist on the request path (catch-all)
     *      ? = Optionally existing in this segment of the request (can only be used at the last segment)
     *
     * @param $route_arr array
     * @param $request_path string
     * @return array
     */
    protected function _getWildcardMatch(array $route_arr, string $request_path): array
    {
        return $this->matchCompiledRoutes($route_arr, explode('/', trim($request_path, '/')));
    }

    private array $resolved_params = [];

    /**
     * Get array of all parameters present for the current route once resolved/dispatched.
     *
     * @return array
     */
    public function getResolvedParameters(): array
    {
        return $this->resolved_params;
    }

}