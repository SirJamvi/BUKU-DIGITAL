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
        if (!Schema::hasTable('transaction_edit_logs')) {
            Schema::create('transaction_edit_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->onDelete('cascade');
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('transaction_id')->constrained('transactions')->onDelete('cascade');
                $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('editor_role', 30)->default('kasir');
                $table->text('edit_reason')->nullable();
                $table->unsignedInteger('minutes_since_created')->nullable();
                $table->unsignedInteger('seconds_since_created')->nullable();
                $table->decimal('before_total', 15, 2)->default(0);
                $table->decimal('after_total', 15, 2)->default(0);
                $table->decimal('amount_diff', 15, 2)->default(0);
                $table->string('before_payment_method', 50)->nullable();
                $table->string('after_payment_method', 50)->nullable();
                $table->string('before_payment_status', 30)->nullable();
                $table->string('after_payment_status', 30)->nullable();
                $table->string('before_customer_name', 191)->nullable();
                $table->string('after_customer_name', 191)->nullable();
                $table->json('before_items')->nullable();
                $table->json('after_items')->nullable();
                $table->json('changes_summary')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();

                $table->index(['business_id', 'created_at'], 'trx_edit_logs_biz_created_idx');
                $table->index(['business_id', 'branch_id', 'created_at'], 'trx_edit_logs_biz_branch_created_idx');
                $table->index(['transaction_id', 'created_at'], 'trx_edit_logs_trx_created_idx');
                $table->index(['edited_by', 'created_at'], 'trx_edit_logs_editor_created_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transaction_edit_logs');
    }
};
