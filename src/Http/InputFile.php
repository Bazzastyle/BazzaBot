<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Http;

use Bazzastyle\BazzaBot\Exception\ConfigException;

/**
 * Wraps a local file path so TelegramClient can detect it and send it as
 * multipart/form-data instead of an inline JSON/urlencoded value.
 */
final class InputFile
{
    private readonly string $path;

    /**
     * @param string $path Path of a local, readable file.
     * @param string|null $fileName Name sent to Telegram; defaults to the basename of $path.
     * @throws ConfigException If the file does not exist or is not readable.
     */
    public function __construct(string $path, private readonly ?string $fileName = null)
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ConfigException(sprintf('InputFile: path not found or not readable: %s', $path));
        }

        $this->path = $path;
    }

    /**
     * Returns the local file path.
     *
     * @return string Absolute or relative path as given to the constructor.
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Returns the file name that will be sent to Telegram.
     *
     * @return string The file name sent to Telegram.
     */
    public function getFileName(): string
    {
        return $this->fileName ?? basename($this->path);
    }

    /**
     * Converts the file into a CURLFile with its detected MIME type, for multipart upload.
     *
     * @return \CURLFile A CURLFile ready to be used as a POST field.
     */
    public function toCurlFile(): \CURLFile
    {
        return new \CURLFile($this->path, mime_content_type($this->path) ?: null, $this->getFileName());
    }
}
