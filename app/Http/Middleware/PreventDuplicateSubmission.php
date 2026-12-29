<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mencegah satu formulir pengajuan tercatat dua kali. Saat sinyal putus, kiriman bisa sudah masuk
 * padahal balasannya tidak sampai ke HP, lalu orangnya menekan Kirim lagi. App menyertakan nomor
 * kiriman (`X-Submission-Id`) yang tetap sama sampai formulirnya berhasil terkirim; kiriman ulang
 * dengan isi yang sama dijawab dengan balasan yang pertama tanpa membuat pengajuan baru.
 *
 * App versi lama tidak mengirim nomor ini dan berjalan seperti biasa.
 */
class PreventDuplicateSubmission
{
    /** Detik menunggu kiriman pertama yang masih diproses. */
    private const WAIT_SECONDS = 10;

    /** Batas kunci bila prosesnya mati di tengah jalan. */
    private const LOCK_SECONDS = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) $request->header('X-Submission-Id');
        $user = $request->user();
        if (! $user || ! preg_match('/^[A-Za-z0-9-]{16,64}$/', $id)) {
            return $next($request);
        }

        $key = 'submission:'.sha1(implode('|', [$user::class, $user->getAuthIdentifier(), $request->path(), $id]));
        $lock = Cache::lock($key.':lock', self::LOCK_SECONDS);

        try {
            $lock->block(self::WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return $this->conflict('Pengajuan sebelumnya masih diproses. Tunggu sebentar, lalu cek daftar pengajuan Anda.');
        }

        try {
            $fingerprint = $this->fingerprint($request);
            $first = Cache::get($key);

            if (is_array($first)) {
                return $first['fingerprint'] === $fingerprint
                    ? response($first['body'], $first['status'], ['Content-Type' => 'application/json'])
                    : $this->conflict('Pengajuan ini sudah terkirim sebelumnya dengan isian yang berbeda. Cek daftar pengajuan Anda.');
            }

            $response = $next($request);

            // Hanya yang berhasil yang diingat: kiriman yang ditolak boleh diperbaiki lalu dikirim lagi.
            if ($response->isSuccessful()) {
                Cache::put($key, [
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'body' => $response->getContent(),
                ], now()->addDay());
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /** Sidik isi formulir: semua isian, ditambah nama dan ukuran berkasnya. */
    private function fingerprint(Request $request): string
    {
        $files = [];
        foreach (Arr::dot($request->allFiles()) as $field => $file) {
            $files[$field] = $file instanceof UploadedFile ? [$file->getClientOriginalName(), $file->getSize()] : null;
        }

        return sha1(serialize([$request->input(), $files]));
    }

    private function conflict(string $message): Response
    {
        return response()->json(['success' => false, 'message' => $message], 409);
    }
}
