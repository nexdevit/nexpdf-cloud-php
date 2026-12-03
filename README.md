# NexPDF Cloud for PHP

> This repository holds the open-source (MIT) bindings of **NexPDF**, a commercial PDF SDK.
> The NexPDF engine it calls is proprietary and distributed separately as binaries; viewing works
> without a key, and every other feature needs a NexPDF license key. The engine for each release is
> attached to this repository's [Releases](../../releases). Synced from the NexPDF source tree at
> commit `b61e37f`.


The PHP client for the [NexPDF Cloud API](https://nexpdf.dev/docs/cloud). It converts, OCRs,
merges, redacts, encrypts and builds PDFs over HTTP. It needs PHP 8.1+ with `ext-curl` and
`ext-json`, and nothing else.

## Install

```sh
composer require nexdevit/nexpdf-cloud
```

## Quick start

Set your key in the environment:

```sh
export NEXPDF_API_KEY=nxp_live_...
```

Convert a Word file to PDF:

```php
use Nexdevit\NexPdfCloud\Client;
use Nexdevit\NexPdfCloud\File;

$nexpdf = new Client();
$result = $nexpdf->convertToPdf(File::path('report.docx'));
$result->save('report.pdf');
```

Build a pipeline with the builder:

```php
use Nexdevit\NexPdfCloud\Build;

$instructions = (new Build())
    ->file('doc', pages: ['start' => 0, 'end' => -1])
    ->html('cover')
    ->redact('email', mode: 'pattern')
    ->watermark('CONFIDENTIAL')
    ->encrypt('owner-secret', userPassword: 'reader')
    ->pdf(linearize: true);

$result = $nexpdf->build($instructions, [
    'doc' => File::path('contract.pdf'),
    'cover' => File::path('cover.html'),
]);
$result->save('contract-safe.pdf');
echo "{$result->units} units, request {$result->requestId}\n";
```

Or pass a plain array:

```php
$result = $nexpdf->build([
    'parts' => [['file' => 'doc']],
    'output' => ['type' => 'markdown'],
], ['doc' => File::path('a.pdf')]);
echo $result->text();
```

## Methods

| Method | Endpoint | Notes |
| --- | --- | --- |
| `health()` | `GET /v1/health` | Returns `['ok' => bool, 'version' => string]`. Sends no key. |
| `build($instructions, $files)` | `POST /v1/build` | `$instructions`: a `Build`, a plain array, or JSON text. `$files`: field name => file. |
| `convertToPdf($f)` | `POST /v1/convert/pdf` | Word, Excel, PowerPoint, HTML, images and more. |
| `ocr($f, 'eng+por')` | `POST /v1/ocr` | The languages are optional. |
| `merge([$a, $b, ...])` | `POST /v1/merge` | 2 to 20 files (else `invalid_request`, no request sent), joined in order. |
| `extractMarkdown($f)` | `POST /v1/extract/markdown` | Read the result with `text()`. |
| `editXlsx($f, $edits)` | `POST /v1/xlsx/edit` | `$edits` is an array, e.g. `['sheet' => 'Budget', 'edits' => [['cell' => 'C2', 'value' => 6.5]]]`. |
| `editDocx($f, $ops)` | `POST /v1/docx/edit` | `$ops` is a list of operations. |
| `split($f, every: 2)` / `split($f, ranges: [['start' => 0, 'end' => 0]])` | `POST /v1/split` | Give exactly one of `every` or `ranges` (else `invalid_request`, no request sent). The result is a ZIP holding `part-1.pdf`, `part-2.pdf`, ... |
| `verifySignatures($f)` | `POST /v1/verify` | Returns the report as an `array` (a list of associative arrays), not a `Result`. |
| `estimate($instructions, $files)` | `POST /v1/estimate` | Same arguments as `build`. Returns `['units' => ..., 'pages' => ..., 'operations' => [...]]` (an `array`). Free. |
| `createJob($instructions, $files)` | `POST /v1/jobs` | Same arguments as `build`; runs in the background. Returns the job (an `array`). |
| `batch($instructions, [$a, $b, ...], $files = [])` | `POST /v1/batch` | At least 2 documents; documents plus shared `$files` at most 24; at most 10 inputs given as URLs (else `invalid_request`, no request sent). Sent as `document1`, `document2`, ...; the instructions read each one as the file `document`. `$files` are shared. Returns the job. |
| `getJob($id)` | `GET /v1/jobs/{id}` | Returns the job: `id`, `status` (`queued`, `running`, `succeeded`, `failed`), `created_at`, `units`, `error`, `items`, ... |
| `waitForJob($id, intervalMs: 2000, timeoutMs: 900000)` | `GET /v1/jobs/{id}`, repeatedly | Returns the job once it has succeeded. A failed job throws with status 422 and the job's error code (`processing_failed` when it has none); the timeout throws status 0, code `timeout`. A poll that still fails with a retryable error (`rate_limited`, `concurrency_limited`, `busy`, `unavailable`, `network`) does not end the wait; other errors (401, 404, ...) do. The delay grows 1.5x from `intervalMs` up to 5x; the job is polled once more at the deadline. |
| `jobResult($id)` | `GET /v1/jobs/{id}/result` | The job's output, as a `Result`. |
| `deleteJob($id)` | `DELETE /v1/jobs/{id}` | Returns nothing. |
| `createViewer($f, expiresIn: 3600, download: false)` | `POST /v1/viewer` | Both optional. Returns `['id' => ..., 'url' => ..., 'expires_at' => ..., 'pages' => ...]`. |
| `deleteViewer($id)` | `DELETE /v1/viewer/{id}` | Ends the link. Returns nothing. |
| `prepareSignature($f, $cert, options: null, expiresIn: null)` | `POST /v1/sign/prepare` | Step 1 of signing with a key you hold (ICP-Brasil A3 tokens, smart cards, HSMs, KMS). `$cert` is the signer certificate (PEM or DER); `options` the signature's options (`name`, `reason`, `location`, `contact`, `field`, `appearance`, `level`, `policy`, `timestamp_authority`: snake_case keys, sent as given; the API refuses any other key); `expiresIn` in seconds; `null` is left out. Returns `['id', 'to_be_signed', 'to_be_signed_sha256', 'expires_at', 'level', 'policy']` (`to_be_signed` is base64). |
| `completeSignature($id, $sigBytes)` | `POST /v1/sign/complete` | Step 2: the raw signature bytes over the decoded `to_be_signed` (RSA PKCS#1 v1.5 or ECDSA, SHA-256); the client base64-encodes them. See "Signing with a key you hold". Returns the signed PDF as a `Result`. |
| `deleteSignature($id)` | `DELETE /v1/sign/{id}` | Drops a prepared signature before it expires. Returns nothing. |
| `aiExtract($f, $schema, prompt: null)` | `POST /v1/ai/extract` | `$schema` is a JSON Schema (an `array`) whose top level is an object. Returns the extracted data (`mixed`). |
| `aiClassify($f, $labels, prompt: null)` | `POST /v1/ai/classify` | `$labels` is a list of strings or `['name' => ..., 'description' => ...]` arrays. Returns `['label' => ..., 'reason' => ...]`. |

Split a PDF and check its signatures:

```php
// Every 2 pages, or by ranges: 0-based and inclusive, -1 is the last page.
$nexpdf->split(File::path('a.pdf'), every: 2)->save('parts.zip');
$nexpdf->split(File::path('a.pdf'), ranges: [['start' => 0, 'end' => 0], ['start' => 1, 'end' => -1]])
    ->save('parts.zip');

foreach ($nexpdf->verifySignatures(File::path('signed.pdf')) as $sig) {
    echo "{$sig['field']}: {$sig['signer']}, ", $sig['signature_ok'] ? 'valid' : 'INVALID', "\n";
}
```

Each entry of the report has `field`, `signer`, `digest_ok`, `signature_ok`,
`covers_whole_document`, `self_signed`, `reason` and more. An unsigned PDF gives an empty array.

Check the cost first, then run a long pipeline as a background job:

```php
$instructions = ['parts' => [['file' => 'doc']], 'actions' => [['type' => 'ocr']], 'output' => ['type' => 'markdown']];
$files = ['doc' => File::path('scan.pdf')];

$estimate = $nexpdf->estimate($instructions, $files);
echo "{$estimate['units']} units for {$estimate['pages']} pages\n";

$job = $nexpdf->createJob($instructions, $files);
$nexpdf->waitForJob($job['id']);                  // polls every 2 s, up to 15 minutes
echo $nexpdf->jobResult($job['id'])->text();
$nexpdf->deleteJob($job['id']);

// The same pipeline over many documents: each one is the file "document".
$batch = $nexpdf->batch(
    ['parts' => [['file' => 'document']], 'output' => ['type' => 'markdown']],
    [File::path('a.pdf'), File::url('https://example.com/b.pdf')],
);
$nexpdf->waitForJob($batch['id']);
$nexpdf->jobResult($batch['id'])->save('results.zip');
```

Share a document in a browser viewer, and read it with AI:

```php
$viewer = $nexpdf->createViewer(File::path('a.pdf'), expiresIn: 3600, download: false);
echo $viewer['url'], "\n";
$nexpdf->deleteViewer($viewer['id']);

$invoice = $nexpdf->aiExtract(File::path('invoice.pdf'), [
    'type' => 'object',
    'properties' => ['total' => ['type' => 'number'], 'vendor' => ['type' => 'string']],
    'required' => ['total', 'vendor'],
], prompt: 'Amounts in EUR');
echo "{$invoice['vendor']}: {$invoice['total']}\n";

$kind = $nexpdf->aiClassify(File::path('scan.pdf'), ['invoice', ['name' => 'receipt', 'description' => 'proof of payment']]);
echo "{$kind['label']}: {$kind['reason']}\n";
```

### The builder

Every method returns the builder. Optional arguments are named and left out of the JSON when
you skip them.

- Parts: `file($name, pages: [start, end], password: ...)`, `html($name)`.
  Pages are 0-based and inclusive; -1 is the last page.
- Actions: `ocr($languages = null)`, `watermark($text)`, `rotate($degrees, $pages = null)`,
  `deletePages($pages)`, `flattenAnnotations()`, `flattenForms()`, `fillForm($values)`,
  `redact($query, mode: 'text'|'regex'|'pattern', fillWhite: bool)`, `pdfa($level = null)`,
  `pdfua(part: 1|2, lang: 'en')`, `optimize()`,
  `encrypt($ownerPassword, userPassword: ..., permissions: ...)`,
  `sign(certificate: 'cert', password: ..., name: ..., reason: ..., location: ..., contact: ..., field: ..., appearance: ['page' => 0, 'rect' => [36, 36, 236, 96], 'text' => 'Signed'], level: 'B-LTA', policy: 'icp-brasil')`.
  `certificate` names an uploaded PKCS#12 file; without it the server signs with a self-signed
  certificate. `level` is the PAdES level: `B-B` (the default), `B-T`, `B-LT` or `B-LTA`. `policy` is a signature policy: `icp-brasil` (ICP-Brasil AD-RB at `B-B`, AD-RT from `B-T`). `timestampAuthority: ['url' => 'https://...', 'username' => ..., 'password' => ...]` (or `'token' => ...`) uses your own RFC 3161 time-stamp authority, such as an ICP-Brasil ACT (level `B-T` or above; credentials only over https). `sign` must be the last action, with PDF output that is not linearized.
- Output (the last call wins): `pdf(linearize: bool)`, `png(page: 0, dpi: 150)`, `markdown()`,
  `toHtml()`, `json()`, `docx()`, `xlsx()`, `split(every: 2)` or
  `split(ranges: [['start' => 0, 'end' => 0]])` (a ZIP of PDFs).
  HTML output is `toHtml()` because `html()` adds a part.
- `toArray()` gives the plain array and `toJson()` the JSON text. `Build` is `JsonSerializable`.

Sign a PDF with your certificate:

```php
$result = $nexpdf->build(
    (new Build())
        ->file('doc')
        ->sign(certificate: 'cert', password: 'secret', reason: 'Approved',
            appearance: ['page' => 0, 'rect' => [36, 36, 236, 96], 'text' => 'Signed'])
        ->pdf(),
    ['doc' => File::path('contract.pdf'), 'cert' => File::path('company.p12')],
);
$result->save('contract-signed.pdf');
```

## Files

A file is `File::path('a.pdf')`, `File::bytes($bytes, 'a.pdf')` or `File::url('https://...')`.
A plain path string works too (a string is always a path, never a URL). The upload uses the
path's base name, or the name you give.

A URL is not downloaded by the client: it is sent as the text field `<name>_url` (for example
`document_url`) and the server fetches it. Only `http` and `https` URLs are accepted; any other
throws `invalid_request` before a request is sent.

```php
$nexpdf->convertToPdf(File::url('https://example.com/report.docx'))->save('report.pdf');
```

## Results

`build`, the conversions, `split` and `jobResult` return a `Result` (the other methods return
arrays, or nothing):

| Member | Value |
| --- | --- |
| `$result->bytes` | The output file. |
| `$result->contentType` | The `Content-Type` header. |
| `$result->units` | Units charged (0 when absent). |
| `$result->requestId` | The request id. Quote it when you contact support. |
| `$result->save('out.pdf')` | Writes the file and returns the path. |
| `$result->text()` | The body as text (Markdown, HTML, JSON outputs). |

## Errors

Every failure throws `NexPdfCloudException`:

```php
use Nexdevit\NexPdfCloud\NexPdfCloudException;

try {
    $nexpdf->convertToPdf('report.docx');
} catch (NexPdfCloudException $e) {
    echo $e->code;        // 'quota_exceeded', 'unauthorized', 'network', ...
    echo $e->status;      // HTTP status, 0 for client-side and network errors
    echo $e->getMessage();
    echo $e->requestId;
    echo $e->retryAfter;  // seconds, when the server sent Retry-After
}
```

`$e->code` is the API's error code string. PHP keeps `getCode()` as the HTTP status, so the
string lives in the `errorCode` property and `$e->code` reads it through a magic getter.
A failed job without an error code has code `processing_failed`. A 2xx answer that is not the JSON a method needs throws with the answer's status and code `http_<status>`. Client-side codes are `missing_api_key`, `invalid_request`, `network` and `timeout` (from
`waitForJob`). A non-JSON error body
gives `http_<status>`.

**Retries.** The client retries up to `maxRetries` times, depending on whether the request could have been acted on:

- Answers that mean "not done, try later" are retried for every method, POST included: `429 rate_limited`, `429 concurrency_limited`, and `503` with code `busy` or `unavailable` (or no code). Never retried: `429 quota_exceeded`, `503 ai_unavailable`, `502`, `504`, `422` and other 4xx.
- `GET` and `DELETE` are also retried after any transport failure (connect error, timeout, reset, a body cut short).
- `POST` is retried after a transport failure only when it is known to have happened before the request was sent: DNS failure, connection refused, TLS handshake failure, connect timeout. After a read timeout, a reset or a truncated body it is not retried (the server may have acted on it), so a lost `202` from `createJob` or `batch` does not start a second job; the error has code `network` and you decide.
- The wait is the answer's `Retry-After` (seconds or an HTTP-date, at most 30 s), else 0.5 s, 1 s, 2 s, ... `$e->retryAfter` is the same value in seconds.
- Every POST carries `Idempotency-Key: <UUID v4>`, one per call and the same on each retry of that call. The API ignores it today; the rules above are what keep a retry safe.

The `timeout` (default 300 s) covers the whole request; connecting alone is limited to 10 s (or the timeout, when smaller).

## Limits checked before the request

These mirror the API's multipart limits and throw `invalid_request` without sending anything: field names (the keys of `$files`) use only letters, digits, `_`, `-` and `.`, 1 to 64 characters; at most 25 fields per request (so 24 files for `build`, `estimate` and `createJob`); at most 10 inputs given as URLs; `merge` takes 2 to 20 files; `batch` takes at least 2 documents, with documents plus shared files at most 24.

## Signing with a key you hold

`prepareSignature` + `completeSignature` keep the private key with you (HSM, token, KMS, smart card):

- `to_be_signed` is base64 text: `base64_decode()` it to the DER bytes of the CMS signed attributes (first byte `0x31`); those exact bytes are what you sign. `to_be_signed_sha256` is the lower-case hex SHA-256 of the decoded bytes, for signers that take a digest. Never sign the base64 text or the hex.
- Sign with SHA-256, whatever the curve. RSA: PKCS#1 v1.5 (not PSS); ECDSA (P-256, P-384): ASN.1 DER or raw `r||s` (64 bytes for P-256, 96 for P-384) are both accepted.
- Pass the raw signature bytes to `completeSignature()`; it base64-encodes them. A signature that does not verify with the certificate gives `422 processing_failed` and the prepared signature is kept, so you can send a corrected one. A successful call consumes it (a second one answers `404 not_found`).
- PHP: `openssl_sign($tbs, $sig, $privateKey, OPENSSL_ALGO_SHA256)` gives exactly this for RSA (PKCS#1 v1.5), and ASN.1 DER for an EC key, which is accepted as is. With phpseclib, `withHash('sha256')` and PKCS#1 v1.5 padding for RSA. With a PKCS#11 token or a KMS, use the hash-and-sign mechanism (`CKM_SHA256_RSA_PKCS`, `CKM_ECDSA_SHA256`, KMS `MessageType: RAW`) over the decoded bytes; a raw-digest mechanism takes the digest (RSA also needs the SHA-256 `DigestInfo` prefix).

```php
$p = $nexpdf->prepareSignature('contract.pdf', File::path('cert.pem'), options: [
    'name' => 'Ana', 'level' => 'B-T', 'policy' => 'icp-brasil',
    'timestamp_authority' => ['url' => 'https://act.example.com.br/tsp', 'username' => 'u', 'password' => 'p'],
]);
$tbs = base64_decode($p['to_be_signed'], true);
openssl_sign($tbs, $sig, openssl_pkey_get_private(file_get_contents('key.pem')), OPENSSL_ALGO_SHA256);
$nexpdf->completeSignature($p['id'], $sig)->save('contract-signed.pdf');
```

## Configuration

```php
$nexpdf = new Client(
    apiKey: 'nxp_live_...',               // default: NEXPDF_API_KEY
    baseUrl: 'https://api.nexpdf.dev',    // default: NEXPDF_API_BASE, else this URL
    timeout: 300,                         // seconds for the whole request
    maxRetries: 2,                        // retries after the first attempt
);
```

With no key, the constructor throws `NexPdfCloudException` with code `missing_api_key`.

## Test keys

Keys that start with `nxp_test_` are free. Every PDF they make carries a watermark, and editing
Excel or Word files needs a live key. Use a `nxp_live_` key in production.

## Tests

The suite runs against the mock server in `../conformance`:

```sh
node ../conformance/mock-server.mjs 4010 &
NEXPDF_MOCK_URL=http://127.0.0.1:4010 ./test.sh
```

## Documentation

https://nexpdf.dev/docs/cloud
