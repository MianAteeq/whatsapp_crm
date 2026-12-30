<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_integrations', function (Blueprint $table) {
            if (!Schema::hasColumn('ecommerce_integrations', 'authorization_token')) {
                $table->text('authorization_token')->nullable()->after('refresh_token');
            }
            if (!Schema::hasColumn('ecommerce_integrations', 'webhook_username')) {
                $table->string('webhook_username', 120)->nullable()->after('settings');
            }
            if (!Schema::hasColumn('ecommerce_integrations', 'webhook_password')) {
                $table->text('webhook_password')->nullable()->after('webhook_username');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_integrations', function (Blueprint $table) {
            $table->dropColumn(['authorization_token', 'webhook_username', 'webhook_password']);
        });
    }
};
