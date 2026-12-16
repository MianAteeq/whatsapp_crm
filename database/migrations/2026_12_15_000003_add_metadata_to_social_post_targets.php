<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_post_targets') && !Schema::hasColumn('social_post_targets', 'metadata')) {
            Schema::table('social_post_targets', function (Blueprint $table) {
                $table->json('metadata')->nullable()->after('metrics');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('social_post_targets') && Schema::hasColumn('social_post_targets', 'metadata')) {
            Schema::table('social_post_targets', function (Blueprint $table) {
                $table->dropColumn('metadata');
            });
        }
    }
};
