<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The highest version of each plugin ever installed here. Kept apart from the
 * `plugins` table because deleting a plugin removes its row there, and a
 * signed upload must not bring back a version older than one that was
 * installed before (see PluginVersionMarks).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_version_marks', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('highest_version', 100);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_version_marks');
    }
};
