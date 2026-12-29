<?php

namespace Kirschbaum\OpenApiValidator;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\Concerns\MakesHttpRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Kirschbaum\OpenApiValidator\Exceptions\UnknownParserForFileTypeException;
use Kirschbaum\OpenApiValidator\Exceptions\UnknownSpecFileTypeException;
use League\OpenAPIValidation\PSR7\Exception\Validation\AddressValidationFailed;
use League\OpenAPIValidation\PSR7\Exception\Validation\InvalidBody;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\SpecFinder;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use League\OpenAPIValidation\PSR7\Validators\PathValidator;
use League\OpenAPIValidation\PSR7\Validators\QueryArgumentsValidator;
use League\OpenAPIValidation\PSR7\Validators\SecurityValidator;
use League\OpenAPIValidation\PSR7\Validators\ValidatorChain;
use League\OpenAPIValidation\Schema\Exception\SchemaMismatch;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase as PHPunit;
use Psr\Http\Message\ServerRequestInterface;
use Stringable;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

trait ValidatesOpenApiSpec
{
    use MakesHttpRequests;

    protected $openApiValidatorBuilder;

    private $psr7Factory;

    private $skipRequestValidation = false;

    private $skipResponseValidation = false;

    /**
     * Gets the open api validator builder.
     *
     * @return ValidatorBuilder
     */
    public function getOpenApiValidatorBuilder(): ValidatorBuilder
    {
        if (! isset($this->openApiValidatorBuilder)) {
            $specType = $this->getSpecFileType();

            if (! in_array($specType, ['json', 'yaml'])) {
                throw new UnknownParserForFileTypeException("Unknown parser for file type {$specType}");
            }

            $this->openApiValidatorBuilder = (new ValidatorBuilder())->setSchemaFactory(
                new SpecSchemaFactory($this->getOpenApiSpecPath(), $specType)
            );
        }

        return $this->openApiValidatorBuilder;
    }

    /**
     * Call the given URI and return the Response.
     *
     * @param  string  $method
     * @param  string  $uri
     * @param  array  $parameters
     * @param  array  $cookies
     * @param  array  $files
     * @param  array  $server
     * @param  string|null  $content
     *
     * @return \Illuminate\Testing\TestResponse
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $kernel = $this->app->make(HttpKernel::class);

        $files = array_merge($files, $this->extractFilesFromDataArray($parameters));

        $symfonyRequest = SymfonyRequest::create(
            $this->prepareUrlForRequest($uri),
            $method,
            $parameters,
            $cookies,
            $files,
            array_replace($this->serverVariables, $server),
            $content
        );

        $request = Request::createFromBase($symfonyRequest);

        // The kernel only turns this on once it handles a request, but we validate before that.
        $request->enableHttpMethodParameterOverride();

        try {
            $address = $this->validateRequest($request);

            $response = $kernel->handle($request);

            $kernel->terminate($request, $response);

            $this->validateResponse($address, $response);
        } finally {
            $this->skipResponseValidation = false;
        }

        if ($this->followRedirects) {
            $response = $this->followRedirects($response);
        }

        return $this->createTestResponse($response, $request);
    }

    /**
     * Skips validating both the request and response on the next request.
     */
    public function withoutValidation(): self
    {
        $this->skipRequestValidation = true;
        $this->skipResponseValidation = true;

        return $this;
    }

    /**
     * Skips validating the request on the next request.
     */
    public function withoutRequestValidation(): self
    {
        $this->skipRequestValidation = true;

        return $this;
    }

    /**
     * Skips validating the response on the next request.
     */
    public function withoutResponseValidation(): self
    {
        $this->skipResponseValidation = true;

        return $this;
    }

    /**
     * Skips the given response codes from response validation.
     * @param mixed $responseCodes
     * @return self
     */
    public function skipResponseCode(...$responseCodes)
    {
        $this->responseCodesToSkip = array_merge($this->responseCodesToSkip ?? ['5\d\d'], Arr::flatten($responseCodes));

        return $this;
    }

    /**
     * Gets the regex to check which response codes to skip validation on.
     */
    protected function getResponseCodesToSkipRegex(): string
    {
        $codes = $this->responseCodesToSkip ?? ['5\d\d'];

        if (! $codes) {
            return '/(?!)/'; // Matches nothing, whereas an empty regex matches every code.
        }

        return '/' . implode('|', array_map(function ($code) {
            return "({$code})";
        }, $codes)) . '/';
    }

    /**
     * Checks if we should skip validating this response (it's a 500, etc)
     */
    protected function shouldSkipResponseValidation(SymfonyResponse $response): bool
    {
        if ($this->skipResponseValidation) {
            $this->skipResponseValidation = false;

            return true;
        }

        return preg_match($this->getResponseCodesToSkipRegex(), $response->getStatusCode()) === 1;
    }

    /**
     * Checks if we should skip validating this request.
     */
    protected function shouldSkipRequestValidation(): bool
    {
        if ($this->skipRequestValidation) {
            $this->skipRequestValidation = false;

            return true;
        }

        return false;
    }

    /**
     * Gets the path or URL of the OpenAPI spec.
     */
    protected function getOpenApiSpecPath(): string
    {
        return config('openapi_validator.spec_path');
    }

    /**
     * Gets the spec file type (json/yaml).
     *
     * @throws UnknownSpecFileTypeException
     */
    protected function getSpecFileType(): string
    {
        $type = strtolower(Str::afterLast($this->getOpenApiSpecPath(), '.'));

        if ($type === 'yml') {
            return 'yaml';
        }

        if (! $type || ! in_array($type, ['json', 'yaml'])) {
            throw new UnknownSpecFileTypeException("Expected json or yaml type OpenAPI spec, got {$type}");
        }

        return $type;
    }

    /**
     * Gets the authenticated request (for spoofing auth).
     *
     * NOTE: Override this to support spoofing other authentication mechanisms, if necessary.
     */
    protected function getAuthenticatedRequest(SymfonyRequest $request): SymfonyRequest
    {
        if ($request->headers->has('Authorization')) {
            return $request;
        }

        // Spoofing when authentication headers are not present.
        $authenticatedRequest = clone $request;
        $authenticatedRequest->headers->set('Authorization', 'Bearer token');
        
        return $authenticatedRequest;
    }

    /**
     * Validates an HTTP Request
     */
    protected function validateRequest(SymfonyRequest $request): OperationAddress
    {
        if ($this->shouldSkipRequestValidation()) {
            $psr7Request = $this->createOpenApiRequest($request);

            return new OperationAddress($psr7Request->getUri()->getPath(), strtolower($request->getMethod()));
        }

        $authenticatedRequest = $this->getAuthenticatedRequest($request);

        try {
            return $this->validateOpenApiRequest($this->createOpenApiRequest($authenticatedRequest), $request);
        } catch (AddressValidationFailed $e) {
            $this->handleAddressValidationFailed($e, $request->getContent());
        }
    }

    /**
     * Validates an HTTP Response
     */
    protected function validateResponse(OperationAddress $address, SymfonyResponse $response): void
    {
        if ($this->shouldSkipResponseValidation($response)) {
            return;
        }

        // A streamed response only sends its content once, so read a clone and let the test replay the result.
        $psr7Response = $this->getPsr7Factory()->createResponse(clone $response);

        if ($response instanceof StreamedResponse) {
            $content = (string) $psr7Response->getBody();
            $response->setCallback(function () use ($content) {
                echo $content;
            });
        }

        try {
            $this->getOpenApiValidatorBuilder()
                ->getResponseValidator()
                ->validate($address, $psr7Response);
        } catch (AddressValidationFailed $e) {
            $this->handleAddressValidationFailed($e, $response->getContent());
        }
    }

    /**
     * Handles pretty-printing a validation error.
     *
     * @param AddressValidationFailed $exception
     * @param mixed $content
     *
     * @return void
     */
    private function handleAddressValidationFailed(AddressValidationFailed $exception, $content = null): void
    {
        $previous = $exception->getPrevious();

        if ($previous && $previous instanceof \League\OpenAPIValidation\Schema\Exception\KeywordMismatch) {
            print_r(PHP_EOL . json_encode(is_string($content) ? json_decode($content) : $content, JSON_PRETTY_PRINT) . PHP_EOL);
            print_r($previous->getMessage() . PHP_EOL);
            print_r('Key: ' . implode(' -> ', $previous->dataBreadCrumb()->buildChain()));
        }

        $reason = $exception;

        while ($reason->getPrevious()) {
            $reason = $reason->getPrevious();
        }

        $message = $exception->getMessage();

        if ($reason !== $exception) {
            $message .= PHP_EOL . $reason->getMessage();
        }

        if ($reason instanceof SchemaMismatch && $reason->dataBreadCrumb()) {
            $message .= PHP_EOL . 'Key: ' . implode(' -> ', $reason->dataBreadCrumb()->buildChain());
        }

        PHPUnit::fail($message);
    }

    /**
     * Match the spec path without changing the request dispatched to Laravel.
     */
    private function createOpenApiRequest(SymfonyRequest $request): ServerRequestInterface
    {
        $psr7Request = $this->getPsr7Factory()->createRequest($request);

        if ($this->isFormWithoutRawBody($request)) {
            $psr7Request = $this->addFormBody($psr7Request, $request);
        }

        $prefix = '/' . trim((string) config('openapi_validator.api_prefix'), '/');

        if ($prefix === '/') {
            return $psr7Request;
        }

        $uri = $psr7Request->getUri();
        $path = $uri->getPath();

        if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
            $specPath = substr($path, strlen($prefix)) ?: '/';

            return $psr7Request->withUri($uri->withPath($specPath));
        }

        return $psr7Request;
    }

    /**
     * Laravel's post(), put() and patch() helpers pass form fields and files without a raw body.
     */
    private function isFormWithoutRawBody(SymfonyRequest $request): bool
    {
        if ($request->getContent() !== '') {
            return false;
        }

        $contentType = $request->headers->get('Content-Type');

        // PATCH is the one method Symfony doesn't give a default form content type.
        return $contentType === null
            ? $request->request->count() + $request->files->count() > 0
            : Str::startsWith($contentType, 'application/x-www-form-urlencoded');
    }

    /**
     * Describes the form the way a real client would send it, which is what the validator reads.
     */
    private function addFormBody(ServerRequestInterface $psr7Request, SymfonyRequest $request): ServerRequestInterface
    {
        $fields = $request->request->all();

        array_walk_recursive($fields, function (&$value) {
            $value = $value instanceof Stringable ? (string) $value : $value;
        });

        $psr7Request = $psr7Request->withParsedBody($fields);

        if ($request->files->count() > 0) {
            return $psr7Request->withHeader('Content-Type', 'multipart/form-data');
        }

        return $psr7Request
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody((new Psr17Factory())->createStream(http_build_query($fields)));
    }

    /**
     * Rechecks a form the validator rejects using the original field types, followed by the checks it skipped.
     */
    private function validateOpenApiRequest(ServerRequestInterface $psr7Request, SymfonyRequest $request): OperationAddress
    {
        $validator = $this->getOpenApiValidatorBuilder()->getRequestValidator();

        try {
            return $validator->validate($psr7Request);
        } catch (InvalidBody $e) {
            $finder = new SpecFinder($validator->getSchema());
            $contentType = 'application/x-www-form-urlencoded';
            $formSpec = $finder->findBodySpec($e->getAddress())[$contentType] ?? null;

            if (! $formSpec || $request->files->count() > 0 || ! $this->isFormWithoutRawBody($request)) {
                throw $e;
            }

            (new ValidatorChain(
                new FormValidator($formSpec, $contentType, $psr7Request->getParsedBody()),
                new QueryArgumentsValidator($finder),
                new PathValidator($finder),
                new SecurityValidator($finder)
            ))->validate($e->getAddress(), $psr7Request);

            return $e->getAddress();
        }
    }

    /**
     * Gets the PSR 7 factory.
     */
    private function getPsr7Factory(): PsrHttpFactory
    {
        if (! isset($this->psr7Factory)) {
            $psr17Factory = new Psr17Factory();
            $this->psr7Factory = new PsrHttpFactory($psr17Factory, $psr17Factory, $psr17Factory, $psr17Factory);
        }

        return $this->psr7Factory;
    }
}
