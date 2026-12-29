<?php

namespace Kirschbaum\OpenApiValidator\Tests;

use Kirschbaum\OpenApiValidator\SpecSchemaFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

class SpecSchemaFactoryTest extends TestCase
{
    #[Test]
    public function testParsesAFileAgainOnlyAfterItChanges(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'openapi');

        try {
            file_put_contents($path, '{"openapi": "3.0.0", "info": {"title": "First", "version": "1"}, "paths": {}}');
            $first = (new SpecSchemaFactory($path, 'json'))->createSchema();
            $this->assertSame($first, (new SpecSchemaFactory($path, 'json'))->createSchema());

            file_put_contents($path, '{"openapi": "3.0.0", "info": {"title": "Changed", "version": "1"}, "paths": {}}');
            $this->assertSame('Changed', (new SpecSchemaFactory($path, 'json'))->createSchema()->info->title);
        } finally {
            unlink($path);
        }
    }

    #[Test]
    #[DataProvider('provideSpecs')]
    public function testReadsASpecAndItsReferencesFromAUrl(string $file, string $type, string $path): void
    {
        $server = new Process([(new PhpExecutableFinder())->find(), '-S', '127.0.0.1:0', '-t', __DIR__.'/fixtures']);
        $server->start();

        try {
            $server->waitUntil(function ($type, $output) use (&$url) {
                return preg_match('#\((http://127\.0\.0\.1:\d+)\) started#', $output, $matches) && $url = $matches[1];
            });

            $schema = (new SpecSchemaFactory("{$url}/{$file}", $type))->createSchema();
        } finally {
            $server->stop();
        }

        // The server is gone, so this only works without downloading the spec again.
        $this->assertSame($schema, (new SpecSchemaFactory("{$url}/{$file}", $type))->createSchema());

        $this->assertSame('Laravel OpenAPI Validator test', $schema->info->title);
        $this->assertSame('OK', $schema->paths->getPath($path)->get->responses->getResponse('200')->description);
    }

    public static function provideSpecs(): array
    {
        return [
            'json' => ['OpenAPI.json', 'json', '/test'],
            'yaml with a $ref to another file' => ['OpenAPI.yaml', 'yaml', '/private'],
        ];
    }
}
