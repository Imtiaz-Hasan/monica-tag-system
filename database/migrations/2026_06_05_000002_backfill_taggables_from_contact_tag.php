<?php

use App\Models\Contact\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

/**
 * Copy every existing contact <-> tag association from the legacy `contact_tag`
 * pivot into the new polymorphic `taggables` table.
 *
 * This runs as a single `INSERT ... SELECT` statement (no application-side
 * looping) and is idempotent: rows already present in `taggables` are skipped,
 * so the migration is safe to re-run.
 */
class BackfillTaggablesFromContactTag extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        $type = Contact::class;

        DB::statement('
            INSERT INTO taggables (tag_id, taggable_id, taggable_type, account_id, created_at, updated_at)
            SELECT ct.tag_id, ct.contact_id, ?, ct.account_id, ct.created_at, ct.updated_at
            FROM contact_tag ct
            WHERE NOT EXISTS (
                SELECT 1 FROM taggables t
                WHERE t.tag_id = ct.tag_id
                  AND t.taggable_id = ct.contact_id
                  AND t.taggable_type = ?
            )
        ', [$type, $type]);
    }

    /**
     * Reverse the migrations.
     *
     * Only removes the contact rows that were backfilled, leaving any tags
     * attached to other entity types intact.
     *
     * @return void
     */
    public function down()
    {
        DB::table('taggables')
            ->where('taggable_type', Contact::class)
            ->delete();
    }
}
