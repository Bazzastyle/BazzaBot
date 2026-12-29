<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Config;

use Bazzastyle\BazzaBot\Exception\ConfigException;

/**
 * Immutable, typed accessor over a flat key/value configuration array
 * (as produced by Env::load()). Real environment variables (getenv/$_ENV)
 * always take precedence over the .env file, so deploys can override
 * secrets without touching the file.
 */
final class Config
{
    /**
     * @param array<string, mixed> $data Flat key/value configuration (as produced by Env::load()).
     */
    public function __construct(private readonly array $data)
    {
    }

    /**
     * Creates a Config from a .env file.
     *
     * @param string $path Path to the .env file.
     * @return self Configuration backed by the file.
     * @throws ConfigException If the file is missing or unreadable.
     */
    public static function fromEnvFile(string $path): self
    {
        return new self(Env::load($path));
    }

    /**
     * Returns a raw configuration value.
     *
     * A real environment variable (getenv) takes precedence over the .env data.
     *
     * @param string $key Configuration key.
     * @param mixed $default Value returned when the key is not defined anywhere.
     * @return mixed The raw value, or $default.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $envValue = getenv($key);
        if ($envValue !== false) {
            return $envValue;
        }

        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    /**
     * Tells whether a key is defined, either as an environment variable or in the loaded data.
     *
     * @param string $key Configuration key.
     * @return bool True if the key is defined.
     */
    public function has(string $key): bool
    {
        return getenv($key) !== false || array_key_exists($key, $this->data);
    }

    /**
     * Returns a value cast to string, or $default (also cast) when the key is not defined.
     *
     * @param string $key Configuration key.
     * @param string|null $default Value used when the key is not defined.
     * @return ($default is string ? string : string|null) The value as a string; null only when both the value and the default are null.
     */
    public function getString(string $key, ?string $default = null): ?string
    {
        $value = $this->get($key, $default);

        return $value === null ? null : (string) $value;
    }

    /**
     * Returns a value cast to int.
     *
     * @param string $key Configuration key.
     * @param int|null $default Value used when the key is missing or empty.
     * @return ($default is int ? int : int|null) The value as an int, or $default when the key is missing, null or an empty string.
     */
    public function getInt(string $key, ?int $default = null): ?int
    {
        $value = $this->get($key, $default);

        return $value === null || $value === '' ? $default : (int) $value;
    }

    /**
     * Returns a value as a boolean ("1", "true", "on", "yes" are true).
     *
     * @param string $key Configuration key.
     * @param bool $default Value used when the key is missing or empty.
     * @return bool $default when the key is missing, null or an empty string.
     */
    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->get($key);
        if ($value === null || $value === '') {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Returns a value that must be present, for secrets and credentials.
     *
     * @param string $key Configuration key.
     * @return mixed The raw, non-empty value.
     * @throws ConfigException If the key is missing or empty (never falls back to a default).
     */
    public function require(string $key): mixed
    {
        $value = $this->get($key);
        if ($value === null || $value === '') {
            throw new ConfigException(sprintf('Missing required configuration key: "%s"', $key));
        }

        return $value;
    }
}
