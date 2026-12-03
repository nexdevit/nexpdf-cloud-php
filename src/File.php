<?php

declare(strict_types=1);

namespace Nexdevit\NexPdfCloud;

/**
 * A file to upload: a path on disk, bytes with a file name, or a URL the server downloads.
 *
 * Wherever a File is accepted, a plain path string is accepted too (a plain string is always a
 * path, never a URL: use {@see File::url()} for those).
 */
final class File
{
    private function __construct(
        public readonly ?string $path,
        public readonly ?string $data,
        public readonly string $name,
        public readonly ?string $url = null,
    ) {
    }

    /** A file on disk; its multipart file name is the path's base name. */
    public static function path(string $path): self
    {
        return new self($path, null, basename($path));
    }

    /** Bytes held in memory, sent under the given file name. */
    public static function bytes(string $bytes, string $name): self
    {
        return new self(null, $bytes, $name);
    }

    /**
     * A file the server downloads from an `http` or `https` URL; it is sent as the text field
     * `<name>_url` (for example `document_url`), not uploaded.
     *
     * @throws NexPdfCloudException code `invalid_request` for any other kind of URL
     */
    public static function url(string $url): self
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);
        if (($scheme !== 'http' && $scheme !== 'https') || !is_string($host) || $host === '') {
            throw new NexPdfCloudException(0, 'invalid_request', "only http and https URLs are accepted: {$url}");
        }
        return new self(null, null, '', $url);
    }

    /** Alias of {@see File::url()}. */
    public static function fromUrl(string $url): self
    {
        return self::url($url);
    }

    /** Alias of {@see File::path()}. */
    public static function fromPath(string $path): self
    {
        return self::path($path);
    }

    /** Alias of {@see File::bytes()}. */
    public static function fromBytes(string $bytes, string $name): self
    {
        return self::bytes($bytes, $name);
    }

    /** A File, or a path string turned into one. */
    public static function of(File|string $file): self
    {
        return $file instanceof self ? $file : self::path($file);
    }

    /**
     * @internal Adds this file to the multipart fields under `$name` (a URL as `<name>_url`).
     *
     * @param array<string, mixed> $fields
     */
    public function addTo(array &$fields, string $name): void
    {
        if ($this->url !== null) {
            $fields[$name . '_url'] = $this->url;
        } else {
            $fields[$name] = $this->toCurl();
        }
    }

    /** @internal The value curl sends for this file. */
    public function toCurl(): \CURLFile|\CURLStringFile
    {
        if ($this->url !== null) {
            throw new NexPdfCloudException(0, 'invalid_request', 'a URL input is sent as a text field, not uploaded');
        }
        if ($this->data !== null) {
            return new \CURLStringFile($this->data, $this->name, 'application/octet-stream');
        }
        if (!is_file($this->path) || !is_readable($this->path)) {
            throw new NexPdfCloudException(0, 'invalid_request', "cannot read the file {$this->path}");
        }
        return new \CURLFile($this->path, 'application/octet-stream', $this->name);
    }
}
