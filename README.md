![Laravel OpenAPI Validator](screenshots/laravel-openapi-validator.png "Laravel OpenAPI Validator")

![Laravel Supported Versions](https://img.shields.io/badge/laravel-12.x/13.x-green.svg)
[![MIT Licensed](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE)

Using an OpenAPI spec is a great way to create and share a contract to which your API adheres. This package will automatically verify both the request and response used in your integration and feature tests wherever the Laravel HTTP testing methods (`->get('/uri')`, etc) are used.

Behind the scenes this package connects the [Laravel HTTP helpers](https://laravel.com/docs/13.x/http-tests) to [The PHP League's OpenAPI Validator](https://github.com/thephpleague/openapi-psr7-validator).

## Installation

The package supports Laravel 12 on PHP 8.2–8.5 and Laravel 13 on PHP 8.3–8.6.

You can install the package via composer:

```bash
composer require --dev kirschbaum-development/laravel-openapi-validator
```

## Setup

In any feature/integration test (such as those that extend the framework's `Tests\TestCase` base class), add the `ValidatesOpenApiSpec` trait:

```php
use Kirschbaum\OpenApiValidator\ValidatesOpenApiSpec;

class HttpTest extends TestCase
{
    use ValidatesOpenApiSpec;
}
```

In many situations, the defaults should handle configuration. If you need to customize your configuration (namely the location of the `openapi.yaml` or `openapi.json` file), publish the config with:

```bash
php artisan vendor:publish --provider="Kirschbaum\OpenApiValidator\OpenApiValidatorServiceProvider"
```

and configure the path to the OpenAPI spec in `config/openapi_validator.php` to fit your needs.

`OPENAPI_PATH` (or `openapi_validator.spec_path`) can also be an `http://` or `https://` URL ending in `.json`, `.yaml`, or `.yml`, such as the `/docs/api.json` route of a documentation generator:

```dotenv
OPENAPI_PATH=https://my-app.test/docs/api.json
```

The server must be running and reachable without authentication when the tests run, and PHP must trust its certificate. The spec is downloaded once per test process.

Specs are parsed once per test process. If your tests rewrite the spec file while they run, it is parsed again, but changes to files it references with `$ref` are not picked up.

## Usage

After applying the trait to your test class, anytime you interact with an HTTP test method (`get`, `post`, `put`, `delete`, `postJson`, `call`, etc), the validator will validate both the request and the response.

With `followingRedirects()`, every page along the way is validated too, so each one must be in your spec. `withoutValidation()`, `withoutRequestValidation()`, and `withoutResponseValidation()` only cover the first page.

Forms sent with `post()`, `put()`, or `patch()` are validated as well. Give every form field the PHP type your spec asks for, such as `['zip' => '90210', 'scores' => [1, 2]]`.

### Laravel route prefixes

If Laravel serves `/api/v1/users` but your OpenAPI server URL and path together
describe `/v1/users`, set `OPENAPI_API_PREFIX=/api` or configure
`openapi_validator.api_prefix`. Keep calling `$this->get('/api/v1/users')` in
your tests. Only the path used for validation changes, even when validating
just the response.

Set only the extra Laravel prefix. It is removed once at a path segment
boundary, so `/api` doesn't match `/apiary`. If the full route already matches
the spec (including `servers.url`), leave this setting empty, the default.

### Skipping Validation

Especially when initially writing tests (such as in TDD), it can be helpful to turn off the request or response validation until the tests are closer to complete. You can do so as follows:

```php
public function testEndpointInProgress()
{
    $response = $this->withoutRequestValidation()->get('/'); // Skips request validation, still validates response
    // or
    $response = $this->withoutResponseValidation()->get('/'); // Validates the request, but skips response
    // or
    $response = $this->withoutValidation()->get('/'); // No validation
}
```

You are free to chain these methods as shown above, or call them on their own:

```php
public function testEndpointInProgress()
{
    $this->withoutRequestValidation();
    $response = $this->get('/');
}
```

Keep in mind that `withoutRequestValidation()`, `withoutResponseValidation()`, and `withoutValidation()` only apply to the _next_ request/response and will reset afterwards.

#### Skipping Responses Based on Response Code

We assume, by default, that any `5xx` status code should not be validated. You may replace this default by setting the protected `responseCodesToSkip` property on your test class, or add to it by using the `skipResponseCode` method (single, array, or a regex pattern):

```php
use Kirschbaum\OpenApiValidator\ValidatesOpenApiSpec;

class HttpTest extends TestCase
{
    use ValidatesOpenApiSpec;

    protected $responseCodesToSkip = [200]; // Will validate every response EXCEPT 200

    public function testNoRedirects()
    {
        $this->skipResponseCode(300); // Will skip 200 and 300
        $this->skipResponseCode(301, 302); // Will skip 200, 300, 301, 302 (an array works too)
        $this->skipResponseCode('3[1-2]1'); // Will skip 200, 300, 301, 302, 311, and 321
        // ...
    }
}
```

### Authentication/Authorization

In most tests, you're likely using Laravel's helpers such as `actingAs($user)` to handle auth. This package, by default, assumes you're using bearer token as an authorization header, _and that this is specified in your OpenAPI spec_. The validator will expect the authorization to be part of the request, even though Laravel does not send them. If you are using security other than a bearer token, you should override the `getAuthenticatedRequest` method and add the appropriate headers. Note that they do not need to be valid (unless your code will check them), they just need to be present to satisfy the validator.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details. If you're using AI tools, please also read our [AI policy](AI_POLICY.md).

### Security

If you discover any security related issues, please email security@kirschbaumdevelopment.com instead of using the issue tracker.

## Credits

- [Zack Teska](https://github.com/zerodahero)

## Sponsorship

Development of this package is sponsored by Kirschbaum Development Group, a developer driven company focused on problem solving, team building, and community. Learn more [about us](https://kirschbaumdevelopment.com) or [join us](https://careers.kirschbaumdevelopment.com)!

## License

The MIT License (MIT). Please see [License File](LICENSE) for more information.
