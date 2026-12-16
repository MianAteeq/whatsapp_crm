<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tiktok_business_connections')) {
            Schema::table('tiktok_business_connections', function (Blueprint $table) {
                if (!Schema::hasColumn('tiktok_business_connections', 'username')) {
                    $table->string('username', 191)->nullable()->after('name');
                }
                if (!Schema::hasColumn('tiktok_business_connections', 'avatar_url')) {
                    $table->text('avatar_url')->nullable()->after('username');
                }
            });
        }

        foreach (['social_comments', 'social_analytics', 'social_post_targets'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'social_account_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedBigInteger('social_account_id')->nullable()->change();
                });
            }
        }
    }

    public function down(): void
    {
        // Non-destructive: preserve TikTok Accounts API rows.
    }
};
