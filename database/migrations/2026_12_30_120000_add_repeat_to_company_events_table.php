<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acara kantor yang berulang (rapat tiap Senin, ulang tahun kantor tiap tahun). Satu baris
 * mewakili semua ulangannya; tanggal tiap ulangan dihitung saat kalender dibuka.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_events', function (Blueprint $table) {
            // null = sekali saja; weekly, monthly, atau yearly.
            $table->string('repeat', 10)->nullable()->after('end_time');
            // Ulangan terakhir paling lambat mulai di tanggal ini. Kosong = terus berulang.
            $table->date('repeat_until')->nullable()->after('repeat');
        });
    }

    public function down(): void
    {
        Schema::table('company_events', function (Blueprint $table) {
            $table->dropColumn(['repeat', 'repeat_until']);
        });
    }
};
