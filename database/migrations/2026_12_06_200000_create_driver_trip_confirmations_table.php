<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_trip_confirmations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->nullable()->index();
            $table->unsignedBigInteger('branch_id')->nullable()->index();
            $table->unsignedBigInteger('driver_id')->nullable()->index();
            $table->string('delivery_trip_code', 64)->unique();
            $table->date('trip_date')->index();
            $table->timestamp('pos_created_at')->nullable();
            $table->timestamp('confirmed_at');
            $table->unsignedInteger('prep_duration_minutes')->default(0);
            $table->string('sla_status', 20)->default('on_time');
            $table->boolean('is_tarpaulin_required')->default(true);
            $table->boolean('tarpaulin_checked')->default(false);
            $table->string('photo_url', 500)->nullable();
            $table->unsignedInteger('order_count')->default(1);
            $table->unsignedInteger('total_balls')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'trip_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_trip_confirmations');
    }
};
