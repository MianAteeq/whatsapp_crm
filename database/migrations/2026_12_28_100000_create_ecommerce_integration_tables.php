<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ecommerce_integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('provider', 40)->default('salla');
            $table->string('store_id', 120);
            $table->string('store_name')->nullable();
            $table->string('store_domain')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->json('scopes')->nullable();
            $table->string('connection_status', 40)->default('connected');
            $table->timestamp('last_synced_at')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'provider', 'store_id'], 'uq_ec_int_tenant_prov_store');
            $table->index(['provider', 'store_id'], 'idx_ec_int_prov_store');
            $table->index(['tenant_id', 'connection_status'], 'idx_ec_int_tenant_status');
        });

        Schema::create('ecommerce_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained('ecommerce_integrations')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('external_customer_id', 120);
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 60)->nullable();
            $table->string('country', 80)->nullable();
            $table->string('city', 120)->nullable();
            $table->unsignedInteger('orders_count')->default(0);
            $table->decimal('total_spent', 14, 2)->default(0);
            $table->json('metadata')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['integration_id', 'external_customer_id'], 'uq_ec_cust_int_ext');
            $table->index(['tenant_id', 'email'], 'idx_ec_cust_tenant_email');
            $table->index(['tenant_id', 'phone'], 'idx_ec_cust_tenant_phone');
        });

        Schema::create('ecommerce_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained('ecommerce_integrations')->cascadeOnDelete();
            $table->foreignId('ecommerce_customer_id')->nullable()->constrained('ecommerce_customers')->nullOnDelete();
            $table->string('external_order_id', 120);
            $table->string('order_number', 120)->nullable();
            $table->string('order_status', 60)->default('pending');
            $table->string('payment_status', 60)->default('pending');
            $table->string('fulfillment_status', 60)->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('shipping_amount', 14, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->string('currency', 10)->default('SAR');
            $table->timestamp('order_date')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['integration_id', 'external_order_id'], 'uq_ec_ord_int_ext');
            $table->index(['tenant_id', 'order_status', 'order_date'], 'idx_ec_ord_tenant_status_date');
            $table->index(['tenant_id', 'payment_status'], 'idx_ec_ord_tenant_pay');
        });

        Schema::create('ecommerce_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('ecommerce_orders')->cascadeOnDelete();
            $table->string('external_product_id', 120)->nullable();
            $table->string('product_name');
            $table->string('sku', 120)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('total_price', 14, 2)->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'external_product_id'], 'idx_ec_oi_order_prod');
        });

        Schema::create('ecommerce_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained('ecommerce_integrations')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('ecommerce_orders')->nullOnDelete();
            $table->string('external_payment_id', 120);
            $table->string('payment_method', 80)->nullable();
            $table->string('payment_status', 60)->default('pending');
            $table->decimal('transaction_amount', 14, 2)->default(0);
            $table->string('currency', 10)->default('SAR');
            $table->timestamp('transaction_date')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['integration_id', 'external_payment_id'], 'uq_ec_pay_int_ext');
            $table->index(['tenant_id', 'payment_status'], 'idx_ec_pay_tenant_status');
        });

        Schema::create('ecommerce_abandoned_carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained('ecommerce_integrations')->cascadeOnDelete();
            $table->foreignId('ecommerce_customer_id')->nullable()->constrained('ecommerce_customers')->nullOnDelete();
            $table->string('external_cart_id', 120);
            $table->string('customer_email')->nullable();
            $table->string('customer_phone', 60)->nullable();
            $table->decimal('cart_total', 14, 2)->default(0);
            $table->string('currency', 10)->default('SAR');
            $table->text('recovery_url')->nullable();
            $table->string('cart_status', 40)->default('abandoned');
            $table->timestamp('recovery_message_sent_at')->nullable();
            $table->string('recovery_message_status', 40)->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->timestamp('recovered_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['integration_id', 'external_cart_id'], 'uq_ec_cart_int_ext');
            $table->index(['tenant_id', 'cart_status', 'abandoned_at'], 'idx_ec_cart_tenant_status');
        });

        Schema::create('ecommerce_cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('abandoned_cart_id')->constrained('ecommerce_abandoned_carts')->cascadeOnDelete();
            $table->string('external_product_id', 120)->nullable();
            $table->string('product_name');
            $table->string('sku', 120)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('ecommerce_webhook_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->foreignId('integration_id')->nullable()->constrained('ecommerce_integrations')->nullOnDelete();
            $table->string('provider', 40)->default('salla');
            $table->string('event_name', 120);
            $table->string('external_event_id', 160)->nullable();
            $table->json('payload')->nullable();
            $table->boolean('signature_valid')->default(false);
            $table->string('processing_status', 40)->default('pending');
            $table->text('error_message')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['provider', 'external_event_id'], 'idx_ec_wh_prov_event');
            $table->index(['tenant_id', 'processing_status'], 'idx_ec_wh_tenant_status');
        });

        Schema::create('ecommerce_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained('ecommerce_integrations')->cascadeOnDelete();
            $table->string('entity_type', 40);
            $table->string('sync_type', 40)->default('manual');
            $table->unsignedInteger('records_processed')->default(0);
            $table->unsignedInteger('records_created')->default(0);
            $table->unsignedInteger('records_updated')->default(0);
            $table->unsignedInteger('records_failed')->default(0);
            $table->string('status', 40)->default('running');
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'integration_id', 'status'], 'idx_ec_sync_tenant_int_st');
        });

        Schema::create('tenant_addon_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('addon_key', 80);
            $table->string('status', 40)->default('active');
            $table->unsignedInteger('store_limit')->default(1);
            $table->decimal('price', 10, 2)->default(0);
            $table->string('currency', 10)->default('SAR');
            $table->string('billing_cycle', 30)->default('monthly');
            $table->json('settings')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'addon_key'], 'uq_tenant_addon');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_addon_subscriptions');
        Schema::dropIfExists('ecommerce_sync_logs');
        Schema::dropIfExists('ecommerce_webhook_logs');
        Schema::dropIfExists('ecommerce_cart_items');
        Schema::dropIfExists('ecommerce_abandoned_carts');
        Schema::dropIfExists('ecommerce_payments');
        Schema::dropIfExists('ecommerce_order_items');
        Schema::dropIfExists('ecommerce_orders');
        Schema::dropIfExists('ecommerce_customers');
        Schema::dropIfExists('ecommerce_integrations');
    }
};
