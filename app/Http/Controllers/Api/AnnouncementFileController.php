<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Foto dan berkas lampiran pengumuman untuk app mobile. Pasangan portalnya,
 * Employee\AnnouncementFileController, hanya bisa dibuka dengan sesi login portal.
 *
 * Foto tampil di dalam kartu Timeline, jadi diambil app dengan token API seperti data lain.
 * Berkas bisa dibuka di luar app yang tidak membawa token, jadi app meminta tautan bertanda
 * tangan tepat saat lampiran diketuk (sama seperti CompanyInfoController).
 */
class AnnouncementFileController extends Controller
{
    public const FILE_LINK_MINUTES = 30;

    public function image(Request $request, int $announcement): StreamedResponse
    {
        $found = $this->visibleTo($request->user(), $announcement);
        abort_unless($found?->image_path && Storage::disk('local')->exists($found->image_path), 404);

        return Storage::disk('local')->response($found->image_path);
    }

    /** Tautan segar untuk berkas lampiran pengumuman yang tampil di Timeline karyawan ini. */
    public function fileLink(Request $request, int $announcement): JsonResponse
    {
        $found = $this->visibleTo($request->user(), $announcement);

        if (! $found?->file_path || ! Storage::disk('local')->exists($found->file_path)) {
            return response()->json(['success' => false, 'message' => 'Lampiran tidak ditemukan.'], 404);
        }

        // Ditandatangani dari path saja (relative) supaya tetap sah di balik proxy; host
        // diambil dari request yang sedang berjalan.
        $url = url(URL::temporarySignedRoute(
            'announcements.link.file',
            now()->addMinutes(self::FILE_LINK_MINUTES),
            ['announcement' => $found->id],
            false,
        ));

        return response()->json([
            'success' => true,
            'data' => ['url' => $url, 'file_name' => $found->file_name, 'expires_in_minutes' => self::FILE_LINK_MINUTES],
        ]);
    }

    /** Berkas lampiran, dibuka dari tautan bertanda tangan. */
    public function fileFromLink(int $announcement): StreamedResponse
    {
        $found = $this->shown()->findOrFail($announcement);
        abort_unless($found->file_path && Storage::disk('local')->exists($found->file_path), 404);

        return Storage::disk('local')->response($found->file_path, $found->file_name ?: 'lampiran');
    }

    /** Syaratnya sama dengan yang menentukan pengumuman tampil di Timeline (DashboardTimeline). */
    private function visibleTo(Employee $employee, int $id): ?Announcement
    {
        return $this->shown()
            ->where('company_id', $employee->company_id)
            ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $employee->department_id))
            ->find($id);
    }

    private function shown()
    {
        return Announcement::query()->tayang(Carbon::today()->endOfDay());
    }
}
