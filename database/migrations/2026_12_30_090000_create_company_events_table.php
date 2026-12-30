<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Acara kantor (rapat besar, gathering, pelatihan) yang diisi HR dan tampil di Kalender karyawan. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('title', 150);
            // Acara satu hari menyimpan tanggal yang sama di keduanya, supaya pencarian per
            // rentang tidak perlu menangani tanggal selesai yang kosong.
            $table->date('start_date');
            $table->date('end_date');
            // Jam mulai berlaku di hari pertama, jam selesai di hari terakhir. Kosong = sehari penuh.
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->string('location', 200)->nullable();
            $table->text('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_events');
    }
};
