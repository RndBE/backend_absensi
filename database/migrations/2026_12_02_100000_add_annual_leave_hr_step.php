<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chain approval khusus Cuti Tahunan (langkah HR disisipkan sebelum direktur).
 *
 * - employee_approvers.request_type menerima 'leave_annual'. Chain 'leave' tetap dipakai jenis
 *   cuti lain dan paraf surat tugas, jadi tidak diubah.
 * - employee_approvers.is_custom: true bila admin menyusun chain Cuti Tahunan seseorang dengan
 *   tangan, supaya penyusunan ulang otomatis tidak menimpanya.
 * - leave_requests.approval_type: chain yang berlaku untuk pengajuan itu, dicatat saat dibuat.
 *   NULL berarti chain 'leave' (semua pengajuan lama), jadi pengajuan yang sedang berjalan tidak
 *   pindah jalur ketika pengaturan HR diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE employee_approvers MODIFY COLUMN request_type ENUM('leave','leave_annual','overtime','attendance','budget','travel_report','lpj')");
        }

        if (! Schema::hasColumn('employee_approvers', 'is_custom')) {
            Schema::table('employee_approvers', function (Blueprint $table) {
                $table->boolean('is_custom')->default(false)->after('approver_id');
            });
        }

        if (! Schema::hasColumn('leave_requests', 'approval_type')) {
            Schema::table('leave_requests', function (Blueprint $table) {
                $table->string('approval_type', 20)->nullable()->after('current_step');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('leave_requests', 'approval_type')) {
            Schema::table('leave_requests', function (Blueprint $table) {
                $table->dropColumn('approval_type');
            });
        }

        DB::table('employee_approvers')->where('request_type', 'leave_annual')->delete();

        if (Schema::hasColumn('employee_approvers', 'is_custom')) {
            Schema::table('employee_approvers', function (Blueprint $table) {
                $table->dropColumn('is_custom');
            });
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE employee_approvers MODIFY COLUMN request_type ENUM('leave','overtime','attendance','budget','travel_report','lpj')");
        }
    }
};
