<?php

declare(strict_types=1);

namespace Nexdevit\NexPdfCloud;

/**
 * Fluent builder for `/v1/build` instructions. Every method returns the builder.
 *
 *     $ins = (new Build())
 *         ->file('doc', pages: [0, -1])
 *         ->redact('email', mode: 'pattern')
 *         ->watermark('CONFIDENTIAL')
 *         ->pdf(linearize: true);
 *
 * Optional fields are left out when not given; `actions` is left out when empty and `output`
 * until one is set (the last output call wins).
 */
final class Build implements \JsonSerializable
{
    /** @var list<array<string, mixed>> */
    private array $parts = [];
    /** @var list<array<string, mixed>> */
    private array $actions = [];
    /** @var array<string, mixed>|null */
    private ?array $output = null;

    public static function create(): self
    {
        return new self();
    }

    // ── Parts ───────────────────────────────────────────────────────────────────────────

    /**
     * An uploaded file, read from the multipart field `$name`.
     *
     * @param array{start:int,end:int}|array{0:int,1:int}|null $pages first and last page,
     *        0-based and inclusive; negative counts from the end (-1 = last)
     */
    public function file(string $name, ?array $pages = null, ?string $password = null): self
    {
        $part = ['file' => $name];
        if ($pages !== null) {
            $part['pages'] = self::range($pages);
        }
        if ($password !== null) {
            $part['password'] = $password;
        }
        $this->parts[] = $part;
        return $this;
    }

    /** An HTML page, read from the multipart field `$name`, converted to PDF. */
    public function html(string $name, ?array $pages = null): self
    {
        $part = ['html' => $name];
        if ($pages !== null) {
            $part['pages'] = self::range($pages);
        }
        $this->parts[] = $part;
        return $this;
    }

    // ── Actions ─────────────────────────────────────────────────────────────────────────

    /** Adds a searchable text layer, e.g. `ocr('eng+por')`. */
    public function ocr(?string $languages = null): self
    {
        return $this->action('ocr', ['languages' => $languages]);
    }

    public function watermark(string $text): self
    {
        return $this->action('watermark', ['text' => $text]);
    }

    /** @param list<int>|null $pages 0-based page indices; all pages when null */
    public function rotate(int $degrees, ?array $pages = null): self
    {
        return $this->action('rotate', ['degrees' => $degrees, 'pages' => $pages === null ? null : array_values($pages)]);
    }

    /** @param list<int> $pages 0-based page indices */
    public function deletePages(array $pages): self
    {
        return $this->action('delete_pages', ['pages' => array_values($pages)]);
    }

    public function flattenAnnotations(): self
    {
        return $this->action('flatten_annotations');
    }

    public function flattenForms(): self
    {
        return $this->action('flatten_forms');
    }

    /** @param array<string, mixed> $values field name => value */
    public function fillForm(array $values): self
    {
        return $this->action('fill_form', ['values' => (object) $values]);
    }

    /** @param 'text'|'regex'|'pattern'|null $mode */
    public function redact(string $query, ?string $mode = null, ?bool $fillWhite = null): self
    {
        return $this->action('redact', ['query' => $query, 'mode' => $mode, 'fill_white' => $fillWhite]);
    }

    /** PDF/A conversion; `$level` is one of 1a, 1b, 2a, 2b, 2u, 3a, 3b, 3u. */
    public function pdfa(?string $level = null): self
    {
        return $this->action('pdfa', ['level' => $level]);
    }

    /** PDF/UA tagging; `$part` is 1 or 2. */
    public function pdfua(?int $part = null, ?string $lang = null): self
    {
        return $this->action('pdfua', ['part' => $part, 'lang' => $lang]);
    }

    public function optimize(): self
    {
        return $this->action('optimize');
    }

    /** Must be the last action, with PDF output. */
    public function encrypt(string $ownerPassword, ?string $userPassword = null, ?int $permissions = null): self
    {
        return $this->action('encrypt', [
            'owner_password' => $ownerPassword,
            'user_password' => $userPassword,
            'permissions' => $permissions,
        ]);
    }

    /**
     * Signs the PDF. Must be the last action, with PDF output that is not linearized.
     *
     * @param string|null $certificate the multipart field of an uploaded PKCS#12 file; without
     *        it the server signs with a self-signed certificate
     * @param array{page?:int,rect:list<int|float>,text?:string}|null $appearance a visible
     *        signature: `rect` is [llx, lly, urx, ury]
     * @param string|null $level the PAdES level: `B-B` (the default), `B-T`, `B-LT` or `B-LTA`
     * @param string|null $policy a signature policy: `icp-brasil` (ICP-Brasil AD-RB at `B-B`,
     *        AD-RT from `B-T`)
     * @param array{url:string,username?:string,password?:string,token?:string}|null $timestampAuthority
     *        your own RFC 3161 time-stamp authority (for example an ICP-Brasil ACT), with HTTP
     *        Basic (`username`, `password`) or a bearer `token`; needs level `B-T` or above, and
     *        credentials only go over https
     */
    public function sign(
        ?string $certificate = null,
        ?string $password = null,
        ?string $name = null,
        ?string $reason = null,
        ?string $location = null,
        ?string $contact = null,
        ?string $field = null,
        ?array $appearance = null,
        ?string $level = null,
        ?string $policy = null,
        ?array $timestampAuthority = null,
    ): self {
        if ($timestampAuthority !== null) {
            $timestampAuthority = self::present([
                'url' => $timestampAuthority['url'] ?? null,
                'username' => $timestampAuthority['username'] ?? null,
                'password' => $timestampAuthority['password'] ?? null,
                'token' => $timestampAuthority['token'] ?? null,
            ]);
        }
        if ($appearance !== null) {
            $appearance = self::present([
                'page' => $appearance['page'] ?? null,
                'rect' => array_values($appearance['rect'] ?? []),
                'text' => $appearance['text'] ?? null,
            ]);
        }
        return $this->action('sign', [
            'certificate' => $certificate,
            'password' => $password,
            'name' => $name,
            'reason' => $reason,
            'location' => $location,
            'contact' => $contact,
            'field' => $field,
            'appearance' => $appearance,
            'level' => $level,
            'policy' => $policy,
            'timestamp_authority' => $timestampAuthority,
        ]);
    }

    // ── Output (last call wins) ─────────────────────────────────────────────────────────

    public function pdf(?bool $linearize = null): self
    {
        return $this->out('pdf', ['linearize' => $linearize]);
    }

    /** @param int|float|null $dpi */
    public function png(?int $page = null, int|float|null $dpi = null): self
    {
        return $this->out('png', ['page' => $page, 'dpi' => $dpi]);
    }

    public function markdown(): self
    {
        return $this->out('markdown');
    }

    /** HTML output (named `toHtml` because `html()` adds an HTML part). */
    public function toHtml(): self
    {
        return $this->out('html');
    }

    public function json(): self
    {
        return $this->out('json');
    }

    public function docx(): self
    {
        return $this->out('docx');
    }

    public function xlsx(): self
    {
        return $this->out('xlsx');
    }

    /**
     * A ZIP of PDFs. Give exactly one of `$every` (pages per part) or `$ranges` (a list of
     * `['start' => …, 'end' => …]` or `[start, end]`, 0-based; negative counts from the end).
     */
    public function split(?int $every = null, ?array $ranges = null): self
    {
        if (($every === null) === ($ranges === null)) {
            throw new NexPdfCloudException(0, 'invalid_request', 'split needs exactly one of every or ranges');
        }
        return $this->out('split', [
            'every' => $every,
            'ranges' => $ranges === null ? null : array_map(self::range(...), array_values($ranges)),
        ]);
    }

    // ── Result ──────────────────────────────────────────────────────────────────────────

    /** The plain structure sent as `instructions`. */
    public function toArray(): array
    {
        $out = ['parts' => $this->parts];
        if ($this->actions !== []) {
            $out['actions'] = $this->actions;
        }
        if ($this->output !== null) {
            $out['output'] = $this->output;
        }
        return $out;
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** The instructions as JSON text. */
    public function toJson(): string
    {
        return Client::encodeJson($this->toArray());
    }

    private function action(string $type, array $fields = []): self
    {
        $this->actions[] = ['type' => $type] + self::present($fields);
        return $this;
    }

    private function out(string $type, array $fields = []): self
    {
        $this->output = ['type' => $type] + self::present($fields);
        return $this;
    }

    private static function present(array $fields): array
    {
        return array_filter($fields, static fn ($v) => $v !== null);
    }

    /** @internal `[start, end]` or `['start' => …, 'end' => …]` as `['start' => …, 'end' => …]`. */
    public static function range(array $pages): array
    {
        if (array_key_exists('start', $pages) && array_key_exists('end', $pages)) {
            return ['start' => (int) $pages['start'], 'end' => (int) $pages['end']];
        }
        if (array_is_list($pages) && count($pages) === 2) {
            return ['start' => (int) $pages[0], 'end' => (int) $pages[1]];
        }
        throw new NexPdfCloudException(0, 'invalid_request', 'pages is [start, end] or [\'start\' => …, \'end\' => …]');
    }
}
