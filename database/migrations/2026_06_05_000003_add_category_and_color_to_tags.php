<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * Add optional grouping/presentation metadata to tags:
 *  - `tag_category` lets users group tags ("Personal", "Work", "Networking").
 *  - `color` stores an optional hex color (e.g. "#1abc9c") for the UI.
 *
 * `tags.account_id` already carries an index through the foreign key added in
 * the 2019 add_foreign_keys migration, so we only add the new index needed for
 * grouping/filtering tags by category.
 */
class AddCategoryAndColorToTags extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->string('tag_category')->nullable()->after('name_slug');
            $table->string('color', 7)->nullable()->after('tag_category');

            $table->index(['account_id', 'tag_category'], 'tags_account_category_index');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->dropIndex('tags_account_category_index');
            $table->dropColumn(['tag_category', 'color']);
        });
    }
}
