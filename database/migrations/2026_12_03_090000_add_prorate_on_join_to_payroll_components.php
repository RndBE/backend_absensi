<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_components', function (Blueprint $table) {
            // Di bulan join, nominal komponen dipotong dengan rasio pro-rate yang sama dengan gaji pokok.
            $table->boolean('prorate_on_join')->default(false)->after('is_taxable');
        });

        DB::table('payroll_components')->where('name', 'Tunjangan Profesi')->update(['prorate_on_join' => true]);
    }

    public function down(): void
    {
        Schema::table('payroll_components', function (Blueprint $table) {
            $table->dropColumn('prorate_on_join');
        });
    }
};
