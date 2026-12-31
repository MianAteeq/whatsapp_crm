<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interactive_menu_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'sort_order'], 'idx_im_cat_tenant_order');
        });

        Schema::create('interactive_menus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('interactive_menu_categories')->nullOnDelete();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->string('menu_type', 24)->default('list'); // list | buttons | text
            $table->text('welcome_message')->nullable();
            $table->string('header_text', 60)->nullable();
            $table->text('body_text');
            $table->string('footer_text', 60)->nullable();
            $table->string('button_label', 20)->default('Select Option');
            $table->json('trigger_keywords')->nullable();
            $table->boolean('is_default')->default(false);
            $table->string('status', 24)->default('draft'); // draft | active | inactive
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'status'], 'idx_im_menu_tenant_status');
            $table->index(['tenant_id', 'is_default'], 'idx_im_menu_tenant_default');
        });

        Schema::create('interactive_menu_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_id')->constrained('interactive_menus')->cascadeOnDelete();
            $table->string('title', 24);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['menu_id', 'sort_order'], 'idx_im_sec_menu_order');
        });

        Schema::create('interactive_menu_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_id')->constrained('interactive_menus')->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('interactive_menu_sections')->cascadeOnDelete();
            $table->string('option_id', 200);
            $table->string('title', 24);
            $table->string('description', 72)->nullable();
            $table->string('action_type', 60)->default('send_text');
            $table->json('action_configuration')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['menu_id', 'option_id'], 'uq_im_opt_menu_optid');
            $table->index(['section_id', 'sort_order'], 'idx_im_opt_sec_order');
        });

        Schema::create('interactive_menu_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('menu_id')->constrained('interactive_menus')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->foreignId('current_menu_id')->nullable()->constrained('interactive_menus')->nullOnDelete();
            $table->string('current_state', 80)->default('awaiting_selection');
            $table->string('status', 32)->default('active'); // active | completed | handed_over | expired
            $table->json('context')->nullable();
            $table->timestamp('last_interaction_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'conversation_id', 'status'], 'idx_im_sess_tenant_conv_status');
            $table->index(['tenant_id', 'contact_id', 'status'], 'idx_im_sess_tenant_cont_status');
        });

        Schema::create('interactive_menu_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('menu_id')->nullable()->constrained('interactive_menus')->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->foreignId('session_id')->nullable()->constrained('interactive_menu_sessions')->nullOnDelete();
            $table->string('selected_option_id', 200)->nullable();
            $table->string('action_type', 60)->nullable();
            $table->string('incoming_message_id', 191)->nullable();
            $table->string('outgoing_message_id', 191)->nullable();
            $table->string('execution_status', 32)->default('success'); // success | failed | skipped
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'incoming_message_id'], 'idx_im_log_tenant_inmsg');
            $table->index(['tenant_id', 'menu_id', 'created_at'], 'idx_im_log_tenant_menu_dt');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interactive_menu_logs');
        Schema::dropIfExists('interactive_menu_sessions');
        Schema::dropIfExists('interactive_menu_options');
        Schema::dropIfExists('interactive_menu_sections');
        Schema::dropIfExists('interactive_menus');
        Schema::dropIfExists('interactive_menu_categories');
    }
};
