<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiktok_lead_forms', function (Blueprint $table) {
            $table->string('library_id', 191)->nullable()->index()->after('advertiser_id');
            $table->string('region', 32)->nullable()->after('library_id');
        });
    }

    public function down(): void
    {
        Schema::table('tiktok_lead_forms', function (Blueprint $table) {
            $table->dropColumn(['library_id', 'region']);
        });
    }
};
