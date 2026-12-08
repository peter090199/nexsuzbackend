<?php

namespace App\Services;

use App\Models\ContactInquiry;
use App\Models\ContactInquiryMessage;
use App\Support\MimeMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Contact Inquiries: reads visitors' email answers from the business mailbox (IMAP) and adds them to the conversation.
 *
 *  - the mailbox is opened READ-ONLY: nothing is marked as read, moved or deleted in Gmail / Hostinger
 *  - an email belongs to an inquiry when its In-Reply-To / References name a reply we sent (exact match), or, as a
 *    fallback, when its subject carries the inquiry number (INQ-000123) and it comes from the visitor's address
 *  - every email is added once (its Message-ID is stored); unrelated mail, auto-replies and our own mail are skipped
 *  - an answer marks the inquiry unread and "new" again (and brings it back from the archive / closed)
 *  - the password is never logged or returned
 */
class ContactInboxService
{
    public const DISK = 'local';
    private const EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'txt', 'csv'];
    private const MAX_FILES = 10;
    private const MAX_FILE_BYTES = 10 * 1024 * 1024;
    private const MAX_PER_CHECK = 200;
    private const LAST_KEY = 'contact-inbox:last-check';

    /** SMTP host => IMAP host, so Gmail and Hostinger work without CONTACT_IMAP_HOST */
    private const IMAP_FOR_SMTP = [
        'smtp.gmail.com' => 'imap.gmail.com', 'smtp-relay.gmail.com' => 'imap.gmail.com',
        'smtp.hostinger.com' => 'imap.hostinger.com', 'smtp.titan.email' => 'imap.titan.email',
        'smtp.office365.com' => 'outlook.office365.com', 'smtp-mail.outlook.com' => 'outlook.office365.com',
        'smtp.mail.yahoo.com' => 'imap.mail.yahoo.com', 'smtp.zoho.com' => 'imap.zoho.com',
    ];

    private function cfg(): array { return (array) config('mail.contact_imap'); }

    public function host(): ?string
    {
        $h = trim((string) ($this->cfg()['host'] ?? ''));
        if ($h !== '') { return strtolower($h); }
        $smtp = strtolower(trim((string) config('mail.mailers.contact.host')));

        return self::IMAP_FOR_SMTP[$smtp] ?? null;
    }

    /** what is missing to read the mailbox (names only, never values) */
    public function missing(): array
    {
        $c = $this->cfg();
        $m = [];
        if (!function_exists('imap_open')) { $m[] = 'the PHP imap extension (enable extension=imap in php.ini)'; }
        if (!$this->host()) { $m[] = 'CONTACT_IMAP_HOST'; }
        if (trim((string) ($c['username'] ?? '')) === '') { $m[] = 'CONTACT_IMAP_USERNAME (or CONTACT_MAIL_USERNAME)'; }
        if (trim((string) ($c['password'] ?? '')) === '') { $m[] = 'CONTACT_IMAP_PASSWORD (or CONTACT_MAIL_PASSWORD)'; }

        return $m;
    }

    public function enabled(): bool { return (bool) ($this->cfg()['enabled'] ?? true); }

    public function configured(): bool { return $this->enabled() && $this->missing() === []; }

    /** safe description for the admin page */
    public function status(): array
    {
        return [
            'enabled' => $this->enabled(), 'configured' => $this->configured(), 'missing' => $this->enabled() ? $this->missing() : [],
            'host' => $this->host(), 'mailbox' => (string) ($this->cfg()['mailbox'] ?? 'INBOX'), 'last_check' => Cache::get(self::LAST_KEY),
        ];
    }

    // ------------------------------------------------------------------ reading the mailbox

    /** Check the mailbox once. Returns ok, how many emails were looked at and how many answers were added. */
    public function check(): array
    {
        if (!$this->enabled()) { return $this->remember(['ok' => false, 'checked' => 0, 'added' => 0, 'message' => 'Reading email replies is switched off (CONTACT_IMAP_ENABLED=false).']); }
        if (!$this->configured()) { return $this->remember(['ok' => false, 'checked' => 0, 'added' => 0, 'message' => 'Reading email replies is not set up. Missing: ' . implode(', ', $this->missing()) . '.']); }

        $c = $this->cfg();
        $flags = '/imap' . match (strtolower((string) $c['encryption'])) { 'ssl' => '/ssl', 'tls' => '/tls', default => '/notls' }
            . (($c['validate_cert'] ?? true) ? '' : '/novalidate-cert');
        $ref = '{' . $this->host() . ':' . (int) $c['port'] . $flags . '}';

        imap_timeout(IMAP_OPENTIMEOUT, 15);
        imap_timeout(IMAP_READTIMEOUT, 30);
        $mbox = @imap_open($ref . ($c['mailbox'] ?: 'INBOX'), (string) $c['username'], (string) $c['password'], OP_READONLY, 1);
        if (!$mbox) {
            $why = $this->explain((string) (imap_last_error() ?: ''));
            imap_errors(); imap_alerts();                                  // clear the queue so PHP does not print them

            return $this->remember(['ok' => false, 'checked' => 0, 'added' => 0, 'message' => $why]);
        }

        $checked = 0;
        $added = 0;
        try {
            $since = now()->subDays(max(1, (int) ($c['lookback_days'] ?? 7)))->format('j-M-Y');
            $uids = imap_search($mbox, 'SINCE "' . $since . '"', SE_UID) ?: [];
            sort($uids);
            // the newest emails if there are many, added oldest first so a conversation keeps its order
            foreach (array_slice($uids, -self::MAX_PER_CHECK) as $uid) {
                $checked++;
                try {
                    $head = (string) imap_fetchheader($mbox, $uid, FT_UID);
                    // cheap test on the headers before downloading the body
                    if (!$this->mightBelong($head)) { continue; }
                    $raw = $head . (string) imap_body($mbox, $uid, FT_UID | FT_PEEK);
                    if ($this->ingest($raw)) { $added++; }
                } catch (Throwable $e) {
                    Log::warning('contact-inbox: could not read one email', ['uid' => $uid, 'error' => class_basename($e) . ': ' . Str::limit($e->getMessage(), 200)]);
                }
            }
        } finally {
            @imap_close($mbox);
            imap_errors(); imap_alerts();
        }

        if ($added) { Log::info('contact-inbox: answers added', ['added' => $added, 'checked' => $checked]); }

        return $this->remember(['ok' => true, 'checked' => $checked, 'added' => $added,
            'message' => $added ? "{$added} new " . Str::plural('reply', $added) . ' added.' : 'No new replies.']);
    }

    private function remember(array $r): array
    {
        Cache::put(self::LAST_KEY, ['at' => now()->toIso8601String(), 'ok' => $r['ok'], 'added' => $r['added'], 'message' => $r['message']], now()->addDays(7));

        return $r;
    }

    /** a reply to one of our messages or a subject with an inquiry number: worth downloading */
    private function mightBelong(string $head): bool
    {
        return (bool) preg_match('/INQ-\d{6}/i', $head) || (bool) preg_match('/^(In-Reply-To|References):/mi', $head);
    }

    private function explain(string $raw): string
    {
        $r = strtolower($raw);

        return match (true) {
            $raw === '' => 'Could not open the mailbox.',
            str_contains($r, 'authenticat') || str_contains($r, 'invalid credentials') || str_contains($r, 'login failed') || str_contains($r, 'no login')
                => 'The mailbox rejected the sign-in. For Gmail use a Google App Password and make sure IMAP is on (Gmail settings, Forwarding and POP/IMAP).',
            str_contains($r, 'certificate') => 'The mail server certificate could not be verified. Check CONTACT_IMAP_HOST, or set CONTACT_IMAP_VALIDATE_CERT=false for a self-signed server.',
            str_contains($r, 'timed out') || str_contains($r, 'timeout') => 'Timed out connecting to ' . $this->host() . '. Check CONTACT_IMAP_PORT (993 with ssl) and that the server allows outgoing IMAP.',
            str_contains($r, 'no such host') || str_contains($r, 'host not found') || str_contains($r, "can't connect") || str_contains($r, 'connection refused')
                => 'Could not connect to ' . $this->host() . '. Check CONTACT_IMAP_HOST and CONTACT_IMAP_PORT.',
            str_contains($r, 'mailbox') || str_contains($r, 'folder') => 'The folder "' . ($this->cfg()['mailbox'] ?? 'INBOX') . '" was not found. Check CONTACT_IMAP_MAILBOX.',
            default => 'Could not open the mailbox (' . Str::limit($raw, 120) . ').',
        };
    }

    // ------------------------------------------------------------------ one email

    /** Add one raw email to its inquiry. Returns the new message, or null when it does not belong / was added before. */
    public function ingest(string $raw): ?ContactInquiryMessage
    {
        $mail = MimeMessage::parse($raw);
        $id = $mail->messageId();
        $from = $mail->from();

        if (!$from['email'] || $mail->isAutomatic() || $this->isOurs($from['email'])) { return null; }
        if ($id && ContactInquiryMessage::where('message_id', $id)->exists()) { return null; }

        $inquiry = $this->match($mail, $from['email']);
        if (!$inquiry) { return null; }

        $body = $mail->replyText();
        $stored = $this->storeAttachments($inquiry, $mail->attachments);
        if ($body === '' && !$stored) { return null; }

        $at = $mail->date();
        // the email's own time, in the app's time zone (an email says e.g. +0800; the database stores app time)
        $at = $at && $at->getTimestamp() <= time() + 300 ? \Illuminate\Support\Carbon::instance($at)->setTimezone(config('app.timezone')) : now();
        // shown in the order it was written; only a wrong sender clock could put it above the original inquiry
        if ($inquiry->created_at && $at->lt($inquiry->created_at)) { $at = $inquiry->created_at->copy()->addSecond(); }

        $msg = new ContactInquiryMessage([
            'inquiry_id' => $inquiry->id, 'direction' => 'in', 'from_email' => $from['email'], 'from_name' => Str::limit((string) ($from['name'] ?? $inquiry->name), 120, ''),
            'to_email' => (string) (config('mail.contact_from.address') ?: $this->cfg()['username']), 'subject' => Str::limit($mail->subject() ?: $inquiry->subject, 190, ''),
            'body' => Str::limit($body, 60000, ''), 'is_html' => false, 'status' => 'received', 'attachments' => $stored ?: null,
            'message_id' => $id ? Str::limit($id, 255, '') : null, 'source' => 'email',
        ]);
        $msg->created_at = $at;
        $msg->updated_at = now();
        $msg->save();

        // the visitor answered: it needs attention again
        $inquiry->read_at = null;
        $inquiry->status = 'new';
        $inquiry->archived_at = null;
        $inquiry->archived_by = null;
        $inquiry->last_activity_at = now();
        $inquiry->save();

        Log::info('contact-inbox: answer added', ['inquiry' => $inquiry->inquiry_no, 'message' => $msg->id, 'attachments' => count($stored)]);

        return $msg;
    }

    private function isOurs(string $email): bool
    {
        $ours = array_filter(array_map(fn ($v) => strtolower(trim((string) $v)), [config('mail.contact_from.address'), $this->cfg()['username'] ?? null, config('mail.mailers.contact.username')]));

        return in_array(strtolower($email), $ours, true);
    }

    private function match(MimeMessage $mail, string $from): ?ContactInquiry
    {
        // 1. exact: the email answers a message we sent (or one we already received) in this conversation
        $refs = $mail->referencedIds();
        if ($refs) {
            $known = ContactInquiryMessage::whereIn('message_id', $refs)->orderByDesc('id')->value('inquiry_id');
            if ($known) { return ContactInquiry::find($known); }
        }
        // 2. fallback: the inquiry number in the subject, from the visitor's own address
        if (preg_match('/INQ-(\d{6})/i', $mail->subject(), $x)) {
            $i = ContactInquiry::where('inquiry_no', 'INQ-' . $x[1])->first();
            if ($i && strcasecmp(trim($i->email), $from) === 0) { return $i; }
        }
        // 3. fallback for conversations whose replies carry no id or number (sent before those existed, or a mail app
        //    that drops headers): from the visitor's own address, with the subject of the inquiry or of one of our replies
        $subject = self::baseSubject($mail->subject());
        if ($subject !== '') {
            $candidates = ContactInquiry::where('email', $from)->orderByDesc('last_activity_at')->orderByDesc('id')->limit(50)->get();
            foreach ($candidates as $i) {
                if (self::baseSubject($i->subject) === $subject) { return $i; }
                $sent = ContactInquiryMessage::where('inquiry_id', $i->id)->where('direction', 'out')->pluck('subject');
                foreach ($sent as $s) { if (self::baseSubject((string) $s) === $subject) { return $i; } }
            }
        }

        return null;
    }

    /** "RE: Fwd: Re[2]: Pricing question [INQ-000123]" → "pricing question" */
    public static function baseSubject(string $s): string
    {
        $s = preg_replace('/\[INQ-\d{6}\]/i', '', $s);
        $s = preg_replace('/^\s*(\[[^\]]*contact\]\s*)/i', '', $s);                 // "[Nexsuz contact] …" on the notice
        do {
            $before = $s;
            $s = preg_replace('/^\s*(re|fw|fwd|aw|wg|sv|vs|antw|rif|r|tr)(\[\d+\]|\(\d+\))?\s*:\s*/iu', '', $s);
        } while ($s !== $before);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
    }

    /** @return array<int,array{name:string,size:int,mime:string,path:string}> */
    private function storeAttachments(ContactInquiry $i, array $files): array
    {
        $folder = "contact-inquiries/{$i->id}/" . Str::uuid();
        $out = [];
        foreach ($files as $f) {
            if (count($out) >= self::MAX_FILES) { break; }
            $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
            $size = strlen($f['content']);
            if (!in_array($ext, self::EXT, true) || $size === 0 || $size > self::MAX_FILE_BYTES) { continue; }   // unsafe or too big: left in the mailbox
            $name = Str::limit(preg_replace('/[^A-Za-z0-9._ \-]/', '_', pathinfo($f['name'], PATHINFO_FILENAME)), 80, '') . '.' . $ext;
            $path = $folder . '/' . Str::random(8) . '-' . str_replace(' ', '_', $name);
            Storage::disk(self::DISK)->put($path, $f['content']);
            $out[] = ['name' => $name, 'size' => $size, 'mime' => $f['mime'] ?: 'application/octet-stream', 'path' => $path];
        }

        return $out;
    }
}
