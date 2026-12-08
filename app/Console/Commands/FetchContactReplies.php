<?php

namespace App\Console\Commands;

use App\Services\ContactInboxService;
use Illuminate\Console\Command;

/** Contact Inquiries: read visitors' email answers from the business mailbox (scheduled every minute). */
class FetchContactReplies extends Command
{
    protected $signature = 'contact:fetch-replies';
    protected $description = 'Read visitors\' email replies from the business mailbox (IMAP, read-only) into Contact Inquiries';

    public function handle(ContactInboxService $inbox): int
    {
        if (!$inbox->configured()) {
            // quiet when it is simply not set up, so the scheduler log does not fill up
            $this->line('Skipped: ' . ($inbox->enabled() ? 'missing ' . implode(', ', $inbox->missing()) : 'switched off') . '.');

            return self::SUCCESS;
        }
        $r = $inbox->check();
        $this->line(($r['ok'] ? 'OK' : 'FAILED') . ": {$r['message']} (looked at {$r['checked']})");

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
