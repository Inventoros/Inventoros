<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A token minted through POST /api/v1/tokens records the token that minted
 * it, so revoking that token revokes what was minted from it. The column is
 * indexed on every database (only MySQL indexes a foreign key by itself):
 * every token delete looks up the tokens minted from it. The foreign key
 * cascades where the database enforces it, but the application deletes the
 * minted tokens itself, deepest first, so no cascade ever has to nest.
 * Existing tokens keep no parent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_token_id')->nullable()->after('organization_id')->index();
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->foreign('parent_token_id')->references('id')->on('personal_access_tokens')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropForeign(['parent_token_id']);
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(['parent_token_id']);
            $table->dropColumn('parent_token_id');
        });
    }
};
