<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A token minted through POST /api/v1/tokens records the token that minted
 * it, so revoking that token revokes what was minted from it. The foreign key
 * cascades where the database enforces it; the application deletes the
 * minted tokens itself as well. Existing tokens keep no parent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->foreignId('parent_token_id')->nullable()->after('organization_id')
                ->constrained('personal_access_tokens')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_token_id');
        });
    }
};
