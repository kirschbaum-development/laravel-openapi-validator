<?php

namespace Kirschbaum\OpenApiValidator\Tests;

use Illuminate\Http\Request;
use Kirschbaum\OpenApiValidator\ValidatesOpenApiSpec;
use League\OpenAPIValidation\PSR7\Exception\NoResponseCode;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ValidatesRoutePrefixTest extends TestCase
{
    use ValidatesOpenApiSpec;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('openapi_validator.spec_path', __DIR__.'/fixtures/OpenAPI.yaml');
    }

    #[Test]
    public function testValidatesTheSpecPathWithoutChangingTheLaravelRequest(): void
    {
        $this->app['config']->set('openapi_validator.api_prefix', '/api/v1/');
        $this->app['router']->get('/api/v1/query-params', function (Request $request) {
            return response('', 200, ['X-Request-Uri' => $request->getRequestUri()]);
        });

        $uri = '/api/v1/query-params?parameter=forks';
        $this->get($uri)->assertOk()->assertHeader('X-Request-Uri', $uri);
    }

    #[Test]
    public function testPreservesTheServerPathWhenLaravelHasAnExtraPrefix(): void
    {
        $this->app['config']->set('openapi_validator.api_prefix', '/api');
        $this->getOpenApiValidatorBuilder()->fromYaml(<<<'YAML'
            openapi: 3.0.0
            info: {title: Example, version: '1.0'}
            servers:
              - url: /v1
            paths:
              /test:
                get:
                  responses:
                    '200': {description: OK}
            YAML);
        $this->app['router']->get('/api/v1/test', fn () => response('', 200));

        $this->get('/api/v1/test')->assertOk();
    }

    #[Test]
    public function testResponseOnlyValidationUsesTheSameSpecPath(): void
    {
        $this->app['config']->set('openapi_validator.api_prefix', 'api');
        $this->app['router']->get('/api/test', fn () => response('', 204));

        // The spec defines /test, but does not allow a 204 response.
        $this->expectException(NoResponseCode::class);
        $this->withoutRequestValidation()->get('/api/test');
    }

    #[Test]
    #[DataProvider('providePaths')]
    public function testRemovesOnlyOneMatchingPathPrefix(string $prefix, string $uri, string $expected): void
    {
        $this->app['config']->set('openapi_validator.api_prefix', $prefix);

        $address = $this->withoutRequestValidation()->validateRequest(Request::create($uri));

        $this->assertSame($expected, $address->path());
    }

    public static function providePaths(): array
    {
        return [
            'no prefix' => ['', '/api/test', '/api/test'],
            'prefix alone' => ['api', '/api', '/'],
            'whole segments only' => ['/api', '/apiary/test', '/apiary/test'],
            'repeated segment' => ['/api', '/api/api/test', '/api/test'],
            'encoded parameter' => ['/api', '/api/params/a%2Fb', '/params/a%2Fb'],
        ];
    }
}
