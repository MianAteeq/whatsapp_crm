<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiktok_lead_submissions', function (Blueprint $table) {
            $table->string('platform', 32)->default('tiktok')->after('tenant_id');
            $table->string('platform_account_id', 191)->nullable()->index()->after('tiktok_lead_form_id');
            $table->string('platform_user_id', 191)->nullable()->index()->after('platform_account_id');
            $table->string('platform_conversation_id', 191)->nullable()->index()->after('lead_id');
            $table->unsignedBigInteger('social_conversation_id')->nullable()->index()->after('platform_conversation_id');
            $table->string('lead_source', 120)->default('TikTok → Instant Form')->after('social_conversation_id');
            $table->string('source_type', 48)->default('instant_form')->index()->after('lead_source');
            $table->string('campaign_id', 191)->nullable()->index()->after('page_id');
            $table->string('campaign_name', 255)->nullable()->after('campaign_id');
            $table->string('ad_group_id', 191)->nullable()->after('campaign_name');
            $table->string('ad_id', 191)->nullable()->after('ad_group_id');
            $table->string('ad_name', 255)->nullable()->after('ad_id');
            $table->string('form_name', 255)->nullable()->after('ad_name');
            $table->string('full_name', 255)->nullable()->after('form_name');
            $table->string('email', 191)->nullable()->index()->after('full_name');
            $table->string('phone', 64)->nullable()->index()->after('email');
            $table->string('country', 120)->nullable()->after('phone');
            $table->string('state', 120)->nullable()->after('country');
            $table->string('city', 120)->nullable()->after('state');
            $table->string('postal_code', 32)->nullable()->after('city');
            $table->text('message')->nullable()->after('postal_code');
            $table->json('custom_fields')->nullable()->after('message');
            $table->string('lead_status', 32)->default('new')->index()->after('status');
            $table->unsignedBigInteger('assigned_user_id')->nullable()->index()->after('lead_status');
            $table->unsignedTinyInteger('ai_score')->nullable()->after('assigned_user_id');
            $table->json('ai_analysis')->nullable()->after('ai_score');
            $table->timestamp('qualified_at')->nullable()->after('ai_analysis');
        });

        Schema::create('tiktok_lead_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('tiktok_business_connection_id')->nullable()->index();
            $table->string('sync_type', 48)->default('scheduled'); // scheduled | manual | webhook
            $table->string('source_type', 48)->default('instant_form');
            $table->string('status', 32)->default('success'); // success | partial | failed
            $table->unsignedInteger('fetched_count')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('duplicate_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tiktok_lead_sync_logs');

        Schema::table('tiktok_lead_submissions', function (Blueprint $table) {
            $table->dropColumn([
                'platform',
                'platform_account_id',
                'platform_user_id',
                'platform_conversation_id',
                'social_conversation_id',
                'lead_source',
                'source_type',
                'campaign_id',
                'campaign_name',
                'ad_group_id',
                'ad_id',
                'ad_name',
                'form_name',
                'full_name',
                'email',
                'phone',
                'country',
                'state',
                'city',
                'postal_code',
                'message',
                'custom_fields',
                'lead_status',
                'assigned_user_id',
                'ai_score',
                'ai_analysis',
                'qualified_at',
            ]);
        });
    }
};
