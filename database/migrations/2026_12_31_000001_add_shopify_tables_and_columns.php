<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ecommerce_integrations')) {
            Schema::table('ecommerce_integrations', function (Blueprint $table) {
                if (!Schema::hasColumn('ecommerce_integrations', 'api_version')) {
                    $table->string('api_version', 20)->nullable()->after('scopes');
                }
                if (!Schema::hasColumn('ecommerce_integrations', 'webhook_health')) {
                    $table->json('webhook_health')->nullable()->after('settings');
                }
            });
        }

        if (!Schema::hasTable('ecommerce_products')) {
            Schema::create('ecommerce_products', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('integration_id')->constrained('ecommerce_integrations')->cascadeOnDelete();
                $table->string('external_product_id', 120);
                $table->string('title');
                $table->text('description')->nullable();
                $table->string('status', 40)->default('active');
                $table->string('handle')->nullable();
                $table->text('image_url')->nullable();
                $table->json('variants')->nullable();
                $table->decimal('min_price', 14, 2)->default(0);
                $table->string('currency', 10)->default('USD');
                $table->integer('total_inventory')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('product_created_at')->nullable();
                $table->timestamp('product_updated_at')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['integration_id', 'external_product_id'], 'uq_ec_prod_int_ext');
                $table->index(['tenant_id', 'status'], 'idx_ec_prod_tenant_status');
            });
        }

        if (!Schema::hasTable('ecommerce_fulfillments')) {
            Schema::create('ecommerce_fulfillments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('integration_id')->constrained('ecommerce_integrations')->cascadeOnDelete();
                $table->foreignId('order_id')->nullable()->constrained('ecommerce_orders')->nullOnDelete();
                $table->string('external_fulfillment_id', 120);
                $table->string('external_order_id', 120)->nullable();
                $table->string('status', 60)->default('pending');
                $table->string('tracking_number', 160)->nullable();
                $table->text('tracking_url')->nullable();
                $table->string('shipping_company', 120)->nullable();
                $table->timestamp('fulfilled_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(['integration_id', 'external_fulfillment_id'], 'uq_ec_ful_int_ext');
                $table->index(['tenant_id', 'status'], 'idx_ec_ful_tenant_status');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_fulfillments');
        Schema::dropIfExists('ecommerce_products');

        if (Schema::hasTable('ecommerce_integrations')) {
            Schema::table('ecommerce_integrations', function (Blueprint $table) {
                foreach (['api_version', 'webhook_health'] as $col) {
                    if (Schema::hasColumn('ecommerce_integrations', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
