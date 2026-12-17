<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Titik Live Location: posisi karyawan yang dikirim aplikasi secara berkala antara clock in dan
 * clock out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_location_pings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('accuracy_meters', 8, 2)->nullable();
            $table->boolean('is_mocked')->default(false);
            // Waktu titik diambil di HP (bisa lebih awal dari created_at bila dikirim belakangan).
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['attendance_id', 'recorded_at']);
            $table->index(['employee_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_location_pings');
    }
};
