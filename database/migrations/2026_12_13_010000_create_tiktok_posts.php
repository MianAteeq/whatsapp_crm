<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tiktok_connections', function (Blueprint $table) {
            $table->string('posting_app', 64)->nullable();
        });
        Schema::create('tiktok_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('connection_id')->nullable()->constrained('tiktok_connections')->nullOnDelete();
            $table->uuid('request_id');
            $table->string('workflow', 12);
            $table->string('status', 32);
            $table->string('video_path')->nullable();
            $table->unsignedInteger('video_size');
            $table->json('settings');
            $table->string('publish_id', 64)->nullable();
            $table->string('message')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tiktok_posts');
        Schema::table('tiktok_connections', function (Blueprint $table) {
            $table->dropColumn('posting_app');
        });
    }
};
