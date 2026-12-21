<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('tiktok_business_url_properties', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('tiktok_business_connection_id');
            $table->foreign('tiktok_business_connection_id', 'tt_biz_url_prop_conn_fk')
                ->references('id')
                ->on('tiktok_business_connections')
                ->cascadeOnDelete();
            $table->string('business_id', 191)->index();
            $table->string('host', 255);
            $table->unsignedTinyInteger('property_type')->default(1);
            $table->string('property_id', 191)->nullable();
            $table->text('signature')->nullable();
            $table->string('status', 32)->default('pending'); // pending | verified | failed
            $table->text('last_error')->nullable();
            $table->string('last_request_id', 191)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->unique(['tiktok_business_connection_id', 'host'], 'tt_biz_url_prop_conn_host_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tiktok_business_url_properties');
    }
};
