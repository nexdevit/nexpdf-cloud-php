<?php

declare(strict_types=1);

namespace Nexdevit\NexPdfCloud;

/** A successful answer: the output file and its metadata. */
final class Result
{
    public function __construct(
        /** The response body (the output file). */
        public readonly string $bytes,
        /** The `Content-Type` header. */
        public readonly string $contentType,
        /** Units charged (`x-nexpdf-units`), 0 when absent. */
        public readonly int $units,
        /** The `x-request-id` header. */
        public readonly ?string $requestId,
        /** The HTTP status of the answer. */
        public readonly int $status = 200,
    ) {
    }

    /** Writes the bytes to a file and returns the path. */
    public function save(string $path): string
    {
        if (file_put_contents($path, $this->bytes) === false) {
            throw new NexPdfCloudException(0, 'invalid_request', "cannot write the file {$path}");
        }
        return $path;
    }

    /** The body as text (Markdown, HTML and JSON outputs are UTF-8). */
    public function text(): string
    {
        return $this->bytes;
    }
}
