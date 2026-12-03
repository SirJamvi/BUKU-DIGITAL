<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Mengubah kolom role pada tabel user_sessions dari ENUM('admin', 'kasir')
     * menjadi VARCHAR(50) agar mendukung seluruh role pengguna (admin, kasir, driver, ko, dll.).
     */
    public function up(): void
    {
        if (!Schema::hasTable('user_sessions')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::table('user_sessions', function (Blueprint $table) {
                $table->string('role', 50)->change();
            });
        } else {
            DB::statement('ALTER TABLE user_sessions MODIFY COLUMN role VARCHAR(50) NOT NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('user_sessions')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::table('user_sessions', function (Blueprint $table) {
                $table->enum('role', ['admin', 'kasir'])->change();
            });
        } else {
            DB::table('user_sessions')
                ->whereNotIn('role', ['admin', 'kasir'])
                ->update(['role' => 'kasir']);

            DB::statement("ALTER TABLE user_sessions MODIFY COLUMN role ENUM('admin', 'kasir') NOT NULL");
        }
    }
};
