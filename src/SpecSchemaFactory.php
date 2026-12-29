<?php

namespace Kirschbaum\OpenApiValidator;

use cebe\openapi\Reader;
use cebe\openapi\spec\OpenApi;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\OpenAPIValidation\PSR7\CacheableSchemaFactory;

/**
 * Parses each spec once per process, because the validator builder asks for it on every request and response.
 * A changed spec file is parsed again, but changes to files it references or to a URL are not noticed.
 *
 * @internal
 */
final class SpecSchemaFactory implements CacheableSchemaFactory
{
    /** @var array<string, OpenApi> */
    private static $schemas = [];

    private $location;

    private $type;

    private $isUrl;

    public function __construct(string $location, string $type)
    {
        $this->isUrl = Str::startsWith($location, ['http://', 'https://']);

        if (! $this->isUrl && ! is_file($location)) {
            throw new InvalidArgumentException("The OpenAPI spec file \"{$location}\" does not exist.");
        }

        $this->location = $this->isUrl ? $location : realpath($location);
        $this->type = $type;
    }

    public function createSchema(): OpenApi
    {
        return self::$schemas[$this->version()] ??= $this->type === 'json'
            ? Reader::readFromJsonFile($this->location)
            : Reader::readFromYamlFile($this->location);
    }

    public function getCacheKey(): string
    {
        return 'openapi_' . crc32($this->location);
    }

    private function version(): string
    {
        if ($this->isUrl) {
            return $this->location;
        }

        clearstatcache(true, $this->location);

        return implode('|', [$this->location, filemtime($this->location), filesize($this->location)]);
    }
}
