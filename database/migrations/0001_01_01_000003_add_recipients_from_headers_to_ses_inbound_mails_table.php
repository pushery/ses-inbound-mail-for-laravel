<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pushery\SesInboundMail\Support\MigrationLocks;
use Pushery\SesInboundMail\Support\TableLookup;

// Whether the recipients of a mail come from headers its sender wrote. A mail found in transit whose
// topmost Received header names no recipient is recorded with the addresses of Delivered-To,
// X-Original-To, To and Cc, which the sender writes and which leave a blind copy out. An application
// that files a mail by its recipients reads it on the mail it is handed. A mail recorded before this
// column reads as one whose recipients SES named.
return new class extends Migration
{
    public function up(): void
    {
        MigrationLocks::bound();

        $add = static function (Blueprint $table): void {
            $table->boolean('recipients_from_headers')->default(false);
        };
        $connection = Schema::getConnection();

        // A copy of this file that runs after the column exists, as one published a second time does,
        // leaves the column as it is. On PostgreSQL the column is looked up in the catalog of the table
        // a query finds along the search_path: the schema builder's lookup of the columns reads the
        // server's version first, which a migration captured under pretend without a connection
        // cannot give.
        if ($connection->getDriverName() === 'pgsql') {
            $found = $connection->scalar(
                'select 1 from pg_attribute where attrelid = to_regclass(?) and attname = ? and not attisdropped',
                [$connection->getQueryGrammar()->wrapTable('ses_inbound_mails'), 'recipients_from_headers'],
            );

            if ($found === null) {
                Schema::table('ses_inbound_mails', $add);
            }

            return;
        }

        Schema::whenTableDoesntHaveColumn(TableLookup::qualified('ses_inbound_mails'), 'recipients_from_headers', $add);
    }

    public function down(): void
    {
        MigrationLocks::bound();

        // up() leaves a column it finds in place, so the column this rollback would drop can hold what
        // an earlier run wrote. Only a mail it marks would read otherwise without it, since the default
        // writes every other one again, so the rollback refuses while there is such a mail.
        if (DB::table('ses_inbound_mails')->where('recipients_from_headers', true)->exists()) {
            throw new RuntimeException('Refusing to drop the recipients_from_headers column while it marks a mail whose recipients came from its headers. Set it to false first if that can go.');
        }

        Schema::table('ses_inbound_mails', function (Blueprint $table): void {
            $table->dropColumn('recipients_from_headers');
        });
    }
};
