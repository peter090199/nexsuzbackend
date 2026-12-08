<?php

namespace App\Support;

/**
 * A small, dependency-free reader for one raw email (RFC 5322 / MIME), enough for Contact Inquiries:
 * headers, sender, subject, date, Message-ID / In-Reply-To / References, the text and HTML bodies and attachments.
 * Multipart messages are walked recursively; base64 and quoted-printable are decoded and text is converted to UTF-8.
 */
class MimeMessage
{
    /** @var array<string,string> lower-case header name => unfolded, still encoded value (first occurrence) */
    public array $headers = [];
    public ?string $text = null;
    public ?string $html = null;
    /** @var array<int,array{name:string,mime:string,content:string}> */
    public array $attachments = [];

    public static function parse(string $raw): self
    {
        $m = new self();
        [$head, $body] = self::split($raw);
        $m->headers = self::headers($head);
        $m->walk($m->headers, $body, 0);

        return $m;
    }

    // ------------------------------------------------------------------ accessors

    public function header(string $name): ?string
    {
        $v = $this->headers[strtolower($name)] ?? null;

        return $v === null ? null : self::decodeWords($v);
    }

    public function subject(): string { return trim((string) $this->header('subject')); }

    /** the Message-ID without angle brackets, lower-cased */
    public function messageId(): ?string { return self::ids((string) ($this->headers['message-id'] ?? ''))[0] ?? null; }

    /** every id named in In-Reply-To and References, newest first */
    public function referencedIds(): array
    {
        $ids = array_merge(self::ids((string) ($this->headers['in-reply-to'] ?? '')), array_reverse(self::ids((string) ($this->headers['references'] ?? ''))));

        return array_values(array_unique($ids));
    }

    /** @return array{email:?string,name:?string} */
    public function from(): array
    {
        $v = (string) $this->header('from');
        if (preg_match('/^\s*"?(.*?)"?\s*<([^>]+)>/', $v, $x)) {
            return ['email' => self::email($x[2]), 'name' => trim($x[1]) !== '' ? trim($x[1]) : null];
        }

        return ['email' => self::email($v), 'name' => null];
    }

    public function date(): ?\DateTimeImmutable
    {
        $d = $this->headers['date'] ?? null;
        if (!$d) { return null; }
        try {
            return new \DateTimeImmutable(preg_replace('/\s*\(.*\)\s*$/', '', $d));
        } catch (\Throwable) {
            return null;
        }
    }

    /** true for auto-replies (out of office, bounces, mailing lists) that must not reopen a conversation */
    public function isAutomatic(): bool
    {
        $auto = strtolower((string) ($this->headers['auto-submitted'] ?? ''));
        if ($auto !== '' && $auto !== 'no') { return true; }
        if (isset($this->headers['x-autoreply']) || isset($this->headers['x-autorespond'])) { return true; }
        $prec = strtolower((string) ($this->headers['precedence'] ?? ''));
        if (in_array($prec, ['bulk', 'junk', 'auto_reply', 'list'], true)) { return true; }
        $from = strtolower((string) $this->from()['email']);

        return str_starts_with($from, 'mailer-daemon@') || str_starts_with($from, 'postmaster@');
    }

    /** the readable answer: plain text (or the HTML as text), with the quoted earlier conversation removed */
    public function replyText(): string
    {
        $text = $this->text ?? ($this->html !== null ? HtmlSanitizer::toText($this->html) : '');

        return self::stripQuoted($text);
    }

    // ------------------------------------------------------------------ parsing

    /** @return array{0:string,1:string} header block and body */
    private static function split(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        $pos = strpos($raw, "\n\n");

        return $pos === false ? [$raw, ''] : [substr($raw, 0, $pos), substr($raw, $pos + 2)];
    }

    /** @return array<string,string> */
    private static function headers(string $head): array
    {
        $out = [];
        $head = preg_replace("/\n[ \t]+/", ' ', $head);      // unfold
        foreach (explode("\n", $head) as $line) {
            if (!str_contains($line, ':')) { continue; }
            [$k, $v] = explode(':', $line, 2);
            $k = strtolower(trim($k));
            if ($k !== '' && !isset($out[$k])) { $out[$k] = trim($v); }
        }

        return $out;
    }

    /** a header parameter such as boundary="x" or charset=utf-8 (RFC 2231 continuations are joined) */
    private static function param(string $header, string $name): ?string
    {
        if (preg_match('/(?:^|;)\s*' . preg_quote($name, '/') . '\*?=\s*("([^"]*)"|[^;\s]+)/i', $header, $x)) {
            $v = isset($x[2]) && $x[2] !== '' ? $x[2] : trim($x[1], '"');
            if (preg_match("/^([\w-]+)''(.*)$/", $v, $e)) { $v = self::toUtf8(rawurldecode($e[2]), $e[1]); }   // RFC 2231

            return $v;
        }
        $parts = [];
        if (preg_match_all('/' . preg_quote($name, '/') . '\*(\d+)\*?=\s*("([^"]*)"|[^;\s]+)/i', $header, $all, PREG_SET_ORDER)) {
            foreach ($all as $p) { $parts[(int) $p[1]] = isset($p[3]) && $p[3] !== '' ? $p[3] : trim($p[2], '"'); }
            ksort($parts);
            $v = implode('', $parts);
            if (preg_match("/^([\w-]+)''(.*)$/", $v, $e)) { $v = self::toUtf8(rawurldecode($e[2]), $e[1]); }

            return $v;
        }

        return null;
    }

    private function walk(array $headers, string $body, int $depth): void
    {
        if ($depth > 8) { return; }
        $type = strtolower(trim(explode(';', $headers['content-type'] ?? 'text/plain')[0]));
        $ctype = $headers['content-type'] ?? '';

        if (str_starts_with($type, 'multipart/')) {
            $boundary = self::param($ctype, 'boundary');
            if (!$boundary) { return; }
            $chunks = preg_split('/^--' . preg_quote($boundary, '/') . '(?:--)?[ \t]*$/m', $body);
            array_shift($chunks);                                              // preamble
            foreach ($chunks as $chunk) {
                $chunk = ltrim($chunk, "\n");
                if (trim($chunk) === '') { continue; }
                [$h, $b] = self::split($chunk);
                $this->walk(self::headers($h), $b, $depth + 1);
            }

            return;
        }
        if ($type === 'message/rfc822') { return; }                           // forwarded mail: not part of the answer

        $content = self::decodeBody($body, strtolower(trim($headers['content-transfer-encoding'] ?? '')));
        $disp = strtolower($headers['content-disposition'] ?? '');
        $name = self::param($headers['content-disposition'] ?? '', 'filename') ?? self::param($ctype, 'name');
        $name = $name !== null ? self::decodeWords($name) : null;

        if (str_starts_with($disp, 'attachment') || ($name !== null && !in_array($type, ['text/plain', 'text/html'], true))) {
            $this->attachments[] = ['name' => $name ?: 'attachment', 'mime' => $type ?: 'application/octet-stream', 'content' => $content];

            return;
        }
        if ($type === 'text/plain' && $this->text === null) {
            $this->text = self::toUtf8($content, self::param($ctype, 'charset'));
        } elseif ($type === 'text/html' && $this->html === null) {
            $this->html = self::toUtf8($content, self::param($ctype, 'charset'));
        }
    }

    private static function decodeBody(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode(preg_replace('/\s+/', '', $body)),
            'quoted-printable' => quoted_printable_decode(str_replace("\n", "\r\n", $body)),
            default => $body,
        };
    }

    private static function toUtf8(string $s, ?string $charset): string
    {
        $charset = strtoupper(trim((string) $charset, " \"'"));
        if ($charset === '' || $charset === 'UTF-8' || $charset === 'US-ASCII') {
            return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        }
        try {
            $out = @mb_convert_encoding($s, 'UTF-8', $charset);
        } catch (\Throwable) {
            $out = false;
        }

        return is_string($out) ? $out : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }

    /** =?utf-8?B?...?= / =?iso-8859-1?Q?...?= encoded words to UTF-8 */
    public static function decodeWords(string $v): string
    {
        if (!str_contains($v, '=?')) { return $v; }
        $v = preg_replace('/\?=\s+=\?/', '?==?', $v);                         // whitespace between words is not shown

        return preg_replace_callback('/=\?([^?]+)\?([bqBQ])\?([^?]*)\?=/', function ($x) {
            $data = strtoupper($x[2]) === 'B' ? (string) base64_decode($x[3]) : quoted_printable_decode(str_replace('_', ' ', $x[3]));

            return self::toUtf8($data, $x[1]);
        }, $v);
    }

    /** <a@b> <c@d> → ['a@b', 'c@d'] (lower-case) */
    private static function ids(string $v): array
    {
        preg_match_all('/<([^<>\s]+)>/', $v, $x);

        return array_map('strtolower', $x[1]);
    }

    private static function email(string $v): ?string
    {
        $v = strtolower(trim($v, " \t<>\"'"));

        return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : null;
    }

    /** remove the quoted earlier conversation ("On … wrote:", "> …", Outlook "From: … Sent: …") and signatures */
    public static function stripQuoted(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $text);
        $out = [];
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            $line = $lines[$i];
            $t = trim($line);
            // "On Mon, 8 Dec 2026 at 10:00, Nexsuz <x@y> wrote:" (may wrap onto the next line)
            $two = $t . ' ' . trim($lines[$i + 1] ?? '');
            if (preg_match('/^(On|El|Le|Am|Op|Il|Em)\s.+(wrote|escribió|a écrit|schrieb|schreef|ha scritto|escreveu)\s*:\s*$/iu', $t)
                || preg_match('/^(On|El|Le|Am)\s.+(wrote|escribió|a écrit|schrieb)\s*:\s*$/iu', $two)) { break; }
            if (preg_match('/^-{2,}\s*(Original Message|Forwarded message)\s*-{2,}/i', $t)) { break; }
            if (preg_match('/^_{8,}$/', $t)) { break; }                                       // Outlook separator
            if (preg_match('/^From:\s.+/i', $t) && preg_match('/^(Sent|Date):\s/i', trim($lines[$i + 1] ?? ''))) { break; }
            if (str_starts_with($t, '>')) { continue; }
            if ($t === '--' || $t === '-- ') { break; }                                       // signature delimiter
            $out[] = rtrim($line);
        }
        $result = trim(implode("\n", $out));
        $result = preg_replace("/\n{3,}/", "\n\n", $result);

        return $result !== '' ? $result : trim($text);
    }
}
