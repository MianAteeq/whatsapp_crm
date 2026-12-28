<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('builder_submissions', function (Blueprint $table) {
            if (!Schema::hasColumn('builder_submissions', 'submission_type')) {
                $table->string('submission_type', 30)->default('lead')->after('contact_id');
            }
            if (!Schema::hasColumn('builder_submissions', 'is_test')) {
                $table->boolean('is_test')->default(false)->after('submission_type');
                $table->index(['tenant_id', 'is_test', 'created_at'], 'idx_bs_tenant_test_created');
            }
            if (!Schema::hasColumn('builder_submissions', 'workflow_dispatched_at')) {
                $table->timestamp('workflow_dispatched_at')->nullable()->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('builder_submissions', function (Blueprint $table) {
            $table->dropIndex('idx_bs_tenant_test_created');
            $table->dropColumn(['submission_type', 'is_test', 'workflow_dispatched_at']);
        });
    }
};
