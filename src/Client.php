<?php

declare(strict_types=1);

namespace Nexdevit\NexPdfCloud;

/**
 * Client for the NexPDF Cloud API.
 *
 *     $nexpdf = new Client();                       // reads NEXPDF_API_KEY
 *     $nexpdf->convertToPdf('report.docx')->save('report.pdf');
 */
final class Client
{
    public const VERSION = '1.1.1';
    public const DEFAULT_BASE_URL = 'https://api.nexpdf.dev';

    public readonly string $baseUrl;
    public readonly float $timeout;
    public readonly int $maxRetries;
    private readonly string $apiKey;

    /**
     * @param string|null $apiKey     defaults to the NEXPDF_API_KEY environment variable
     * @param string|null $baseUrl    defaults to NEXPDF_API_BASE, else https://api.nexpdf.dev
     * @param float       $timeout    seconds for the whole request
     * @param int         $maxRetries retries after the first attempt
     *
     * @throws NexPdfCloudException code `missing_api_key` when no key is given or set
     */
    public function __construct(
        ?string $apiKey = null,
        ?string $baseUrl = null,
        float $timeout = 300,
        int $maxRetries = 2,
    ) {
        $apiKey ??= self::env('NEXPDF_API_KEY');
        if ($apiKey === null || $apiKey === '') {
            throw new NexPdfCloudException(0, 'missing_api_key', 'no API key: pass apiKey or set NEXPDF_API_KEY');
        }
        $base = $baseUrl ?? self::env('NEXPDF_API_BASE');
        if ($base === null || $base === '') {
            $base = self::DEFAULT_BASE_URL;
        }
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($base, '/');
        $this->timeout = $timeout;
        $this->maxRetries = max(0, $maxRetries);
    }

    /**
     * Service status (no key needed).
     *
     * @return array{ok: bool, version: string}
     */
    public function health(): array
    {
        $data = self::decodeObject($this->send('GET', '/v1/health', null, false));
        return ['ok' => (bool) ($data['ok'] ?? false), 'version' => (string) ($data['version'] ?? '')];
    }

    /**
     * Runs a pipeline.
     *
     * @param Build|array|\JsonSerializable|object|string $instructions the builder, a plain
     *        array, any JSON-serialisable value, or JSON text
     * @param array<string, File|string> $files field name => file (or path)
     */
    public function build(mixed $instructions, array $files = []): Result
    {
        return $this->send('POST', '/v1/build', self::buildFields($instructions, $files));
    }

    /** Converts Word, Excel, PowerPoint, HTML, images, … to PDF. */
    public function convertToPdf(File|string $document): Result
    {
        return $this->send('POST', '/v1/convert/pdf', self::document($document));
    }

    /** Adds a searchable text layer; `$languages` such as `eng+por`. */
    public function ocr(File|string $document, ?string $languages = null): Result
    {
        $fields = self::document($document);
        if ($languages !== null) {
            $fields['languages'] = $languages;
        }
        return $this->send('POST', '/v1/ocr', $fields);
    }

    /**
     * Joins documents in the given order.
     *
     * @param list<File|string> $documents 2 to 20
     */
    public function merge(array $documents): Result
    {
        $documents = array_values($documents);
        if (count($documents) < 2 || count($documents) > 20) {
            throw new NexPdfCloudException(0, 'invalid_request', 'merge needs 2 to 20 documents, got ' . count($documents));
        }
        $fields = [];
        foreach ($documents as $i => $doc) {
            File::of($doc)->addTo($fields, 'file' . ($i + 1));
        }
        return $this->send('POST', '/v1/merge', $fields);
    }

    /** The document's text as Markdown; read it with `$result->text()`. */
    public function extractMarkdown(File|string $document): Result
    {
        return $this->send('POST', '/v1/extract/markdown', self::document($document));
    }

    /**
     * Edits cells of a workbook.
     *
     * @param array|object|string $edits e.g. `['sheet' => 'Budget', 'edits' => [['cell' => 'C2', 'value' => 6.5]]]`
     */
    public function editXlsx(File|string $document, array|object|string $edits): Result
    {
        $fields = self::document($document);
        $fields['edits'] = is_string($edits) ? $edits : self::encodeJson($edits);
        return $this->send('POST', '/v1/xlsx/edit', $fields);
    }

    /**
     * Applies operations to a Word document.
     *
     * @param array|string $ops a list of operations
     */
    public function editDocx(File|string $document, array|string $ops): Result
    {
        $fields = self::document($document);
        $fields['ops'] = is_string($ops) ? $ops : self::encodeJson(array_values($ops));
        return $this->send('POST', '/v1/docx/edit', $fields);
    }

    /**
     * Splits a PDF into parts; the result is a ZIP holding `part-1.pdf`, `part-2.pdf`, …
     * Give exactly one of `$every` (pages per part) or `$ranges` (0-based, inclusive; negative
     * counts from the end).
     *
     *     $nexpdf->split('a.pdf', every: 2);
     *     $nexpdf->split('a.pdf', ranges: [['start' => 0, 'end' => 0], ['start' => 1, 'end' => -1]]);
     *
     * @param list<array{start:int,end:int}|array{0:int,1:int}>|null $ranges
     *
     * @throws NexPdfCloudException code `invalid_request` (no request sent) unless exactly one is given
     */
    public function split(File|string $document, ?int $every = null, ?array $ranges = null): Result
    {
        if (($every === null) === ($ranges === null)) {
            throw new NexPdfCloudException(0, 'invalid_request', 'split needs exactly one of every or ranges');
        }
        $fields = self::document($document);
        if ($every !== null) {
            $fields['every'] = (string) $every;
        } else {
            $fields['ranges'] = self::encodeJson(array_map(Build::range(...), array_values($ranges)));
        }
        return $this->send('POST', '/v1/split', $fields);
    }

    /**
     * Checks the PDF's signatures. Returns the report: a list of associative arrays (`field`,
     * `signer`, `digest_ok`, `signature_ok`, `covers_whole_document`, `self_signed`, `reason`, …);
     * an unsigned PDF gives an empty list.
     *
     * @return list<array<string, mixed>>
     */
    public function verifySignatures(File|string $document): array
    {
        $r = $this->send('POST', '/v1/verify', self::document($document));
        $data = self::startsWith($r->bytes, '[') ? json_decode($r->bytes, true) : null;
        if (!is_array($data) || !array_is_list($data)) {
            throw new NexPdfCloudException($r->status, "http_{$r->status}", 'the signature report is not a JSON list', $r->requestId);
        }
        return $data;
    }

    /**
     * What a pipeline would cost, without running it (free). Takes the same arguments as
     * {@see Client::build()}.
     *
     * @param Build|array|\JsonSerializable|object|string $instructions
     * @param array<string, File|string> $files field name => file (or path)
     *
     * @return array{units: int, pages: int, operations: list<array{op: string, units: int}>}
     */
    public function estimate(mixed $instructions, array $files = []): array
    {
        return self::decodeObject($this->send('POST', '/v1/estimate', self::buildFields($instructions, $files)));
    }

    /**
     * Starts a pipeline as a background job (same arguments as {@see Client::build()}). Returns
     * the job: `id`, `status` (`queued`, `running`, `succeeded`, `failed`), `created_at`,
     * `units`, …; follow it with {@see Client::waitForJob()} and {@see Client::jobResult()}.
     *
     * @param Build|array|\JsonSerializable|object|string $instructions
     * @param array<string, File|string> $files field name => file (or path)
     *
     * @return array<string, mixed>
     */
    public function createJob(mixed $instructions, array $files = []): array
    {
        return self::decodeObject($this->send('POST', '/v1/jobs', self::buildFields($instructions, $files)));
    }

    /**
     * Runs the same pipeline over several documents as one background job. The instructions read
     * each document as the file `document`; `$files` are shared by every run (a certificate, a
     * cover page, …). Returns the job, whose `items` follow each document. Limits (the API's):
     * at least 2 documents; documents plus shared files at most 24; at most 10 inputs given as URLs.
     *
     * @param Build|array|\JsonSerializable|object|string $instructions
     * @param list<File|string> $documents at least two, sent as `document1`, `document2`, … in order
     * @param array<string, File|string> $files field name => file (or path)
     *
     * @return array<string, mixed>
     *
     * @throws NexPdfCloudException code `invalid_request` (no request sent) when a limit is exceeded
     */
    public function batch(mixed $instructions, array $documents, array $files = []): array
    {
        $documents = array_values($documents);
        $n = count($documents);
        if ($n < 2) {
            throw new NexPdfCloudException(0, 'invalid_request', "batch needs at least two documents, got {$n}");
        }
        if ($n + count($files) > 24) {
            throw new NexPdfCloudException(0, 'invalid_request', "batch takes at most 24 documents and shared files together, got {$n} documents and " . count($files) . ' shared files');
        }
        $urls = 0;
        foreach ([...$documents, ...array_values($files)] as $f) {
            if (File::of($f)->url !== null) {
                $urls++;
            }
        }
        if ($urls > 10) {
            throw new NexPdfCloudException(0, 'invalid_request', "batch takes at most 10 inputs given as URLs, got {$urls}");
        }
        $fields = [];
        foreach ($documents as $i => $doc) {
            File::of($doc)->addTo($fields, 'document' . ($i + 1));
        }
        return self::decodeObject($this->send('POST', '/v1/batch', self::buildFields($instructions, $files, $fields)));
    }

    /**
     * A job's current state.
     *
     * @return array<string, mixed>
     */
    public function getJob(string $id): array
    {
        return self::decodeObject($this->send('GET', '/v1/jobs/' . rawurlencode($id), null));
    }

    /**
     * Waits for a job to succeed (and returns it) or fail. Each poll goes through the normal
     * request path (with its retries); a poll that still fails with a retryable error
     * (`rate_limited`, `concurrency_limited`, `busy`, `unavailable`, `network`) counts as "not
     * finished yet". The delay starts at `$intervalMs` and grows 1.5x after each poll up to 5x
     * `$intervalMs`; a longer `Retry-After` is waited instead (at most 30 s); no wait goes past
     * the deadline, and the job is polled once more at the deadline before giving up.
     *
     * @return array<string, mixed>
     *
     * @throws NexPdfCloudException status 422 with the job's error code (`processing_failed` when
     *         it has none) when the job failed; status 0, code `timeout` when `$timeoutMs` passes
     *         first; any non-retryable error of a poll (401, 404, `quota_exceeded`, ...)
     */
    public function waitForJob(string $id, int $intervalMs = 2000, int $timeoutMs = 900000): array
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        $base = max(0, $intervalMs) / 1000;
        $delay = $base;
        $last = null;
        while (true) {
            $retryAfter = null;
            try {
                $job = $this->getJob($id);
                $last = null;
                $status = $job['status'] ?? null;
                if ($status === 'succeeded') {
                    return $job;
                }
                if ($status === 'failed') {
                    $error = is_array($job['error'] ?? null) ? $job['error'] : [];
                    $code = $error['code'] ?? null;
                    $message = $error['message'] ?? null;
                    throw new NexPdfCloudException(
                        422,
                        is_string($code) && $code !== '' ? $code : 'processing_failed',
                        is_string($message) && $message !== '' ? $message : 'the job failed',
                        '',
                    );
                }
            } catch (NexPdfCloudException $e) {
                if ($e->status === 422 || !self::retryable($e, false, false)) {
                    throw $e;
                }
                $last = $e;
                $retryAfter = $e->retryAfter;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new NexPdfCloudException(
                    0,
                    'timeout',
                    "the job {$id} did not finish in {$timeoutMs} ms" . ($last !== null ? " (last error: {$last->errorCode}: {$last->getMessage()})" : ''),
                );
            }
            $wait = $delay;
            if ($retryAfter !== null && $retryAfter > $wait) {
                $wait = min($retryAfter, 30);
            }
            $wait = min($wait, $left);
            if ($wait > 0) {
                usleep((int) round($wait * 1_000_000));
            }
            $delay = min($delay * 1.5, $base * 5);
        }
    }

    /** The output file of a job that has succeeded. */
    public function jobResult(string $id): Result
    {
        return $this->send('GET', '/v1/jobs/' . rawurlencode($id) . '/result', null);
    }

    /** Deletes a job and its output. */
    public function deleteJob(string $id): void
    {
        $this->send('DELETE', '/v1/jobs/' . rawurlencode($id), null);
    }

    /**
     * A temporary link to view the document in a browser.
     *
     * @param int|null  $expiresIn seconds until the link expires (server default when null)
     * @param bool|null $download  whether the viewer offers a download button
     *
     * @return array{id: string, url: string, expires_at: int, pages: int}
     */
    public function createViewer(File|string $document, ?int $expiresIn = null, ?bool $download = null): array
    {
        $fields = self::document($document);
        if ($expiresIn !== null) {
            $fields['expires_in'] = (string) $expiresIn;
        }
        if ($download !== null) {
            $fields['download'] = $download ? 'true' : 'false';
        }
        return self::decodeObject($this->send('POST', '/v1/viewer', $fields));
    }

    /** Ends a viewer link before it expires. */
    public function deleteViewer(string $id): void
    {
        $this->send('DELETE', '/v1/viewer/' . rawurlencode($id), null);
    }

    /**
     * Step 1 of signing with a key you hold (smart card, token, HSM, KMS). Sign the base64-decoded
     * `to_be_signed` and pass the signature to {@see Client::completeSignature()}.
     *
     * `to_be_signed` is base64 text: decode it (`base64_decode`) to the DER bytes of the CMS signed
     * attributes (first byte 0x31), exactly what the signature is made over. `to_be_signed_sha256`
     * is the lower-case hex SHA-256 of those decoded bytes (for signers that take a digest).
     * Always sign with SHA-256 (also for P-384). RSA: PKCS#1 v1.5 (PSS is not accepted); with
     * `openssl_sign($tbs, $sig, $key, OPENSSL_ALGO_SHA256)` the result is exactly that. ECDSA:
     * `openssl_sign()` returns ASN.1 DER, which is accepted (so is raw r||s, 64 bytes for P-256, 96
     * for P-384). Never sign the base64 text or the hex digest. With phpseclib use the SHA-256
     * hash and PKCS#1 v1.5 padding for RSA. A KMS or PKCS#11 token: hash-and-sign mechanisms
     * (`CKM_SHA256_RSA_PKCS`, `CKM_ECDSA_SHA256`, KMS `RAW` message type) take the decoded bytes;
     * raw digest mechanisms take the digest (RSA also needs the SHA-256 `DigestInfo` prefix).
     * The prepared signature expires after `$expiresIn` seconds (60 to 86400, default 3600).
     *
     * @param File|string               $certificate the signer certificate (PEM or DER)
     * @param array|object|string|null  $options     the signature's options (`name`, `reason`,
     *        `location`, `contact`, `field`, `appearance`, `level`, `policy`,
     *        `timestamp_authority`; snake_case keys, sent as given), or their JSON text
     * @param int|null                  $expiresIn   seconds until the prepared signature expires
     *
     * @return array{id: string, to_be_signed: string, to_be_signed_sha256: string, expires_at: int, level: string, policy: ?string}
     */
    public function prepareSignature(
        File|string $document,
        File|string $certificate,
        array|object|string|null $options = null,
        ?int $expiresIn = null,
    ): array {
        $fields = self::document($document);
        File::of($certificate)->addTo($fields, 'certificate');
        if ($options !== null) {
            $fields['options'] = is_string($options) ? $options : self::encodeJson(is_array($options) ? (object) $options : $options);
        }
        if ($expiresIn !== null) {
            $fields['expires_in'] = (string) $expiresIn;
        }
        return self::decodeObject($this->send('POST', '/v1/sign/prepare', $fields));
    }

    /**
     * Step 2: the signed PDF, from the signature over the prepared signature's decoded
     * `to_be_signed`. Pass the raw signature bytes (for example the `$sig` of `openssl_sign()`):
     * this method base64-encodes them, do not do it yourself. A signature that does not verify
     * with the certificate is refused with `422 processing_failed` and the prepared signature is
     * kept, so you can send a corrected one.
     */
    public function completeSignature(string $id, string $sigBytes): Result
    {
        return $this->send('POST', '/v1/sign/complete', ['id' => $id, 'signature' => base64_encode($sigBytes)]);
    }

    /** Drops a prepared signature before it expires. */
    public function deleteSignature(string $id): void
    {
        $this->send('DELETE', '/v1/sign/' . rawurlencode($id), null);
    }

    /**
     * Extracts structured data that follows a JSON Schema (its top level an object). Returns the
     * data itself (decoded JSON, associative arrays).
     *
     * @param array|object|string $schema the JSON Schema, or its JSON text
     */
    public function aiExtract(File|string $document, array|object|string $schema, ?string $prompt = null): mixed
    {
        $fields = self::document($document);
        $fields['schema'] = is_string($schema) ? $schema : self::encodeJson($schema);
        if ($prompt !== null) {
            $fields['prompt'] = $prompt;
        }
        $data = self::decodeObject($this->send('POST', '/v1/ai/extract', $fields));
        return $data['data'] ?? null;
    }

    /**
     * Picks the label that fits the document best.
     *
     * @param list<string|array{name: string, description?: string}>|string $labels the labels, or
     *        their JSON text
     *
     * @return array{label: string, reason: string}
     */
    public function aiClassify(File|string $document, array|string $labels, ?string $prompt = null): array
    {
        $fields = self::document($document);
        $fields['labels'] = is_string($labels) ? $labels : self::encodeJson(array_values($labels));
        if ($prompt !== null) {
            $fields['prompt'] = $prompt;
        }
        return self::decodeObject($this->send('POST', '/v1/ai/classify', $fields));
    }

    /** @internal JSON text as the API expects it (6.0 stays 6.0, no escaped slashes). */
    public static function encodeJson(mixed $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (\JsonException $e) {
            throw new NexPdfCloudException(0, 'invalid_request', 'cannot encode JSON: ' . $e->getMessage(), null, null, $e);
        }
    }

    /** @return array<string, mixed> */
    private static function document(File|string $document): array
    {
        $fields = [];
        File::of($document)->addTo($fields, 'document');
        return $fields;
    }

    /**
     * @param array<string, File|string> $files
     * @param array<string, mixed>        $fields fields sent first
     *
     * @return array<string, mixed>
     */
    private static function buildFields(mixed $instructions, array $files, array $fields = []): array
    {
        foreach ($files as $name => $file) {
            File::of($file)->addTo($fields, (string) $name);
        }
        $fields['instructions'] = is_string($instructions) ? $instructions : self::encodeJson($instructions);
        return $fields;
    }

    /** @return array<string, mixed> */
    private static function decodeObject(Result $r): array
    {
        $data = self::startsWith($r->bytes, '{') ? json_decode($r->bytes, true) : null;
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new NexPdfCloudException($r->status, "http_{$r->status}", 'the answer is not a JSON object', $r->requestId);
        }
        return $data;
    }

    private static function env(string $name): ?string
    {
        $v = getenv($name);
        if ($v === false) {
            $v = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }
        return is_string($v) ? $v : null;
    }

    private static function startsWith(string $body, string $char): bool
    {
        return substr(ltrim($body, " \t\r\n"), 0, 1) === $char;
    }

    /** A random UUID v4. */
    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    /**
     * The API's multipart limits, checked before any request: field names of letters, digits, `_`,
     * `-` and `.` (1 to 64 characters), at most 25 fields, at most 10 URL inputs (`<name>_url`).
     *
     * @param array<string, mixed> $fields
     */
    private static function checkFields(array $fields): void
    {
        if (count($fields) > 25) {
            throw new NexPdfCloudException(0, 'invalid_request', 'a request takes at most 25 fields (files, URLs and text together), got ' . count($fields));
        }
        $urls = 0;
        foreach (array_keys($fields) as $name) {
            $name = (string) $name;
            if ($name === '' || strlen($name) > 64 || preg_match('/^[A-Za-z0-9_.-]+$/', $name) !== 1) {
                throw new NexPdfCloudException(0, 'invalid_request', "invalid field name \"{$name}\": use 1 to 64 letters, digits, _, - or .");
            }
            if (str_ends_with($name, '_url')) {
                $urls++;
            }
        }
        if ($urls > 10) {
            throw new NexPdfCloudException(0, 'invalid_request', "a request takes at most 10 inputs given as URLs, got {$urls}");
        }
    }

    /**
     * Sends a request, retrying what may be resent: answers that mean "not done, try later" (any
     * method), and transport failures (GET and DELETE always; POST only when the failure happened
     * before the request could have been sent). Every POST carries one `Idempotency-Key` for the
     * whole call.
     *
     * @param array<string, mixed>|null $fields
     */
    private function send(string $method, string $path, ?array $fields, bool $auth = true): Result
    {
        $post = $method === 'POST';
        if ($fields !== null) {
            self::checkFields($fields);
        }
        $key = $post ? self::uuid() : null;
        $attempt = 0;
        while (true) {
            $beforeSend = false;
            try {
                return $this->once($method, $path, $fields, $auth, $key, $beforeSend);
            } catch (NexPdfCloudException $e) {
                if ($attempt >= $this->maxRetries || !self::retryable($e, $post, $beforeSend)) {
                    throw $e;
                }
                $wait = $e->retryAfter !== null ? min($e->retryAfter, 30) : 0.5 * (2 ** $attempt);
                if ($wait > 0) {
                    usleep((int) round($wait * 1_000_000));
                }
                $attempt++;
            }
        }
    }

    /** Whether the failure may be retried ($beforeSend: a transport failure known to precede the send). */
    private static function retryable(NexPdfCloudException $e, bool $post, bool $beforeSend): bool
    {
        if ($e->status === 0) {
            return $e->errorCode === 'network' && (!$post || $beforeSend);
        }
        if ($e->status === 429) {
            return $e->errorCode === 'rate_limited' || $e->errorCode === 'concurrency_limited';
        }
        if ($e->status === 503) {
            return $e->errorCode === 'busy' || $e->errorCode === 'unavailable' || $e->errorCode === 'http_503';
        }
        return false;
    }

    /** curl errors that can only happen before the request is written (DNS, connect, TLS handshake). */
    private const PRE_SEND_ERRNO = [5, 6, 7, 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    private function once(string $method, string $path, ?array $fields, bool $auth, ?string $idempotencyKey, bool &$beforeSend): Result
    {
        $headers = [];
        $ch = curl_init($this->baseUrl . $path);
        $send = ['User-Agent: nexpdf-cloud-php/' . self::VERSION, 'Accept: */*', 'Expect:'];
        if ($auth) {
            $send[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        if ($idempotencyKey !== null) {
            $send[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $totalMs = max(1, (int) round($this->timeout * 1000));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $send,
            CURLOPT_TIMEOUT_MS => $totalMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(10000, $totalMs),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = []; // a new response (after 100 Continue, say)
                } elseif (($p = strpos($line, ':')) !== false) {
                    $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
        ]);
        if ($fields !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        }
        $body = curl_exec($ch);
        if ($body === false) {
            $errno = curl_errno($ch);
            $msg = curl_error($ch);
            // A timeout is "before the send" only when the connection was never completed.
            $beforeSend = in_array($errno, self::PRE_SEND_ERRNO, true)
                || ($errno === 28 && (float) curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) == 0.0);
            throw new NexPdfCloudException(0, 'network', 'network error: ' . $msg);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $requestId = $headers['x-request-id'] ?? null;

        if ($status >= 200 && $status < 300) {
            return new Result(
                $body,
                $headers['content-type'] ?? '',
                isset($headers['x-nexpdf-units']) && is_numeric($headers['x-nexpdf-units']) ? (int) $headers['x-nexpdf-units'] : 0,
                $requestId,
                $status,
            );
        }

        $retryAfter = isset($headers['retry-after']) ? self::parseRetryAfter($headers['retry-after']) : null;
        $data = json_decode($body, true);
        if (is_array($data) && isset($data['error']) && is_array($data['error'])) {
            $code = $data['error']['code'] ?? null;
            $code = is_string($code) && $code !== '' ? $code : "http_{$status}";
            $message = (string) ($data['error']['message'] ?? "HTTP {$status}");
            if (isset($data['request_id']) && is_string($data['request_id'])) {
                $requestId = $data['request_id'];
            }
        } else {
            $code = "http_{$status}";
            $message = "HTTP {$status}" . ($body !== '' ? ': ' . substr($body, 0, 200) : '');
        }
        throw new NexPdfCloudException($status, $code, $message, $requestId, $retryAfter);
    }

    /** `Retry-After` as seconds: a number, or an HTTP-date (the difference to now, 0 when past). */
    private static function parseRetryAfter(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return max(0, (int) ceil((float) $value));
        }
        $t = strtotime($value);
        return $t === false ? null : max(0, $t - time());
    }
}
