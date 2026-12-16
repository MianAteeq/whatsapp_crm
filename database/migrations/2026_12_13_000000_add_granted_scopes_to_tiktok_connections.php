<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tiktok_connections', function (Blueprint $table) {
            $table->json('granted_scopes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tiktok_connections', function (Blueprint $table) {
            $table->dropColumn('granted_scopes');
        });
    }
};
