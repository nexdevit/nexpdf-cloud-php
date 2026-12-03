<?php

// Conformance scenarios (../SPEC.md) and builder unit tests, with a tiny runner.
// Needs a running mock: NEXPDF_MOCK_URL (default http://127.0.0.1:4010).

declare(strict_types=1);

use Nexdevit\NexPdfCloud\Build;
use Nexdevit\NexPdfCloud\Client;
use Nexdevit\NexPdfCloud\File;
use Nexdevit\NexPdfCloud\NexPdfCloudException;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Nexdevit\\NexPdfCloud\\';
    if (str_starts_with($class, $prefix)) {
        $f = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($f)) {
            require $f;
        }
    }
});

$MOCK = rtrim(getenv('NEXPDF_MOCK_URL') ?: 'http://127.0.0.1:4010', '/');
$FIX = realpath(__DIR__ . '/../../conformance/fixtures');
$key = static fn (string $c): string => 'nxp_test_' . str_repeat($c, 52);

// ── runner ──────────────────────────────────────────────────────────────────────────────
final class Fail extends Exception {}
function check(bool $cond, string $what): void
{
    if (!$cond) {
        throw new Fail($what);
    }
}
function same(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        throw new Fail($what . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
    }
}
/** @return NexPdfCloudException */
function throws(callable $fn, string $what): NexPdfCloudException
{
    try {
        $fn();
    } catch (NexPdfCloudException $e) {
        return $e;
    }
    throw new Fail("$what: no NexPdfCloudException");
}

function http(string $method, string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method]);
    $body = curl_exec($ch);
    if ($body === false) {
        throw new Fail("mock unreachable at $url: " . curl_error($ch));
    }
    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
}
function reset_mock(): void
{
    global $MOCK;
    [$s] = http('POST', "$MOCK/__mock/reset");
    check($s === 204, 'mock reset');
}
function last(): ?array
{
    global $MOCK;
    [$s, $b] = http('GET', "$MOCK/__mock/last");
    return $s === 404 ? null : json_decode($b, true);
}
function attempts(string $k): int
{
    global $MOCK;
    [, $b] = http('GET', "$MOCK/__mock/attempts");
    return json_decode($b, true)[$k] ?? 0;
}
/** Deep equality that ignores key order (JSON objects). */
function deep_equal(mixed $a, mixed $b): bool
{
    if (is_array($a) && is_array($b)) {
        if (count($a) !== count($b) || array_is_list($a) !== array_is_list($b)) {
            return false;
        }
        foreach ($a as $k => $v) {
            if (!array_key_exists($k, $b) || !deep_equal($v, $b[$k])) {
                return false;
            }
        }
        return true;
    }
    if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
        return $a == $b;
    }
    return $a === $b;
}

$client = static fn (string $c = 'A', int $maxRetries = 2): Client => new Client(apiKey: $key($c), baseUrl: $MOCK . '/', maxRetries: $maxRetries);

$tests = [];

// ── conformance scenarios ───────────────────────────────────────────────────────────────
$tests['1 health'] = function () use ($client) {
    $h = $client()->health();
    same(true, $h['ok'], 'ok');
    check(is_string($h['version']) && $h['version'] !== '', 'version');
};

$tests['2 convertToPdf'] = function () use ($client, $FIX, $key) {
    $r = $client()->convertToPdf(File::path("$FIX/sample.docx"));
    check(str_starts_with($r->bytes, '%PDF'), 'body starts with %PDF');
    same(1, $r->units, 'units');
    check(str_starts_with((string) $r->requestId, 'req_'), 'request id');
    check(str_starts_with($r->contentType, 'application/pdf'), 'content type');
    $l = last();
    same('POST', $l['method'], 'method');
    same('/v1/convert/pdf', $l['path'], 'path');
    same('document', $l['fields'][0]['name'], 'field');
    same('sample.docx', $l['fields'][0]['filename'], 'file name');
    same(hash_file('sha256', "$FIX/sample.docx"), $l['fields'][0]['sha256'], 'sha256');
    same('Bearer ' . $key('A'), $l['headers']['authorization'], 'authorization');
    check(str_starts_with($l['headers']['user-agent'], 'nexpdf-cloud-php/'), 'user agent');
    same('nexpdf-cloud-php/1.1.1', $l['headers']['user-agent'], 'user agent');
    // a plain path string works too, and save() writes the bytes
    $tmp = tempnam(sys_get_temp_dir(), 'nxp');
    $client()->convertToPdf("$FIX/sample.docx")->save($tmp);
    check(str_starts_with((string) file_get_contents($tmp), '%PDF'), 'saved file');
    unlink($tmp);
};

$tests['3 ocr languages'] = function () use ($client, $FIX) {
    $client()->ocr("$FIX/scan.pdf", 'eng+por');
    $l = last();
    same('/v1/ocr', $l['path'], 'path');
    $lang = array_values(array_filter($l['fields'], fn ($f) => $f['name'] === 'languages'));
    same('eng+por', $lang[0]['text'] ?? null, 'languages');
};

$tests['4 merge order'] = function () use ($client, $FIX) {
    $client()->merge([File::bytes((string) file_get_contents("$FIX/sample.pdf"), 'a.pdf'), File::path("$FIX/scan.pdf")]);
    $l = last();
    same(['file1', 'file2'], array_column($l['fields'], 'name'), 'field order');
    same(['a.pdf', 'scan.pdf'], array_column($l['fields'], 'filename'), 'file names');
    same(hash_file('sha256', "$FIX/sample.pdf"), $l['fields'][0]['sha256'], 'bytes sha256');
};

$tests['5 build with the builder'] = function () use ($client, $FIX) {
    $ins = (new Build())
        ->file('doc', pages: ['start' => 0, 'end' => -1])
        ->html('cover')
        ->redact('email', mode: 'pattern')
        ->watermark('CONFIDENTIAL')
        ->encrypt('owner-secret', userPassword: 'reader')
        ->pdf(linearize: true);
    $r = $client()->build($ins, ['doc' => File::path("$FIX/sample.pdf"), 'cover' => File::path("$FIX/page.html")]);
    $expected = json_decode('{"parts":[{"file":"doc","pages":{"start":0,"end":-1}},{"html":"cover"}],
        "actions":[{"type":"redact","query":"email","mode":"pattern"},
                   {"type":"watermark","text":"CONFIDENTIAL"},
                   {"type":"encrypt","owner_password":"owner-secret","user_password":"reader"}],
        "output":{"type":"pdf","linearize":true}}', true);
    check(deep_equal($expected, last()['instructions']), 'instructions: ' . json_encode(last()['instructions']));
    same(5, $r->units, 'units');
};

$tests['6 build plain map + extractMarkdown'] = function () use ($client, $FIX) {
    $r = $client()->build(['parts' => [['file' => 'doc']], 'output' => ['type' => 'markdown']], ['doc' => "$FIX/sample.pdf"]);
    check(str_starts_with($r->text(), '# '), 'build markdown text');
    $r = $client()->extractMarkdown("$FIX/sample.pdf");
    check(str_starts_with($r->text(), '# '), 'extract markdown text');
    same('/v1/extract/markdown', last()['path'], 'path');
};

$tests['7 editXlsx'] = function () use ($client, $FIX) {
    $edits = ['sheet' => 'Budget', 'edits' => [['cell' => 'C2', 'value' => 6.5]]];
    $client()->editXlsx("$FIX/budget.xlsx", $edits);
    check(deep_equal($edits, last()['edits']), 'edits');
};

$tests['7b editDocx'] = function () use ($client, $FIX) {
    $ops = [['op' => 'replace', 'find' => 'a', 'with' => 'b']];
    $client()->editDocx("$FIX/sample.docx", $ops);
    check(deep_equal($ops, last()['ops']), 'ops');
};

$tests['8 wrong key'] = function () use ($MOCK, $FIX) {
    $e = throws(fn () => (new Client(apiKey: 'nxp_test_wrong', baseUrl: $MOCK))->convertToPdf("$FIX/sample.docx"), 'wrong key');
    same(401, $e->status, 'status');
    same(401, $e->getCode(), 'getCode()');
    same('unauthorized', $e->code, 'code');
    same('unauthorized', $e->errorCode, 'errorCode');
    check(str_starts_with((string) $e->requestId, 'req_'), 'request id');
    check($e->getMessage() !== '', 'message');
};

$tests['9 flaky key retries'] = function () use ($client, $FIX, $key) {
    $r = $client('F')->convertToPdf("$FIX/sample.docx");
    check(str_starts_with($r->bytes, '%PDF'), 'body');
    same(2, attempts($key('F')), 'attempts');
};

$tests['10 quota key'] = function () use ($client, $FIX, $key) {
    $e = throws(fn () => $client('Q')->convertToPdf("$FIX/sample.docx"), 'quota');
    same('quota_exceeded', $e->code, 'code');
    same(429, $e->status, 'status');
    same(1, attempts($key('Q')), 'attempts');
};

$tests['11 busy key, max retries 1'] = function () use ($client, $FIX, $key) {
    $e = throws(fn () => $client('B', 1)->convertToPdf("$FIX/sample.docx"), 'busy');
    same('busy', $e->code, 'code');
    same(503, $e->status, 'status');
    same(0, $e->retryAfter, 'retryAfter');
    same(2, attempts($key('B')), 'attempts');
};

$tests['12 no key'] = function () use ($MOCK) {
    $saved = getenv('NEXPDF_API_KEY');
    putenv('NEXPDF_API_KEY');
    unset($_ENV['NEXPDF_API_KEY'], $_SERVER['NEXPDF_API_KEY']);
    try {
        $e = throws(fn () => new Client(baseUrl: $MOCK), 'no key');
        same('missing_api_key', $e->code, 'code');
        same(0, $e->status, 'status');
        $e = throws(fn () => new Client(apiKey: '', baseUrl: $MOCK), 'empty key');
        same('missing_api_key', $e->code, 'code');
    } finally {
        if ($saved !== false) {
            putenv("NEXPDF_API_KEY=$saved");
        }
    }
    same(null, last(), 'mock saw nothing');
};

$tests['13 merge with one file'] = function () use ($client, $FIX) {
    $e = throws(fn () => $client()->merge(["$FIX/sample.pdf"]), 'merge one');
    same('invalid_request', $e->code, 'code');
    same(0, $e->status, 'status');
    same(null, last(), 'no request');
};

$tests['14 split every'] = function () use ($client, $FIX) {
    $r = $client()->split("$FIX/sample.pdf", every: 2);
    check(str_starts_with($r->contentType, 'application/zip'), 'content type');
    check(str_starts_with($r->bytes, 'PK'), 'body starts with PK');
    same(3, $r->units, 'units');
    $l = last();
    same('POST', $l['method'], 'method');
    same('/v1/split', $l['path'], 'path');
    same('document', $l['fields'][0]['name'], 'field');
    same(2, $l['every'] ?? null, 'every');
};

$tests['15 split ranges'] = function () use ($client, $FIX) {
    $r = $client()->split(File::path("$FIX/sample.pdf"), ranges: [['start' => 0, 'end' => 0], [1, -1]]);
    same(2, $r->units, 'units');
    check(deep_equal([['start' => 0, 'end' => 0], ['start' => 1, 'end' => -1]], last()['ranges']), 'ranges: ' . json_encode(last()['ranges']));
};

$tests['16 split needs exactly one'] = function () use ($client, $FIX) {
    foreach ([[null, null], [2, [['start' => 0, 'end' => 0]]]] as [$every, $ranges]) {
        $e = throws(fn () => $client()->split("$FIX/sample.pdf", every: $every, ranges: $ranges), 'split');
        same('invalid_request', $e->code, 'code');
        same(0, $e->status, 'status');
    }
    same(null, last(), 'no request');
};

$tests['17 verifySignatures'] = function () use ($client, $FIX) {
    $report = $client()->verifySignatures("$FIX/sample.pdf");
    check(array_is_list($report) && count($report) >= 1, 'a list');
    same(true, $report[0]['signature_ok'], 'signature_ok');
    $l = last();
    same('POST', $l['method'], 'method');
    same('/v1/verify', $l['path'], 'path');
    same(['document'], array_column($l['fields'], 'name'), 'fields');
};

$tests['18 build with sign'] = function () use ($client, $FIX) {
    $ins = (new Build())
        ->file('doc')
        ->sign(certificate: 'cert', password: 'segredo', reason: 'Approved',
            appearance: ['page' => 0, 'rect' => [36, 36, 236, 96], 'text' => 'Signed'])
        ->pdf();
    $client()->build($ins, ['doc' => File::path("$FIX/sample.pdf"), 'cert' => File::bytes('not-a-real-p12', 'cert.p12')]);
    $expected = json_decode('{"parts":[{"file":"doc"}],
        "actions":[{"type":"sign","certificate":"cert","password":"segredo","reason":"Approved",
                    "appearance":{"page":0,"rect":[36,36,236,96],"text":"Signed"}}],
        "output":{"type":"pdf"}}', true);
    check(deep_equal($expected, last()['instructions']), 'instructions: ' . json_encode(last()['instructions']));
};

$tests['19 build with split output'] = function () use ($client, $FIX) {
    $r = $client()->build((new Build())->file('doc')->split(every: 1), ['doc' => "$FIX/sample.pdf"]);
    check(deep_equal(['type' => 'split', 'every' => 1], last()['instructions']['output']), 'output');
    check(str_starts_with($r->contentType, 'application/zip'), 'content type');
};

$field = static function (array $l, string $name): ?array {
    foreach ($l['fields'] as $f) {
        if ($f['name'] === $name) {
            return $f;
        }
    }
    return null;
};

$tests['20 URL input'] = function () use ($client, $field) {
    $r = $client()->convertToPdf(File::url('https://example.com/report.docx'));
    check(str_starts_with($r->bytes, '%PDF'), 'body starts with %PDF');
    $l = last();
    same('https://example.com/report.docx', $field($l, 'document_url')['text'] ?? null, 'document_url');
    same(null, $field($l, 'document'), 'no document field');
    reset_mock();
    $e = throws(fn () => $client()->convertToPdf(File::url('ftp://example.com/a.pdf')), 'ftp URL');
    same('invalid_request', $e->code, 'code');
    same(0, $e->status, 'status');
    same(null, last(), 'no request');
};

$tests['21 sign level'] = function () use ($client, $FIX) {
    $client()->build((new Build())->file('doc')->sign(name: 'Ana', level: 'B-LTA'), ['doc' => File::path("$FIX/sample.pdf")]);
    check(deep_equal([['type' => 'sign', 'name' => 'Ana', 'level' => 'B-LTA']], last()['instructions']['actions']), 'actions: ' . json_encode(last()['instructions']['actions']));
};

$tests['29 prepareSignature, completeSignature, deleteSignature'] = function () use ($client, $FIX, $field) {
    $c = $client();
    $options = ['name' => 'Ana', 'level' => 'B-T', 'policy' => 'icp-brasil'];
    $cert = File::bytes('not-a-real-cert', 'cert.pem');
    $p = $c->prepareSignature("$FIX/sample.pdf", $cert, options: $options, expiresIn: 600);
    check(str_starts_with($p['id'], 'sig_'), 'id');
    same('B-T', $p['level'], 'level');
    same('icp-brasil-ad-rt', $p['policy'], 'policy');
    same('mock signed attributes', base64_decode($p['to_be_signed'], true), 'to_be_signed');
    $l = last();
    same(['document', 'certificate', 'options', 'expires_in'], array_column($l['fields'], 'name'), 'fields');
    check(deep_equal($options, $l['options']), 'options: ' . json_encode($l['options']));
    same('600', $field($l, 'expires_in')['text'] ?? null, 'expires_in');
    $r = $c->completeSignature($p['id'], "\x01\x02\x03");
    check(str_starts_with($r->bytes, '%PDF'), 'body starts with %PDF');
    same(2, $r->units, 'units');
    same('AQID', last()['signature'], 'signature');
    $e = throws(fn () => $c->completeSignature($p['id'], "\x01\x02\x03"), 'second completeSignature');
    same(404, $e->status, 'status');
    same('not_found', $e->code, 'code');
    $q = $c->prepareSignature("$FIX/sample.pdf", $cert);
    same(null, $q['policy'], 'policy without options');
    same(['document', 'certificate'], array_column(last()['fields'], 'name'), 'fields without options');
    $c->deleteSignature($q['id']);
    $l = last();
    same('DELETE', $l['method'], 'method');
    same('/v1/sign/' . $q['id'], $l['path'], 'path');
};

$tests['30 sign policy'] = function () use ($client, $FIX) {
    $client()->build((new Build())->file('doc')->sign(name: 'Ana', level: 'B-T', policy: 'icp-brasil'), ['doc' => File::path("$FIX/sample.pdf")]);
    check(deep_equal([['type' => 'sign', 'name' => 'Ana', 'level' => 'B-T', 'policy' => 'icp-brasil']], last()['instructions']['actions']), 'actions: ' . json_encode(last()['instructions']['actions']));
};

$tests['31 sign timestamp authority'] = function () use ($client, $FIX) {
    $tsa = ['url' => 'https://act.example.com.br/tsp', 'username' => 'cliente', 'password' => 'segredo'];
    $client()->build((new Build())->file('doc')->sign(level: 'B-T', policy: 'icp-brasil', timestampAuthority: $tsa), ['doc' => File::path("$FIX/sample.pdf")]);
    check(deep_equal([['type' => 'sign', 'level' => 'B-T', 'policy' => 'icp-brasil', 'timestamp_authority' => $tsa]], last()['instructions']['actions']), 'actions: ' . json_encode(last()['instructions']['actions']));
    $tsa = ['url' => 'https://act.example.com.br/tsp', 'token' => 't0k'];
    $e = throws(fn () => $client()->build((new Build())->file('doc')->sign(policy: 'icp-brasil', timestampAuthority: $tsa), ['doc' => File::path("$FIX/sample.pdf")]), 'no level');
    same(400, $e->status, 'status');
    same('invalid_request', $e->code, 'code');
};

$tests['22 estimate'] = function () use ($client, $FIX) {
    $e = $client()->estimate(['parts' => [['file' => 'doc']], 'actions' => [['type' => 'ocr']]], ['doc' => "$FIX/sample.pdf"]);
    same(2, $e['units'], 'units');
    same(3, $e['pages'], 'pages');
    same(2, count($e['operations']), 'operations');
    $l = last();
    same('POST', $l['method'], 'method');
    same('/v1/estimate', $l['path'], 'path');
};

$tests['23 jobs'] = function () use ($client, $FIX) {
    $c = $client();
    $job = $c->createJob(['parts' => [['file' => 'doc']], 'output' => ['type' => 'markdown']], ['doc' => "$FIX/sample.pdf"]);
    check(str_starts_with($job['id'], 'job_'), 'id');
    same('queued', $job['status'], 'status');
    same('succeeded', $c->waitForJob($job['id'], intervalMs: 10)['status'], 'waited status');
    $r = $c->jobResult($job['id']);
    check(str_starts_with($r->text(), '# '), 'result text');
    same(1, $r->units, 'units');
    $c->deleteJob($job['id']);
    $l = last();
    same('DELETE', $l['method'], 'method');
    same('/v1/jobs/' . $job['id'], $l['path'], 'path');
    $e = throws(fn () => $c->getJob($job['id']), 'deleted job');
    same(404, $e->status, 'status');
    same('not_found', $e->code, 'code');
};

$tests['24 failed job'] = function () use ($client) {
    $c = $client();
    $job = $c->createJob(['parts' => [['file' => 'doc']], 'output' => ['type' => 'markdown']], ['doc' => File::bytes('broken', 'broken.pdf')]);
    $e = throws(fn () => $c->waitForJob($job['id'], intervalMs: 10), 'failed job');
    same(422, $e->status, 'status');
    same('processing_failed', $e->code, 'code');
};

$tests['25 batch'] = function () use ($client, $FIX) {
    $ins = ['parts' => [['file' => 'document']], 'output' => ['type' => 'markdown']];
    $job = $client()->batch($ins, ["$FIX/sample.pdf", File::url('https://example.com/b.pdf')]);
    same(2, count($job['items']), 'items');
    $l = last();
    same(['document1', 'document2_url', 'instructions'], array_column($l['fields'], 'name'), 'fields');
    same('sample.pdf', $l['fields'][0]['filename'] ?? null, 'document1 file name');
    same('https://example.com/b.pdf', $l['fields'][1]['text'] ?? null, 'document2_url');
    reset_mock();
    reset_mock();
    $e = throws(fn () => $client()->batch($ins, []), 'batch none');
    same('invalid_request', $e->code, 'code');
    same(0, $e->status, 'status');
    same(null, last(), 'no request');
};

$tests['26 viewer'] = function () use ($client, $FIX, $field) {
    $v = $client()->createViewer("$FIX/sample.pdf", expiresIn: 3600, download: false);
    check(str_starts_with($v['url'], 'https://'), 'url');
    same(3, $v['pages'], 'pages');
    check(str_starts_with($v['id'], 'vw_'), 'id');
    $l = last();
    same('3600', $field($l, 'expires_in')['text'] ?? null, 'expires_in');
    same('false', $field($l, 'download')['text'] ?? null, 'download');
    $client()->deleteViewer($v['id']);
    $l = last();
    same('DELETE', $l['method'], 'method');
    same('/v1/viewer/' . $v['id'], $l['path'], 'path');
};

$tests['27 aiExtract'] = function () use ($client, $FIX, $field) {
    $schema = ['type' => 'object', 'properties' => ['total' => ['type' => 'number'], 'vendor' => ['type' => 'string']], 'required' => ['total', 'vendor']];
    $data = $client()->aiExtract("$FIX/sample.pdf", $schema, prompt: 'Amounts in EUR');
    check(deep_equal(['total' => 1, 'vendor' => 'mock'], $data), 'data: ' . json_encode($data));
    $l = last();
    check(deep_equal($schema, $l['schema']), 'schema');
    same('Amounts in EUR', $field($l, 'prompt')['text'] ?? null, 'prompt');
};

$tests['28 aiClassify'] = function () use ($client, $FIX, $field) {
    $labels = ['invoice', ['name' => 'receipt', 'description' => 'proof of payment']];
    $c = $client()->aiClassify("$FIX/sample.pdf", $labels);
    same('invoice', $c['label'], 'label');
    check(is_string($c['reason']) && $c['reason'] !== '', 'reason');
    $l = last();
    check(deep_equal($labels, $l['labels']), 'labels');
    same(null, $field($l, 'prompt'), 'no prompt');
};

// ── scenarios 32-42 ─────────────────────────────────────────────────────────────────────
function all_requests(): array
{
    global $MOCK;
    [, $b] = http('GET', "$MOCK/__mock/requests");
    return json_decode($b, true);
}
$uuid4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
$jobIns = ['parts' => [['file' => 'doc']], 'output' => ['type' => 'markdown']];

$tests['32 Idempotency-Key'] = function () use ($client, $FIX, $uuid4) {
    $client()->convertToPdf("$FIX/sample.docx");
    $k = last()['headers']['idempotency-key'] ?? '';
    check(preg_match($uuid4, $k) === 1, "UUID v4: $k");
    reset_mock();
    $c = $client('F');
    $c->convertToPdf("$FIX/sample.docx");
    $reqs = all_requests();
    same(2, count($reqs), 'two requests');
    $k1 = $reqs[0]['headers']['idempotency-key'] ?? null;
    check($k1 !== null && $k1 === ($reqs[1]['headers']['idempotency-key'] ?? null), 'same key on the retry');
    $c->convertToPdf("$FIX/sample.docx");
    $reqs = all_requests();
    $k2 = end($reqs)['headers']['idempotency-key'] ?? null;
    check($k2 !== null && $k2 !== $k1, 'a second call has another key');
    reset_mock();
    $c = $client();
    $job = $c->createJob(['parts' => [['file' => 'doc']]], ['doc' => "$FIX/sample.pdf"]);
    $c->getJob($job['id']);
    check(!isset(last()['headers']['idempotency-key']), 'no key on GET');
};

$tests['33 lost answer, POST is not retried'] = function () use ($client, $FIX, $key, $jobIns) {
    foreach (['R', 'M'] as $k) {
        reset_mock();
        $e = throws(fn () => $client($k)->createJob($jobIns, ['doc' => "$FIX/sample.pdf"]), "key $k");
        same(0, $e->status, 'status');
        same('network', $e->code, 'code');
        $posts = array_filter(all_requests(), fn ($r) => $r['method'] === 'POST' && $r['path'] === '/v1/jobs');
        same(1, count($posts), "one POST with key $k");
    }
};

$tests['34 read timeout, POST is not retried'] = function () use ($MOCK, $key, $FIX) {
    $t = microtime(true);
    $c = new Client(apiKey: $key('S'), baseUrl: $MOCK, timeout: 1, maxRetries: 2);
    $e = throws(fn () => $c->convertToPdf("$FIX/sample.docx"), 'timeout');
    same('network', $e->code, 'code');
    check(microtime(true) - $t < 2.5, 'failed after about 1 s');
    same(1, count(all_requests()), 'one request');
};

$tests['35 lost answer, GET is retried'] = function () use ($client, $FIX, $jobIns) {
    foreach (['R', 'M'] as $k) {
        reset_mock();
        $job = $client()->createJob($jobIns, ['doc' => "$FIX/sample.pdf"]);
        $before = count(all_requests());
        $j = $client($k)->getJob($job['id']);
        same($job['id'], $j['id'], "job with key $k");
        $gets = array_filter(array_slice(all_requests(), $before), fn ($r) => $r['method'] === 'GET');
        same(2, count($gets), "two GETs with key $k");
    }
};

$tests['36 HTTP-date Retry-After'] = function () use ($client, $FIX) {
    $e = throws(fn () => $client('T')->convertToPdf("$FIX/sample.docx"), 'T');
    same('quota_exceeded', $e->code, 'code');
    same(429, $e->status, 'status');
    check($e->retryAfter !== null && $e->retryAfter >= 5 && $e->retryAfter <= 10, 'retryAfter ' . var_export($e->retryAfter, true));
    same(1, count(all_requests()), 'one request');
};

$tests['37 ai_unavailable is not retried'] = function () use ($client, $FIX) {
    $e = throws(fn () => $client('U')->aiClassify("$FIX/sample.pdf", ['a', 'b']), 'U');
    same(503, $e->status, 'status');
    same('ai_unavailable', $e->code, 'code');
    same(1, count(all_requests()), 'one request');
};

$tests['38 waitForJob outlasts failing polls, and times out'] = function () use ($client, $FIX, $jobIns) {
    $c = $client('P', 0);
    $job = $c->createJob($jobIns, ['doc' => "$FIX/sample.pdf"]);
    same('succeeded', $c->waitForJob($job['id'], intervalMs: 10)['status'], 'status');
    $gets = array_filter(all_requests(), fn ($r) => $r['method'] === 'GET');
    check(count($gets) >= 4, 'at least 4 GETs, got ' . count($gets));
    reset_mock();
    $c = $client();
    $job = $c->createJob($jobIns, ['doc' => File::bytes('slow', 'slow.pdf')]);
    $e = throws(fn () => $c->waitForJob($job['id'], intervalMs: 10, timeoutMs: 200), 'timeout');
    same(0, $e->status, 'status');
    same('timeout', $e->code, 'code');
    $gets = array_filter(all_requests(), fn ($r) => $r['method'] === 'GET');
    check(count($gets) >= 3, 'at least 3 polls, got ' . count($gets));
};

$tests['39 batch limits'] = function () use ($client, $FIX) {
    $ins = ['parts' => [['file' => 'document']], 'output' => ['type' => 'markdown']];
    $pdf = "$FIX/sample.pdf";
    $docs = static fn (int $n): array => array_fill(0, $n, $pdf);
    $urls = array_map(fn ($i) => File::url("https://example.com/$i.pdf"), range(1, 11));
    foreach ([[[], []], [$docs(1), []], [$docs(25), []], [$docs(24), ['s1' => $pdf]], [$urls, []]] as $i => [$d, $f]) {
        reset_mock();
        $e = throws(fn () => $client()->batch($ins, $d, $f), "rejected case $i");
        same('invalid_request', $e->code, 'code');
        same(0, $e->status, 'status');
        same(null, last(), "no request, case $i");
    }
    reset_mock();
    $client()->batch($ins, $docs(2));
    $client()->batch($ins, $docs(24));
    reset_mock();
    $client()->batch(['parts' => [['file' => 'document'], ['file' => 's1']], 'output' => ['type' => 'markdown']], $docs(23), ['s1' => $pdf]);
    $names = array_column(last()['fields'], 'name');
    same(array_merge(array_map(fn ($i) => "document$i", range(1, 23)), ['s1', 'instructions']), $names, 'fields');
};

$tests['40 field names and counts'] = function () use ($client, $FIX) {
    $pdf = "$FIX/sample.pdf";
    $ins = ['parts' => [['file' => 'doc']]];
    $many = [];
    for ($i = 1; $i <= 25; $i++) {
        $many["f$i"] = $pdf;
    }
    $cases = [
        fn () => $client()->build($ins, ['bad name' => $pdf]),
        fn () => $client()->build($ins, [str_repeat('a', 65) => $pdf]),
        fn () => $client()->build($ins, ['' => $pdf]),
        fn () => $client()->merge(array_fill(0, 21, $pdf)),
        fn () => $client()->build($ins, $many),
    ];
    foreach ($cases as $i => $fn) {
        $e = throws($fn, "case $i");
        same('invalid_request', $e->code, 'code');
        same(0, $e->status, 'status');
    }
    same(null, last(), 'no request');
    $client()->merge(array_fill(0, 20, $pdf));
    same('/v1/merge', last()['path'], 'merge of 20');
};

$tests['41 odd answers'] = function () use ($MOCK, $key, $FIX, $jobIns) {
    $at = static fn (string $q, string $k = 'A'): Client => new Client(apiKey: $key($k), baseUrl: "$MOCK/__mock/$q", maxRetries: 0);
    $e = throws(fn () => $at('badhealth')->health(), 'badhealth');
    same(200, $e->status, 'status');
    same('http_200', $e->code, 'code');
    foreach (['verifyobject', 'verifybad'] as $q) {
        $e = throws(fn () => $at($q)->verifySignatures("$FIX/sample.pdf"), $q);
        same(200, $e->status, "$q status");
        same('http_200', $e->code, "$q code");
    }
    foreach (['jobnocode', 'jobnoerror'] as $q) {
        $c = $at($q);
        $job = $c->createJob($jobIns, ['doc' => File::bytes('broken', 'broken.pdf')]);
        $e = throws(fn () => $c->waitForJob($job['id'], intervalMs: 10), $q);
        same(422, $e->status, "$q status");
        same('processing_failed', $e->code, "$q code");
    }
};

$tests['42 prepareSignature options with timestamp_authority'] = function () use ($client, $FIX) {
    $options = ['level' => 'B-T', 'policy' => 'icp-brasil', 'timestamp_authority' => ['url' => 'https://act.example.com.br/tsp', 'username' => 'cliente', 'password' => 'segredo']];
    $client()->prepareSignature("$FIX/sample.pdf", File::bytes('not-a-real-cert', 'cert.pem'), options: $options);
    check(deep_equal($options, last()['options']), 'options: ' . json_encode(last()['options']));
};

$tests['retryable errno helper: connect refused is retried for POST'] = function () use ($key, $FIX) {
    // port 1 refuses the connection before anything is sent: a POST may be retried, still fails as network
    $c = new Client(apiKey: $key('A'), baseUrl: 'http://127.0.0.1:1', maxRetries: 1);
    $t = microtime(true);
    $e = throws(fn () => $c->convertToPdf("$FIX/sample.docx"), 'refused');
    same('network', $e->code, 'code');
    check(microtime(true) - $t >= 0.4, 'one retry waited 0.5 s');
};

$tests['ids are percent-encoded'] = function () use ($client) {
    $e = throws(fn () => $client()->getJob('a b/c'), 'odd id');
    same(404, $e->status, 'status');
    same('/v1/jobs/a%20b%2Fc', last()['path'], 'path');
};

$tests['GET retries'] = function () use ($client, $key) {
    $e = throws(fn () => $client('B', 1)->getJob('job_x'), 'busy');
    same('busy', $e->code, 'code');
    same(2, attempts($key('B')), 'attempts');
};

$tests['waitForJob timeout'] = function () use ($client, $FIX) {
    $c = $client();
    $job = $c->createJob(['parts' => [['file' => 'doc']]], ['doc' => "$FIX/sample.pdf"]);
    $e = throws(fn () => $c->waitForJob($job['id'], intervalMs: 10, timeoutMs: 0), 'timeout');
    same('timeout', $e->code, 'code');
    same(0, $e->status, 'status');
};

$tests['env defaults'] = function () use ($MOCK, $key) {
    putenv('NEXPDF_API_KEY=' . $key('A'));
    putenv("NEXPDF_API_BASE=$MOCK///");
    try {
        $c = new Client();
        same($MOCK, $c->baseUrl, 'base url from env, trailing / removed');
        same(2, $c->maxRetries, 'max retries');
        same(300.0, $c->timeout, 'timeout');
        putenv('NEXPDF_API_BASE');
        same('https://api.nexpdf.dev', (new Client())->baseUrl, 'default base url');
    } finally {
        putenv('NEXPDF_API_KEY');
        putenv('NEXPDF_API_BASE');
    }
};

$tests['network error'] = function () use ($key) {
    $e = throws(fn () => (new Client(apiKey: $key('A'), baseUrl: 'http://127.0.0.1:1', maxRetries: 0))->health(), 'network');
    same('network', $e->code, 'code');
    same(0, $e->status, 'status');
};

// ── builder unit tests ──────────────────────────────────────────────────────────────────
$b = static fn (): Build => (new Build())->file('a');

$tests['builder: minimal'] = function () use ($b) {
    same('{"parts":[{"file":"a"}]}', $b()->toJson(), 'no actions, no output');
    same('{"parts":[{"file":"a","pages":{"start":1,"end":2},"password":"pw"},{"html":"h"}]}',
        (new Build())->file('a', pages: [1, 2], password: 'pw')->html('h')->toJson(), 'parts');
    same('{"parts":[{"file":"a"}]}', json_encode((new Build())->file('a')), 'jsonSerialize');
};

$tests['builder: actions'] = function () use ($b) {
    $cases = [
        [$b()->ocr(), '{"type":"ocr"}'],
        [$b()->ocr('eng+por'), '{"type":"ocr","languages":"eng+por"}'],
        [$b()->watermark('X'), '{"type":"watermark","text":"X"}'],
        [$b()->rotate(90), '{"type":"rotate","degrees":90}'],
        [$b()->rotate(-90, [0, 2]), '{"type":"rotate","degrees":-90,"pages":[0,2]}'],
        [$b()->deletePages([1, 3]), '{"type":"delete_pages","pages":[1,3]}'],
        [$b()->flattenAnnotations(), '{"type":"flatten_annotations"}'],
        [$b()->flattenForms(), '{"type":"flatten_forms"}'],
        [$b()->fillForm(['name' => 'Ana', 'ok' => true]), '{"type":"fill_form","values":{"name":"Ana","ok":true}}'],
        [$b()->fillForm([]), '{"type":"fill_form","values":{}}'],
        [$b()->redact('secret'), '{"type":"redact","query":"secret"}'],
        [$b()->redact('\d+', mode: 'regex', fillWhite: true), '{"type":"redact","query":"\\\\d+","mode":"regex","fill_white":true}'],
        [$b()->pdfa(), '{"type":"pdfa"}'],
        [$b()->pdfa('2b'), '{"type":"pdfa","level":"2b"}'],
        [$b()->pdfua(), '{"type":"pdfua"}'],
        [$b()->pdfua(part: 1, lang: 'en'), '{"type":"pdfua","part":1,"lang":"en"}'],
        [$b()->optimize(), '{"type":"optimize"}'],
        [$b()->encrypt('o'), '{"type":"encrypt","owner_password":"o"}'],
        [$b()->encrypt('o', userPassword: 'u', permissions: 4), '{"type":"encrypt","owner_password":"o","user_password":"u","permissions":4}'],
        [$b()->sign(), '{"type":"sign"}'],
        [$b()->sign(name: 'Ana', location: 'Lisboa', contact: 'a@b.c', field: 'Sig1', appearance: ['rect' => [0, 0, 10.5, 10]]),
            '{"type":"sign","name":"Ana","location":"Lisboa","contact":"a@b.c","field":"Sig1","appearance":{"rect":[0,0,10.5,10]}}'],
    ];
    foreach ($cases as [$x, $json]) {
        same($json, json_encode(json_decode($x->toJson())->actions[0]), $json);
    }
};

$tests['builder: outputs (last wins)'] = function () use ($b) {
    $cases = [
        [$b()->pdf(), '{"type":"pdf"}'],
        [$b()->pdf(linearize: true), '{"type":"pdf","linearize":true}'],
        [$b()->png(), '{"type":"png"}'],
        [$b()->png(page: 0, dpi: 150), '{"type":"png","page":0,"dpi":150}'],
        [$b()->markdown(), '{"type":"markdown"}'],
        [$b()->toHtml(), '{"type":"html"}'],
        [$b()->json(), '{"type":"json"}'],
        [$b()->docx(), '{"type":"docx"}'],
        [$b()->xlsx(), '{"type":"xlsx"}'],
        [$b()->pdf()->png()->xlsx(), '{"type":"xlsx"}'],
        [$b()->split(every: 2), '{"type":"split","every":2}'],
        [$b()->split(ranges: [[0, 0], ['start' => 1, 'end' => -1]]), '{"type":"split","ranges":[{"start":0,"end":0},{"start":1,"end":-1}]}'],
    ];
    foreach ($cases as [$x, $json]) {
        same($json, json_encode(json_decode($x->toJson())->output), $json);
    }
};

$tests['builder: scenario 5 JSON'] = function () {
    $ins = (new Build())->file('doc', pages: [0, -1])->html('cover')->redact('email', mode: 'pattern')
        ->watermark('CONFIDENTIAL')->encrypt('owner-secret', userPassword: 'reader')->pdf(linearize: true);
    same('{"parts":[{"file":"doc","pages":{"start":0,"end":-1}},{"html":"cover"}],'
        . '"actions":[{"type":"redact","query":"email","mode":"pattern"},{"type":"watermark","text":"CONFIDENTIAL"},'
        . '{"type":"encrypt","owner_password":"owner-secret","user_password":"reader"}],"output":{"type":"pdf","linearize":true}}',
        $ins->toJson(), 'json');
};

$tests['builder: every action and output accepted by the mock'] = function () use ($client, $FIX) {
    $ins = (new Build())->file('a', pages: [0, -1])->ocr('eng')->watermark('W')->rotate(90, [0])->deletePages([5])
        ->flattenAnnotations()->flattenForms()->fillForm(['n' => 'v'])->redact('x', mode: 'text', fillWhite: false)
        ->pdfa('2b')->pdfua(part: 1, lang: 'en')->optimize()->encrypt('o', userPassword: 'u', permissions: 0)->pdf(linearize: false);
    same(13, $client()->build($ins, ['a' => "$FIX/sample.pdf"])->units, 'units');
    foreach (['png', 'markdown', 'toHtml', 'json', 'docx', 'xlsx'] as $o) {
        $client()->build((new Build())->file('a')->$o(), ['a' => "$FIX/sample.pdf"]);
    }
    $client()->build((new Build())->file('a')->split(ranges: [[0, 0]]), ['a' => "$FIX/sample.pdf"]);
    $client()->build((new Build())->file('a')->sign(name: 'N', location: 'L', contact: 'C', field: 'F'), ['a' => "$FIX/sample.pdf"]);
};

// ── run ─────────────────────────────────────────────────────────────────────────────────
$passed = 0;
$failed = 0;
foreach ($tests as $name => $fn) {
    try {
        reset_mock();
        $fn();
        $passed++;
        echo "ok   $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL $name: " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}
echo "\nphp: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
