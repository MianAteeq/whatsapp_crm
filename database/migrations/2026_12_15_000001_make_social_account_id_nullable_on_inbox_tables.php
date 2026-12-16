<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_conversations')) {
            Schema::table('social_conversations', function (Blueprint $table) {
                $table->unsignedBigInteger('social_account_id')->nullable()->change();
            });
        }

        if (Schema::hasTable('social_messages')) {
            Schema::table('social_messages', function (Blueprint $table) {
                $table->unsignedBigInteger('social_account_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Intentionally left non-destructive for existing TikTok Business conversations.
    }
};
