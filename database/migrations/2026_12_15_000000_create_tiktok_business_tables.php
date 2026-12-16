<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tiktok_business_connections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->string('connection_type', 32); // 'advertiser' | 'messaging_account'
            $table->string('account_id', 191);
            $table->string('name', 255);
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->json('advertiser_ids')->nullable();
            $table->json('granted_scopes')->nullable();
            $table->string('status', 64)->default('connected');
            $table->json('metadata')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'connection_type', 'account_id'], 'tt_biz_conn_tenant_type_acct_uniq');
        });

        Schema::create('tiktok_business_oauth_states', function (Blueprint $table) {
            $table->id();
            $table->string('digest', 64)->unique();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->string('connection_type', 32);
            $table->unsignedBigInteger('connection_id')->nullable();
            $table->text('authorization_code')->nullable();
            $table->timestamp('expires_at')->index();
        });

        Schema::create('tiktok_lead_forms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('tiktok_business_connection_id')->index();
            $table->string('advertiser_id', 191);
            $table->string('page_id', 191);
            $table->string('name', 255);
            $table->string('status', 64)->default('active');
            $table->json('fields')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'advertiser_id', 'page_id'], 'tt_lead_forms_tenant_adv_page_uniq');
        });

        Schema::create('tiktok_lead_submissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('tiktok_lead_form_id')->nullable()->index();
            $table->string('advertiser_id', 191);
            $table->string('page_id', 191);
            $table->string('lead_id', 191);
            $table->unsignedBigInteger('contact_id')->nullable()->index();
            $table->boolean('is_test')->default(false);
            $table->json('payload');
            $table->string('status', 32)->default('processed');
            $table->text('error_message')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'lead_id'], 'tt_lead_sub_tenant_lead_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tiktok_lead_submissions');
        Schema::dropIfExists('tiktok_lead_forms');
        Schema::dropIfExists('tiktok_business_oauth_states');
        Schema::dropIfExists('tiktok_business_connections');
    }
};
