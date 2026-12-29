<?php

namespace Kirschbaum\OpenApiValidator\Tests;

use Illuminate\Http\UploadedFile;
use Kirschbaum\OpenApiValidator\ValidatesOpenApiSpec;
use League\OpenAPIValidation\PSR7\Exception\NoResponseCode;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class ValidatesHttpCallsTest extends TestCase
{
    use ValidatesOpenApiSpec;

    protected $responseCodesToSkip;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('openapi_validator.spec_path', __DIR__.'/fixtures/http-calls.yml');
    }

    #[Test]
    public function testFollowsRedirectsAndReturnsTheFinalResponse(): void
    {
        $this->app['router']->get('/old', fn () => redirect('/new'));
        $this->app['router']->get('/new', fn () => response('arrived'));

        $this->followingRedirects()->get('/old')->assertOk()->assertSee('arrived');
    }

    #[Test]
    public function testValidatesTheResponseARedirectLeadsTo(): void
    {
        $this->app['router']->get('/old', fn () => redirect('/new'));
        $this->app['router']->get('/new', fn () => response('', 202));

        $this->expectException(NoResponseCode::class);
        $this->followingRedirects()->get('/old');
    }

    #[Test]
    public function testValidatesTheRedirectItself(): void
    {
        $this->app['router']->get('/old', fn () => redirect('/new', 301));
        $this->app['router']->get('/new', fn () => response('arrived'));

        $this->expectException(NoResponseCode::class);
        $this->followingRedirects()->get('/old');
    }

    #[Test]
    #[TestWith(['post'])]
    #[TestWith(['patch'])]
    public function testValidatesUrlEncodedFormFields(string $method): void
    {
        $this->app['router']->{$method}('/form', fn () => request('name'));

        $this->{$method}('/form', ['name' => 'Taylor', 'age' => 30, 'born' => now()])->assertOk()->assertSee('Taylor');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage("Required property 'name' must be present");
        $this->expectOutputRegex('/Key: name/');
        $this->{$method}('/form', ['age' => 30, 'born' => now()]);
    }

    #[Test]
    public function testValidatesNestedFormFields(): void
    {
        $this->app['router']->post('/form', fn () => request('name'));
        $form = ['name' => 'Taylor', 'born' => '1986'];

        $this->post('/form', $form + ['scores' => [1, 2]])->assertOk();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Key: scores -> 1');
        $this->post('/form', $form + ['scores' => [1, 'high']]);
    }

    #[Test]
    public function testValidatesTheQueryOfANestedForm(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('argument "page" is invalid');
        $this->post('/form?page=first', ['name' => 'Taylor', 'born' => '1986', 'scores' => [1]]);
    }

    #[Test]
    public function testValidatesFormsWithACharset(): void
    {
        $this->app['router']->post('/form', fn () => response('ok'));
        $server = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded; charset=UTF-8'];

        $this->call('POST', '/form', [], [], [], $server, 'name=Taylor&born=1986')->assertOk();
        $this->call('POST', '/form', ['name' => 'Taylor', 'born' => '1986'], [], [], $server)->assertOk();
    }

    #[Test]
    #[DataProvider('provideUploads')]
    public function testValidatesUploads(string $method, array $headers): void
    {
        $this->app['router']->{$method}('/upload', fn () => request('name'));
        $file = UploadedFile::fake()->create('a.txt', 1);

        $this->{$method}('/upload', ['name' => 'Taylor', 'file' => $file], $headers)->assertOk()->assertSee('Taylor');

        $this->expectException(AssertionFailedError::class);
        $this->expectOutputRegex("/Required property 'name' must be present/");
        $this->{$method}('/upload', ['file' => $file], $headers);
    }

    public static function provideUploads(): array
    {
        return [
            'post' => ['post', []],
            'patch' => ['patch', []],
            'explicit multipart header' => ['post', ['Content-Type' => 'multipart/form-data']],
        ];
    }

    #[Test]
    #[RunInSeparateProcess] // The first handled request turns on method spoofing for the whole process.
    public function testValidatesASpoofedMethod(): void
    {
        $this->app['router']->put('/item', fn () => response('updated'));

        $this->post('/item', ['_method' => 'PUT'])->assertOk()->assertSee('updated');
    }

    #[Test]
    public function testStreamedContentIsStillReadableAndProducedOnce(): void
    {
        $runs = 0;
        $this->app['router']->get('/stream', function () use (&$runs) {
            return response()->stream(function () use (&$runs) {
                $runs++;
                echo 'streamed';
            }, 200, ['Content-Type' => 'text/plain']);
        });

        $this->get('/stream')->assertStreamedContent('streamed');
        $this->assertSame(1, $runs);
    }

    #[Test]
    public function testSkippingAnArrayOfResponseCodesKeepsTheDefaultSkips(): void
    {
        $this->app['router']->get('/new', fn () => response('', (int) request('status')));
        $this->skipResponseCode([202, 404]);
        $this->skipResponseCode(205);

        $this->get('/new?status=202')->assertStatus(202);
        $this->get('/new?status=500')->assertStatus(500);

        $this->expectException(NoResponseCode::class);
        $this->get('/new?status=203');
    }

    #[Test]
    public function testSkippingAResponseCodeAddsToTheProperty(): void
    {
        $this->responseCodesToSkip = [202];
        $this->app['router']->get('/new', fn () => response('', (int) request('status')));
        $this->skipResponseCode(203);

        $this->get('/new?status=202')->assertStatus(202);
        $this->get('/new?status=203')->assertStatus(203);

        $this->expectException(NoResponseCode::class);
        $this->get('/new?status=500');
    }

    #[Test]
    public function testAnEmptyListOfResponseCodesToSkipValidatesEveryResponse(): void
    {
        $this->responseCodesToSkip = [];
        $this->app['router']->get('/new', fn () => response('', 500));

        $this->expectException(NoResponseCode::class);
        $this->get('/new');
    }

    #[Test]
    public function testSkippingAResponseDoesNotCarryOverWhenTheRequestIsInvalid(): void
    {
        $this->app['router']->get('/new', fn () => response('', 202));

        try {
            $this->withoutResponseValidation()->get('/new?page=first');
            $this->fail('The invalid query parameter was not reported.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("expected to be 'integer'", $e->getMessage());
        }

        $this->expectException(NoResponseCode::class);
        $this->get('/new');
    }
}
