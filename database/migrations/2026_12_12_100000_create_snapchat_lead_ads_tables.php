<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Snapchat Lead Generation Forms (GET /v1/adaccounts/{ad_account_id}/lead_generation_forms)
        Schema::create('snapchat_lead_forms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('snapchat_connection_id');
            $table->string('form_id', 100);
            $table->string('ad_account_id', 100);
            $table->string('name', 255);
            $table->string('title', 255)->nullable();
            $table->text('description')->nullable();
            $table->string('privacy_policy_url', 2048)->nullable();
            $table->string('strategy_type', 50)->nullable();
            $table->json('form_fields')->nullable();          // Discovered Snapchat form_fields structure
            $table->json('crm_mapping')->nullable();          // Snapchat payload key -> CRM contact column
            $table->json('rules')->nullable();                // auto_tags, duplicate_strategy, assigned_user_id, pipeline_id, stage_id
            $table->boolean('is_active')->default(true);
            $table->boolean('auto_sync')->default(true);
            $table->unsignedInteger('submissions_count')->default(0);
            $table->string('webhook_integration_id', 100)->nullable();
            $table->text('webhook_hmac_secret')->nullable();   // Encrypted cast; one secret per ad account
            $table->string('webhook_url', 2048)->nullable();
            $table->dateTime('webhook_registered_at')->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('snapchat_connection_id')->references('id')->on('snapchat_connections')->onDelete('cascade');
            $table->unique(['tenant_id', 'form_id']);
            $table->index(['tenant_id', 'is_active']);
            $table->index(['ad_account_id', 'form_id']);
        });

        // 2. Snapchat Lead Submissions (webhook delivery only - Snapchat exposes no lead pull endpoint)
        Schema::create('snapchat_lead_submissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('snapchat_lead_form_id')->nullable();
            $table->string('lead_id', 100);
            $table->string('form_id', 100);
            $table->string('ad_account_id', 100)->nullable();
            $table->string('campaign_id', 100)->nullable();
            $table->string('campaign_name', 255)->nullable();
            $table->string('ad_squad_id', 100)->nullable();
            $table->string('ad_squad_name', 255)->nullable();
            $table->string('ad_id', 100)->nullable();
            $table->string('ad_name', 255)->nullable();
            $table->string('platform', 30)->default('snapchat');
            $table->json('raw_payload');
            $table->json('mapped_data')->nullable();
            $table->unsignedBigInteger('crm_contact_id')->nullable();
            $table->string('sync_status', 30)->default('pending'); // synced, duplicate, failed, pending
            $table->text('error_message')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('synced_at')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('snapchat_lead_form_id')->references('id')->on('snapchat_lead_forms')->onDelete('set null');
            $table->foreign('crm_contact_id')->references('id')->on('contacts')->onDelete('set null');
            $table->unique(['tenant_id', 'lead_id']);
            $table->index(['tenant_id', 'sync_status']);
            $table->index(['form_id', 'lead_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('snapchat_lead_submissions');
        Schema::dropIfExists('snapchat_lead_forms');
    }
};
