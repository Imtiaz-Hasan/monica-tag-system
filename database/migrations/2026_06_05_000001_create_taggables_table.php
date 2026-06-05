<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * Introduce a polymorphic pivot table for tags.
 *
 * Monica originally links tags to contacts through the dedicated, non
 * polymorphic `contact_tag` table. To allow tagging other entities in the
 * future (activities, notes, ...) without creating a new pivot table each
 * time, we move to a single polymorphic `taggables` table.
 *
 * The existing `contact_tag` table is intentionally left untouched by this
 * migration: it is kept as a backup of the pre-migration state and can be used
 * to roll back. The data is copied over in a dedicated follow-up migration.
 */
class CreateTaggablesTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('taggables', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('tag_id');
            $table->unsignedInteger('taggable_id');
            $table->string('taggable_type');
            $table->unsignedInteger('account_id');
            $table->timestamps();

            // A tag can only be attached once to a given entity.
            $table->unique(['tag_id', 'taggable_id', 'taggable_type'], 'taggables_unique');

            // Query pattern: "all tags for an entity" (e.g. all tags of a contact)
            // and generic morph resolution.
            $table->index(['taggable_id', 'taggable_type'], 'taggables_morph_index');

            // Query pattern: "all entities for a given tag" and "count tag usage".
            $table->index('tag_id', 'taggables_tag_id_index');

            // Tenant scoping.
            $table->index('account_id', 'taggables_account_id_index');

            $table->foreign('tag_id')->references('id')->on('tags')->onDelete('cascade');
            $table->foreign('account_id')->references('id')->on('accounts')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('taggables');
    }
}
