## Route It

A fast, flexible router which can be used to quickly build RESTful web apps.

- [License](#license)
- [Author](#author)
- [Requirements](#requirements)
- [Installation](#installation)
- [Tests](#tests)
- [Usage](#usage)

## License

This project is open source and available under the [MIT License](LICENSE).

## Author

<img src="https://cdn1.onbayfront.com/bfm/brand/bfm-logo.svg" alt="Bayfront Media" width="250" />

- [Bayfront Media homepage](https://www.bayfrontmedia.com?utm_source=github&amp;utm_medium=direct)
- [Bayfront Media GitHub](https://github.com/bayfrontmedia)

## Requirements

- PHP `^8.4`
- ctype PHP extension

## Installation

```
composer require bayfrontmedia/route-it
```

## Tests

```shell
composer install
composer test
composer analyse
```

## Usage

### Exceptions

All exceptions thrown by the router extend `Bayfront\RouteIt\RouteItException`,
so you can choose to catch exceptions as narrowly or broadly as you like.

### Start using Route It

The router requires a [`Request`](https://github.com/bayfrontmedia/php-http-request) and 
[`Response`](https://github.com/bayfrontmedia/php-http-response) instance and an array of options.
Unknown options are ignored.

- `class_namespace` (string): Namespace prefixed to `Class:method` destinations (see [dispatchTo](#dispatchto))
- `files_root_path` (string): Root path of file destinations (see [dispatchTo](#dispatchto))

Default options:

```php
use Bayfront\HttpRequest\Request;
use Bayfront\HttpResponse\Response;
use Bayfront\RouteIt\Router;

$options = [
    'class_namespace' => '',
    'files_root_path' => ''
];

$router = new Router(new Request(), new Response(), $options);
```

### Request configuration

The router matches routes using the host, path and protocol returned by the `Request` instance, so its configuration affects routing:

- **Behind a reverse proxy or load balancer**, the proxy's IP address must be included in the `trusted_proxies` constructor argument.
  Otherwise, `X-Forwarded-Proto` is ignored, HTTPS requests are treated as HTTP, and named routes and internal redirects use `http://`.
- **When using `allowed_hosts`**, include every host routes are defined for, as well as every [host alias](#addhostalias) (without the port).
  A host which is not allowed is replaced by the first allowed host, so requests to an alias would never be recognized.

```php
$request = new Request(
    trusted_proxies: ['10.0.0.2'],
    allowed_hosts: ['api.example.com', '127.0.0.1']
);
```

### Paths

Paths are case-sensitive, as defined by [RFC 3986](https://www.rfc-editor.org/rfc/rfc3986#section-6.2.2.1).
A route defined as `/about` will not match a request for `/About`.
Hosts are case-insensitive.

To redirect requests containing uppercase characters to their lowercase counterpart, do so before dispatching, or in the web server configuration. For example:

```php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $path !== strtolower($path)) {
    $query = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: ' . strtolower($path) . ($query !== '' ? '?' . $query : ''), true, 301);
    exit;
}

$router->dispatch();
```

### Request methods

Request methods are case-insensitive, and can be any of `CONNECT`, `DELETE`, `GET`, `HEAD`, `OPTIONS`, `PATCH`, `POST`, `PUT`, `TRACE`, or `ANY` for all methods.
A `RouteDefinitionException` is thrown when adding a route, redirect or fallback with any other method.

### Named routes

Named routes are helpful when using hyperlinks in controllers, views or templates.
By referencing a named route instead of a specific URL, the hyperlink will stay up-to-date with your defined routes.
See [getNamedRoute](#getnamedroute) and [getNamedRoutes](#getnamedroutes).

Route names must be unique. A `RouteDefinitionException` is thrown when a name is already used by a different host and path.
The same name may be used for the same host and path with multiple request methods.

### Wildcards

Wildcards can be used when defining a route in order to dynamically define a path, and send its value to the destination as a parameter. The syntax is `{type:name}`, where `type` is the wildcard type, and `name` is the name of the parameter which is to be passed to the destination.

Wildcards include:

- `*`: Any non-whitespace character in this segment of the request
- `alpha`: Any alphabetic characters in this segment of the request (see [ctype_alpha](https://www.php.net/manual/en/function.ctype-alpha.php))
- `num`: Any numeric characters in this segment of the request (see [ctype_digit](https://www.php.net/manual/en/function.ctype-digit.php))
- `alphanum`: Any alphanumeric characters in this segment of the request (see [ctype_alnum](https://www.php.net/manual/en/function.ctype-alnum.php))
- `uuid`: A UUID in this segment of the request (8-4-4-4-12 hexadecimal characters, any version and case)
- `**`: Everything else that may exist on the request path (catch-all)
- `?`: Optionally existing in this segment of the request (can only be used at the last segment)

Wildcard names keep the case used in the route definition, and wildcard values keep the case used in the request.
For example, `/users/{*:userName}` passes the value of `/users/JohnDoe` as `$params['userName']`, with the value `JohnDoe`.
Wildcard types are case-insensitive.

Each segment of the request path is URL-decoded (using `rawurldecode`) after the path is split, so wildcard types are checked against, and values contain, the decoded text.
For example, `/tags/caf%C3%A9` passes `café` as the value of `{*:tag}`, and an encoded slash (`%2F`) remains part of its segment.
A `+` is not decoded, as it only represents a space in query strings.

**NOTE:** Wildcard values come from the client, and are not otherwise sanitized.
For example, `*` and `**` values may contain `..` or `/`, so they should be validated before being used in file paths.

For examples, see [addRoute](#addroute).

### Public methods

- [setHost](#sethost)
- [getHost](#gethost)
- [addHostAlias](#addhostalias)
- [getHostAliases](#gethostaliases)
- [setRoutePrefix](#setrouteprefix)
- [getRoutePrefix](#getrouteprefix)
- [addFallback](#addfallback)
- [getFallbacks](#getfallbacks)
- [addRedirect](#addredirect)
- [getRedirects](#getredirects)
- [addRoute](#addroute)
- [any](#any)
- [connect](#connect)
- [delete](#delete)
- [get](#get)
- [head](#head)
- [options](#options)
- [patch](#patch)
- [post](#post)
- [put](#put)
- [trace](#trace)
- [getRoutes](#getroutes)
- [addNamedRoute](#addnamedroute)
- [getNamedRoutes](#getnamedroutes)
- [getNamedRoute](#getnamedroute)
- [resolve](#resolve)
- [dispatch](#dispatch)
- [dispatchTo](#dispatchto)
- [dispatchToFallback](#dispatchtofallback)
- [redirect](#redirect)
- [getResolvedParameters](#getresolvedparameters)

## setHost

**Description:**

Sets the hostname for defined routes.

**Parameters:**

- `$host` (string)

**Returns:**

- (self)

**Example:**

```php
$router->setHost('example.com');

$router->addRoute('GET', '/login', function () {
 
    // Destination for example.com/login

});

$router->setHost('subdomain.example.com');

$router->addRoute('GET', '/login', function () {
 
    // Destination for subdomain.example.com/login

});
```

## getHost

**Description:**

Retrieves the hostname for defined routes.

**Parameters:**

- None

**Returns:**

- (string)

## addHostAlias

**Description:**

Adds host alias(es) for a host, allowing requests to the alias to match the routes
and redirects defined for the host.

This is useful when the same routes need to be reachable from an internal hostname, 
such as `127.0.0.1`.

- Aliases must match the request host exactly, including the port, if used 
  (e.g. `127.0.0.1:8080`)
- Routes and redirects defined for the alias itself take precedence over those 
  of the aliased host
- Internal redirects matched using an alias will redirect to the alias
- Named routes always use the aliased host

**NOTE:** The request host is sent by the client, so host aliases 
should not be used to restrict access to routes.

**Parameters:**

- `$aliases` (string|array): e.g. `127.0.0.1` or `127.0.0.1:8080`
- `$host = null` (string|null): Host to alias. Defaults to the current host.

**Returns:**

- (self)

**Example:**

```php
$router->setHost('api.example.com')
    ->addHostAlias([
        '127.0.0.1',
        '127.0.0.1:8080'
    ]);

$router->get('/users', function () {

    // Destination for api.example.com/users, 127.0.0.1/users and 127.0.0.1:8080/users

});
```

## getHostAliases

**Description:**

Returns array of defined host aliases: `[alias => host]`.

**Parameters:**

- None

**Returns:**

- (array)

## setRoutePrefix

**Description:**

Sets the route prefix for defined routes.

**Parameters:**

- `$prefix` (string)

**Returns:**

- (self)

**Example:**

```php
$router->setHost('example.com')->setRoutePrefix('app');

$router->addRoute('GET', '/login', function () {
 
    // Destination for example.com/app/login

});
```

## getRoutePrefix

**Description:**

Retrieves the route prefix for defined routes.

**Parameters:**

- None

**Returns:**

- (string)

## addFallback

**Description:**

Adds a fallback destination for given request method(s) when no route can be found.
A `404` HTTP status code is set when dispatching to the fallback (see [dispatchToFallback](#dispatchtofallback)).

**Parameters:**

- `$methods` (string|array): Request method(s) for which this fallback is valid, or "ANY"
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If a request method is invalid

**Example:**

```php
$router->addFallback('ANY', function () {
    echo '404 page not found';
});
```

For more destination examples, see [addRoute](#addroute).

## getFallbacks

**Description:**

Returns array of defined fallbacks: `[method => fallback]`.

Each fallback is an array with `destination` and `params` keys.

**Parameters:**

- None

**Returns:**

- (array)

## addRedirect

**Description:**

Adds a redirect. Wildcards can be used in the path.

**Parameters:**

- `$methods` (string|array): Request method(s) for which this redirect is valid, or "ANY"
- `$path` (string): Request path
- `$destination` (string): Can be an internal path or fully qualified URL
- `$status = 302` (int): HTTP status code used with the redirect: `301`, `302`, `303`, `307` or `308`

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If a request method or the status code is invalid

**Example:**

```php
// Internal temporary redirect (will not redirect to self)

$router->addRedirect('ANY', '{**:path}', '/under-construction', 302);

// Fully qualified URL

$router->addRedirect('GET', '/documentation', 'https://www.example.com/new-documentation');
```

For more path definition examples, see [addRoute](#addroute).

## getRedirects

**Description:**

Returns array of defined redirects: `[method => [host => [path => redirect]]]`.

Each redirect is an array with `destination` and `status` keys.
Internal redirects also have an `internal` key with a value of `true`.

**Parameters:**

- None

**Returns:**

- (array)

## addRoute

**Description:**

Adds a defined route. Wildcards can be used in the path.

Destinations can be a callable, a named route, a file, or a public class method (see [dispatchTo](#dispatchto)).
Each route can have its own predefined parameter(s), and parameters can also be defined dynamically by a "wildcard".

**Parameters:**

- `$methods` (string|array): Request method(s) for which this route is valid, or "ANY"
- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**NOTE:** Route names must be unique (see [named routes](#named-routes)).
When a named route includes wildcards, they can be replaced with parameters (see [getNamedRoute](#getnamedroute)).

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If a request method is invalid, or the name is already used by a different host and path

**Example:**

```php
$router

    // Callable

    ->addRoute('GET', '/customers', function () {

        echo 'Customers';

    })

    // Callable with a wildcard parameter

    ->addRoute('GET', '/customers/{num:id}', function ($params) {

        echo 'Customer id: ' . $params['id'];

    })

    // Callable with optional wildcard (if existing in the request path, it will overwrite the defined parameter)

    ->addRoute('GET', '/optional/{?:name}', function ($params) {

        echo 'Hello, ' . $params['name'] . '! This is a callable with an optional parameter.';

    }, [
        'name' => 'John'
    ])

    // Callable, saving as a named route

    ->addRoute('GET', '/login', function($params) {

        // Login

    }, [], 'login')

    // To a named route

    ->addRoute('GET', '/oldlogin', 'login')

    // To a file from the files_root_path as defined in the options array

    ->addRoute('GET', '/file', '@filename.html')

    // To a class:method from the class_namespace as defined in the options array

    ->addRoute('GET', '/class', 'TestClass:index', ['greeting' => 'Hello!']);
```

## any

**Description:**

Adds route for the ANY request method.

Equivalent of calling `addRoute('ANY'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->any('/customers', 'Controller:anyMethod');
```

## connect

**Description:**

Adds route for the CONNECT request method.

Equivalent of calling `addRoute('CONNECT'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->connect('/customers', 'Controller:connectMethod');
```

## delete

**Description:**

Adds route for the DELETE request method.

Equivalent of calling `addRoute('DELETE'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->delete('/customers', 'Controller:deleteMethod');
```

## get

**Description:**

Adds route for the GET request method.

Equivalent of calling `addRoute('GET'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->get('/customers', 'Controller:getMethod');
```

## head

**Description:**

Adds route for the HEAD request method.

Equivalent of calling `addRoute('HEAD'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->head('/customers', 'Controller:headMethod');
```

## options

**Description:**

Adds route for the OPTIONS request method.

Equivalent of calling `addRoute('OPTIONS'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->options('/customers', 'Controller:optionsMethod');
```

## patch

**Description:**

Adds route for the PATCH request method.

Equivalent of calling `addRoute('PATCH'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->patch('/customers', 'Controller:patchMethod');
```

## post

**Description:**

Adds route for the POST request method.

Equivalent of calling `addRoute('POST'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->post('/customers', 'Controller:postMethod');
```

## put

**Description:**

Adds route for the PUT request method.

Equivalent of calling `addRoute('PUT'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->put('/customers', 'Controller:putMethod');
```

## trace

**Description:**

Adds route for the TRACE request method.

Equivalent of calling `addRoute('TRACE'...)`

**Parameters:**

- `$path` (string): Request path
- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination
- `$name = NULL` (string|null): An optional name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->trace('/customers', 'Controller:traceMethod');
```

## getRoutes

**Description:**

Returns array of defined routes: `[method => [host => [path => route]]]`.

Each route is an array with `destination` and `params` keys, and a `name` key if it has a name.
Named routes added using [addNamedRoute](#addnamedroute) exist under the `named_routes` key, and only have a `name` key.

**Parameters:**

- None

**Returns:**

- (array)

## addNamedRoute

**Description:**

Adds a specific path as a named route.

This is helpful when wanting to reference a URL that is not defined as a route.

**Parameters:**

- `$path` (string): Request path
- `$name` (string): Name to assign to this route

**Returns:**

- (self)

**Throws:**

- `Bayfront\RouteIt\RouteDefinitionException`: If the name is already used by a different host and path

**Example:**

```php
$router->setHost('example.com')->setRoutePrefix('app');

$router->addNamedRoute('/assets/css', 'css');

// Returns: https://example.com/app/assets/css (using the protocol of the current request)
echo $router->getNamedRoute('css');
```

## getNamedRoutes

**Description:**

Returns array of named routes: `[name => URL]`.

Automatically replaces wildcards with resolved parameters.

**Parameters:**

- `$params = []` (array): Additional parameters used to replace wildcards in the named route

**Returns:**

- (array)

## getNamedRoute

**Description:**

Returns URL of a named route.

Automatically replaces wildcards with resolved parameters.
Parameters given in `$params` overwrite resolved parameters of the same key, and only scalar values are used.

**Parameters:**

- `$name` (string)
- `$default = ''` (string): Default value to return if named route does not exist
- `$params = []` (array): Additional parameters used to replace wildcards in the named route

**Returns:**

- (string)

**Example:**

```php
$router->get('/users/{num:userId}', 'Controller:user', [], 'user');

// Returns: https://example.com/users/42
echo $router->getNamedRoute('user', '', [
    'userId' => 42
]);
```

## resolve

**Description:**

Resolves the incoming HTTP request by searching for a matching redirect, route, or fallback.
Destination-specific parameters will overwrite global parameters of the same key.

The returned array consists of the following keys:

- `type`
- `destination`
- `status` (HTTP status code)
- `params` (array): Empty for redirects

The destination will vary based on the type:

| type       | destination          |
|------------|----------------------|
| `redirect` | URL                  |
| `route`    | Defined destination  |
| `fallback` | Defined destination  |

A `DispatchException` will be thrown if no redirect, route or fallback matches the request.

**Parameters:**

- `$params = []` (array): Global parameters to pass to all destinations

**Returns:**

- (array)

**Throws:**

- `Bayfront\RouteIt\DispatchException`: If no redirect, route or fallback matches the request

## dispatch

**Description:**

Resolves and dispatches the incoming HTTP request.

Destination-specific parameters will overwrite global parameters of the same key.

If the request resolves to a redirect, the redirect response is sent and `true` is returned.
Script execution is not stopped, so return early when `true` is returned if nothing else should run.

**Parameters:**

- `$params = []` (array): Global parameters to pass to all destinations 

**Returns:**

- (mixed)

**Throws:**

- `Bayfront\RouteIt\DispatchException`: If the request cannot be resolved, or the destination cannot be dispatched

**Example:**

```php
use Bayfront\HttpRequest\Request;
use Bayfront\HttpResponse\Response;
use Bayfront\RouteIt\DispatchException;
use Bayfront\RouteIt\Router;

$options = [
    'class_namespace' => '',
    'files_root_path' => ''
];

$router = new Router(new Request(), new Response(), $options);

// Add routes here

try {

    $router->dispatch();

} catch (DispatchException $e) {
    die($e->getMessage());
}
```

## dispatchTo

**Description:**

Dispatches to a specific destination.

Destinations can be:

- A callable which is not a string: a `Closure`, a first-class callable (e.g. `strtoupper(...)`), an `[$object, 'method']` array, or an invokable object.
  Strings are never treated as callables, so a named route can never be mistaken for a PHP function.
- A named route. A `DispatchException` is thrown if the named route has no destination (it was added using [addNamedRoute](#addnamedroute)), or if named routes refer to each other in a loop.
- A file, prefixed with `@`, relative to the `files_root_path` option.
- A public, non-magic method of a class, as `Class:method`. The class is prefixed with the `class_namespace` option (unless it already begins with it), and must be instantiable without constructor arguments.

**Parameters:**

- `$destination` (mixed)
- `$params = []` (array): Parameters to pass to the destination

**Returns:**

- (mixed)

**Throws:**

- `Bayfront\RouteIt\DispatchException`: If the destination cannot be dispatched

**Example:**

```php
try {

    $router->dispatchTo('TestClass:index');

} catch (DispatchException $e) {
    die($e->getMessage());
}
```

## dispatchToFallback

**Description:**

Dispatches to fallback for current request method, or throws exception.

A `404` HTTP status code is set on the `Response` instance, and sent using `http_response_code`,
so destinations which output directly without sending the response also use it.

Fallback-specific parameters defined using the `addFallback` method will overwrite these parameters of the same key, as with [resolve](#resolve) and [dispatch](#dispatch).

**Parameters:**

- `$params = []` (array): Parameters to pass to the destination

**Returns:**

- (mixed)

**Throws:**

- `Bayfront\RouteIt\DispatchException`: If no fallback exists for the request method, or the destination cannot be dispatched

**Example:**

```php
try {

    $router->dispatchToFallback();

} catch (DispatchException $e) {
    die($e->getMessage());
}
```

## redirect

**Description:**

Sends a redirect response to a given URL using a given status code.

Headers already set on the `Response` instance, such as cookies, are sent with the redirect. Any body is not sent.
A response can only be sent once.

Script execution is not stopped after the response is sent.

**Parameters:**

- `$url` (string): Fully qualified URL
- `$status = 302` (int): HTTP status code to return: `301`, `302`, `303`, `307` or `308`

**Returns:**

- (void)

**Throws:**

- `Bayfront\RouteIt\DispatchException`: If redirecting to the current URL, the status code or URL is invalid,
  or the response has already been sent

**Example:**

```php
try {

    $router->redirect('https://www.example.com');

} catch (DispatchException $e) {
    die($e->getMessage());
}
```

## getResolvedParameters

**Description:**

Get array of all parameters present for the current route once resolved/dispatched.

**Parameters:**

- None

**Returns:**

- (array)