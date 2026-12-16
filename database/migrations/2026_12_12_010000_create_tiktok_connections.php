<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('tiktok_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('account_id');
            $table->string('name');
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('status')->default('connected');
            $table->timestamps();
            $table->unique(['tenant_id', 'account_id']);
        });

        Schema::create('tiktok_oauth_states', function (Blueprint $table) {
            $table->string('digest', 64)->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('connection_id')->nullable()->constrained('tiktok_connections')->cascadeOnDelete();
            $table->text('authorization_code')->nullable();
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tiktok_oauth_states');
        Schema::dropIfExists('tiktok_connections');
    }
};
