<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Exception\ConfigException;
use Bazzastyle\BazzaBot\Http\InputFile;
use PHPUnit\Framework\TestCase;

final class InputFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/inputfile-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($this->path, 'hello');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testExposesPathAndDefaultName(): void
    {
        $file = new InputFile($this->path);

        self::assertSame($this->path, $file->getPath());
        self::assertSame(basename($this->path), $file->getFileName());
    }

    public function testCustomNameAndCurlFile(): void
    {
        $curl = (new InputFile($this->path, 'doc.txt'))->toCurlFile();

        self::assertSame($this->path, $curl->getFilename());
        self::assertSame('doc.txt', $curl->getPostFilename());
        self::assertSame('text/plain', $curl->getMimeType());
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('not found or not readable');

        new InputFile($this->path . '.missing');
    }
}
