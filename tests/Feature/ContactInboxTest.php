<?php

namespace Tests\Feature;

use App\Mail\ContactReply;
use App\Models\ContactInquiry;
use App\Models\ContactInquiryMessage;
use App\Models\User;
use App\Services\ContactInboxService;
use App\Support\MimeMessage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Contact Inquiries: visitors' email answers read from the business mailbox come back into the conversation. */
class ContactInboxTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['mail.mailers.contact' => ['transport' => 'smtp', 'host' => 'smtp.gmail.com', 'port' => 465, 'encryption' => 'ssl', 'username' => 'sender@gmail.test',
            'password' => 'APP-PASSWORD-SECRET', 'scheme' => 'smtps'], 'mail.contact_from' => ['address' => 'sender@gmail.test', 'name' => 'Nexsuz Website'],
            'mail.contact_imap' => ['enabled' => true, 'host' => null, 'port' => 993, 'encryption' => 'ssl', 'validate_cert' => true,
                'username' => 'sender@gmail.test', 'password' => 'APP-PASSWORD-SECRET', 'mailbox' => 'INBOX', 'lookback_days' => 7]]);
    }

    private function actAs(string $role): User
    {
        static $next = 898000;
        $code = $next += random_int(1, 40);
        $u = User::forceCreate(['fname' => 'Ada', 'lname' => 'Admin', 'fullname' => 'Ada Admin', 'role_code' => $role, 'email' => "x$code@example.test",
            'password' => bcrypt('pw'), 'status' => 'A', 'code' => $code, 'coverphoto' => '']);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);

        return $u;
    }

    /** a website inquiry plus one administrator reply; returns [inquiry, our reply's Message-ID] */
    private function conversation(): array
    {
        Mail::fake();
        $this->postJson('/api/contact-message', ['fullName' => 'Vera Visitor', 'email' => 'vera@example.test', 'phone' => '',
            'subject' => 'Pricing question', 'message' => 'How much is the plan?'])->assertOk();
        $i = ContactInquiry::latest('id')->firstOrFail();
        $this->actAs('DEF-MASTERADMIN');
        $this->postJson("/api/contact-inquiries/{$i->id}/reply", ['subject' => 'Re: Pricing question', 'body' => '<p>It is free.</p>'])->assertOk();
        $out = ContactInquiryMessage::where('inquiry_id', $i->id)->where('direction', 'out')->firstOrFail();

        return [$i->fresh(), $out->message_id];
    }

    private function email(array $h, string $body, string $type = 'text/plain; charset=utf-8', string $enc = '7bit'): string
    {
        $h += ['From' => 'Vera Visitor <vera@example.test>', 'To' => 'sender@gmail.test', 'Subject' => 'Re: Pricing question',
            'Date' => now()->addSeconds(30)->format('D, j M Y H:i:s O'), 'Message-ID' => '<' . uniqid('v', true) . '@mail.example.test>'];
        $lines = [];
        foreach ($h as $k => $v) { if ($v !== null) { $lines[] = "$k: $v"; } }
        $lines[] = 'MIME-Version: 1.0';
        $lines[] = "Content-Type: $type";
        $lines[] = "Content-Transfer-Encoding: $enc";

        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    public function test_a_sent_reply_carries_the_inquiry_number_and_a_message_id_that_is_stored(): void
    {
        [$i, $id] = $this->conversation();
        $out = ContactInquiryMessage::where('inquiry_id', $i->id)->where('direction', 'out')->firstOrFail();
        $this->assertStringContainsString('[' . $i->inquiry_no . ']', $out->subject);
        $this->assertMatchesRegularExpression('/^inq' . $i->id . '\.[a-z0-9]{20}@gmail\.test$/', $id);
        Mail::assertSent(ContactReply::class, fn (ContactReply $m) => $m->messageId === $id && str_contains($m->subjectLine, $i->inquiry_no));
        $this->assertSame('replied', $i->status);
    }

    public function test_an_answer_to_our_reply_is_added_unread_and_reopens_the_inquiry(): void
    {
        [$i, $id] = $this->conversation();
        $raw = $this->email(['In-Reply-To' => "<$id>", 'References' => "<$id>", 'Subject' => 'Re: Pricing question'],
            "Thanks! Can I pay monthly?\r\n\r\nOn Mon, 7 Dec 2026 at 09:00, Nexsuz Website <sender@gmail.test> wrote:\r\n> It is free.\r\n");

        $msg = app(ContactInboxService::class)->ingest($raw);

        $this->assertNotNull($msg);
        $this->assertSame('in', $msg->direction);
        $this->assertSame('email', $msg->source);
        $this->assertSame('vera@example.test', $msg->from_email);
        $this->assertSame('Thanks! Can I pay monthly?', $msg->body, 'the quoted earlier conversation is removed');
        $i->refresh();
        $this->assertNull($i->read_at);
        $this->assertSame('new', $i->status);

        // the API shows it in the conversation
        $res = $this->getJson("/api/contact-inquiries/{$i->id}")->assertOk();
        $this->assertSame('email', collect($res->json('data.messages'))->last()['source']);
    }

    public function test_the_same_email_is_never_added_twice(): void
    {
        [, $id] = $this->conversation();
        $raw = $this->email(['In-Reply-To' => "<$id>", 'Message-ID' => '<same-one@mail.example.test>'], 'Hello again');
        $inbox = app(ContactInboxService::class);
        $this->assertNotNull($inbox->ingest($raw));
        $this->assertNull($inbox->ingest($raw));
    }

    public function test_the_inquiry_number_matches_only_from_the_visitors_own_address(): void
    {
        [$i] = $this->conversation();
        $inbox = app(ContactInboxService::class);
        $subject = 'Re: Pricing question [' . $i->inquiry_no . ']';

        $this->assertNull($inbox->ingest($this->email(['From' => 'Mallory <mallory@evil.test>', 'Subject' => $subject], 'Fake')), 'a stranger cannot post into the inquiry');
        $this->assertNotNull($inbox->ingest($this->email(['From' => 'VERA@example.test', 'Subject' => $subject], 'From another mail app')));
    }

    public function test_an_answer_to_an_older_reply_without_id_or_number_matches_by_visitor_and_subject(): void
    {
        [$i] = $this->conversation();
        // replies sent before ids existed: forget the stored id, the answer names an id we never recorded
        ContactInquiryMessage::where('inquiry_id', $i->id)->update(['message_id' => null]);
        $inbox = app(ContactInboxService::class);
        $old = ['In-Reply-To' => '<CAold123@mail.gmail.com>', 'References' => '<CAold123@mail.gmail.com>'];

        $this->assertNull($inbox->ingest($this->email($old + ['From' => 'Mallory <mallory@evil.test>', 'Subject' => 'Re: Pricing question'], 'Fake')), 'only the visitor');
        $this->assertNull($inbox->ingest($this->email($old + ['Subject' => 'Re: Something else'], 'Other topic')), 'only the same subject');
        $msg = $inbox->ingest($this->email($old + ['Subject' => 'RE: Re: Pricing question'], 'Gmail answer'));
        $this->assertNotNull($msg);
        $this->assertSame($i->id, $msg->inquiry_id);
        $this->assertSame('pricing question', ContactInboxService::baseSubject('Fwd: Re[2]: Pricing   Question [INQ-000123]'));
    }

    public function test_the_email_time_is_stored_in_the_app_time_zone(): void
    {
        [, $id] = $this->conversation();
        $at = now()->addMinute()->setTimezone('Asia/Manila');
        $msg = app(ContactInboxService::class)->ingest($this->email(['In-Reply-To' => "<$id>", 'Date' => $at->format('D, j M Y H:i:s O')], 'Timed'));
        $this->assertSame($at->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'), $msg->fresh()->created_at->format('Y-m-d H:i:s'));
    }

    public function test_unrelated_mail_auto_replies_and_our_own_mail_are_ignored(): void
    {
        [$i, $id] = $this->conversation();
        $inbox = app(ContactInboxService::class);
        $this->assertNull($inbox->ingest($this->email(['Subject' => 'Newsletter'], 'Unrelated')));
        $this->assertNull($inbox->ingest($this->email(['In-Reply-To' => "<$id>", 'Auto-Submitted' => 'auto-replied'], 'I am out of office')));
        $this->assertNull($inbox->ingest($this->email(['In-Reply-To' => "<$id>", 'From' => 'sender@gmail.test'], 'Our own copy')));
        $this->assertSame(0, ContactInquiryMessage::where('inquiry_id', $i->id)->where('source', 'email')->count());
    }

    public function test_multipart_answers_with_encoded_text_and_an_attachment(): void
    {
        [$i, $id] = $this->conversation();
        $b = 'BOUNDARY-1';
        $body = "--$b\r\nContent-Type: multipart/alternative; boundary=\"ALT\"\r\n\r\n"
            . "--ALT\r\nContent-Type: text/plain; charset=iso-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nS=ED, gracias. Adjunto el recibo.\r\n"
            . "--ALT\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>Sí, gracias.</p>\r\n--ALT--\r\n"
            . "--$b\r\nContent-Type: application/pdf; name=\"recibo.pdf\"\r\nContent-Disposition: attachment; filename=\"recibo.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode('%PDF-1.4 test')) . "\r\n"
            . "--$b\r\nContent-Type: application/x-msdownload; name=\"virus.exe\"\r\nContent-Disposition: attachment; filename=\"virus.exe\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode('MZ')) . "\r\n--$b--\r\n";
        $raw = $this->email(['In-Reply-To' => "<$id>", 'Subject' => '=?UTF-8?B?' . base64_encode('Re: Pregunta ✓') . '?='], $body, "multipart/mixed; boundary=\"$b\"");

        $msg = app(ContactInboxService::class)->ingest($raw);

        $this->assertSame('Sí, gracias. Adjunto el recibo.', $msg->body);
        $this->assertSame('Re: Pregunta ✓', $msg->subject);
        $this->assertCount(1, $msg->attachments, 'only allowed file types are kept');
        $this->assertSame('recibo.pdf', $msg->attachments[0]['name']);
        Storage::disk('local')->assertExists($msg->attachments[0]['path']);
    }

    public function test_an_html_only_answer_is_kept_as_plain_text(): void
    {
        $raw = "From: a@b.test\r\nSubject: x\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<div>Hello <b>there</b></div><blockquote>old</blockquote>";
        $m = MimeMessage::parse($raw);
        $this->assertStringContainsString('Hello there', $m->replyText());
        $this->assertSame('a@b.test', $m->from()['email']);
    }

    public function test_mailbox_status_and_check_without_setup_are_clear_and_secret_free(): void
    {
        config(['mail.contact_imap.password' => '', 'mail.mailers.contact.password' => '']);
        $this->actAs('DEF-MASTERADMIN');
        $res = $this->getJson('/api/contact-inquiries/mailbox')->assertOk();
        $this->assertSame('imap.gmail.com', $res->json('data.host'), 'derived from the Gmail SMTP host');
        $this->assertFalse($res->json('data.configured'));

        $res = $this->postJson('/api/contact-inquiries/check-mail')->assertStatus(503);
        $this->assertStringContainsString('CONTACT_IMAP_PASSWORD', $res->json('message'));
        $this->assertStringNotContainsString('APP-PASSWORD-SECRET', $res->getContent());
    }

    public function test_only_administrators_with_the_menu_can_check_the_mailbox(): void
    {
        $this->actAs('DEF-USERS');
        $this->postJson('/api/contact-inquiries/check-mail')->assertForbidden();
    }
}
