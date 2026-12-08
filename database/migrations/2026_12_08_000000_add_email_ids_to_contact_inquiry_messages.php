<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contact Inquiries: email replies come back into the conversation.
 *  - message_id: the RFC 5322 Message-ID of a reply we sent (so answers can be matched by In-Reply-To / References)
 *    or of an answer we read from the mailbox (so it is never added twice)
 *  - source: form (website Contact Us form), email (read from the mailbox) or null (replies sent from Nexsuz)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_inquiry_messages', function (Blueprint $t) {
            if (!Schema::hasColumn('contact_inquiry_messages', 'message_id')) {
                $t->string('message_id', 255)->nullable()->after('attachments')->index();
            }
            if (!Schema::hasColumn('contact_inquiry_messages', 'source')) {
                $t->string('source', 10)->nullable()->after('message_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('contact_inquiry_messages', function (Blueprint $t) {
            if (Schema::hasColumn('contact_inquiry_messages', 'source')) { $t->dropColumn('source'); }
            if (Schema::hasColumn('contact_inquiry_messages', 'message_id')) { $t->dropIndex(['message_id']); $t->dropColumn('message_id'); }
        });
    }
};
