<!--suppress MarkdownUnresolvedLinkLabel -->
# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

- `Added` for new features.
- `Changed` for changes in existing functionality.
- `Deprecated` for soon-to-be removed features.
- `Removed` for now removed features.
- `Fixed` for any bug fixes.
- `Security` in case of vulnerabilities

## [4.0.0] - Upcoming

### Changed

- Updated minimum PHP version to 8.4
- Updated dependencies:
  - `bayfrontmedia/php-http-request` to `^4.0`
- The constructor requires a `Bayfront\HttpRequest\Request` instance as its first argument
- Removed the leading underscore from protected method names
- Adding a route, redirect or fallback with an invalid request method throws an `InvalidArgumentException`,
  instead of using `GET`
- Adding a route name which is already used by a different host and path throws an `InvalidArgumentException`,
  instead of overwriting it
- Wildcard values keep the case used in the request, and are URL-decoded (`rawurldecode`) per path segment.
  Paths are still matched case-insensitively
- `getWildcardMatch` accepts an array of request path segments instead of a path string
- Strings are never treated as callable destinations. Use a closure, first-class callable, array callable
  or invokable object instead
- Fallback parameters overwrite global parameters in `resolve` and `dispatch`, consistent with routes and
  `dispatchToFallback`
- `redirect` and `dispatch` no longer stop script execution after sending a redirect response
- `force_lowercase_url` only redirects requests for a host which routes, redirects or host aliases are defined for

### Removed

- Removed automapping, including the `automapping_enabled`, `automapping_namespace` and
  `automapping_route_prefix` options

### Fixed

- Fixed routes, redirects and fallbacks added with a lowercase request method never matching
- Fixed redirects always being sent with a `302` status code, instead of the defined status code
- Fixed `dispatchTo` throwing a `TypeError` for a named route added using `addNamedRoute`,
  and looping indefinitely when named routes refer to each other
- Fixed request paths containing only slashes (e.g. `//`) not matching the root route

### Security

- `force_lowercase_url` no longer redirects to a host sent by the client which is not defined
- `Class:method` destinations are only dispatched to public, non-magic methods of instantiable classes,
  and only valid class and method names are passed to the autoloader
- `DispatchException` messages no longer include the absolute path of a missing file

## [3.2.0] - 2026.11.30

### Added

- Added `addHostAlias` and `getHostAliases` methods, allowing the routes and redirects 
  defined for a host to be used by other hosts (e.g. `127.0.0.1`)
- Internal redirects include an `internal` key in the array returned by `getRedirects`

### Changed

- Performance improvements:
  - Route paths are compiled once and cached for wildcard matching, with early rejection by
    segment count and first static segment
  - Sorted route, redirect and fallback arrays are cached until changed
  - Named route index and wildcards are cached until routes change, and `getNamedRoute` no
    longer builds every named route URL
  - Avoided rebuilding the entire request array when only the protocol or method is needed

### Fixed

- Removed the static named route URL cache, which was shared between `Router` instances and
  ignored resolved parameters
- Named route URLs are rebuilt if the request protocol changes (long-running processes).
- `dispatchTo` throws a `DispatchException` instead of a `TypeError` for a non-callable array
  or object destination.

## [3.1.4] - 2024.12.23

### Added

- Tested up to PHP v8.4.
- Updated GitHub issue templates.

### Removed

- Removed unneeded dependency `php-string-helpers`

## [3.1.3] - 2024.09.09

### Changed

- Updated vendor dependencies.

## [3.1.2] - 2024.03.12

### Fixed

- Fixed bug where matching route was not found if request path was empty

## [3.1.1] - 2023.08.10

### Added

- Updated `resolve` method to ensure `status` is always being returned.

### Fixed

- Fixed bug where `status` was not being updated to `404` when route was `fallback` type in `resolve` method. 

## [3.1.0] - 2023.08.04

### Added

- Added `getResolvedParameters` method

### Changed

- Updated `getNamedRoutes` and `getNamedRoute` methods to replace wildcards with parameters.

## [3.0.2] - 2023.06.23

### Fixed

- Fixed bug in `_getMatchingRoute` method when `$request_path` is not of type `string`.

## [3.0.1] - 2023.05.30

### Fixed

- Fixed bug in `_getMatchingRoute` method when request array does not contain expected values

## [3.0.0] - 2023.01.27

### Added

- Added support for PHP 8

### Removed

- Removed support for PHP 7

## [2.1.1] - 2023.01.23

### Changed

- Updated default status code to `302` for `addRedirect` method
- Updated documentation
- Internal code cleanup

## [2.1.0] - 2023.01.17

### Added

- Added `resolve` method

### Updated

- Updated vendor dependencies.

## [2.0.2] - 2021.02.28

### Changed

- Updated vendor libraries.

## [2.0.1] - 2020.11.20

### Fixed

- Fixed bug where fallback was not being routed correctly with `ANY` request method.

## [2.0.0] - 2020.11.10

### Changed

- Changed `dispatch`, `dispatchTo` and `dispatchToFallback` methods to no longer include named routes as a parameter.
They can now accept an array of user-defined parameters instead. 

## [1.1.2] - 2020.11.06

### Changed

- Updated dependencies

## [1.1.1] - 2020.11.04

### Fixed

- Fixed bug when adding route as `ANY` method.

## [1.1.0] - 2020.09.04

### Added

- Added support for `CONNECT`, `OPTIONS` and `TRACE` request methods.

## [1.0.1] - 2020.08.22

### Changed

- Updated the way exceptions are caught

## [1.0.0] - 2020.08.22

### Added

- Initial release.