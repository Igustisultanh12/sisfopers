<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Otorisasi akses berkas privat yang dilayani rute /documents/*.
 *
 * Aturan:
 * - Folder rahasia server (kunci Firebase, paket APK, dll.) tidak pernah dilayani streamer.
 * - Staff (admin, komandan, kordinator_matra, kordinator_angkatan, akun PJU) boleh
 *   melihat berkas personel, tetapi hanya di folder unggahan aplikasi (STAFF_FOLDERS).
 * - Personel biasa hanya boleh mengunduh berkas miliknya sendiri, dan streamer hanya
 *   menyajikan path persis miliknya (lihat resolve(): tanpa pencarian nama berkas di
 *   folder lain, yang dulu membuka KTP/SKEP personel lain).
 * - Tamu tak terautentikasi tidak akan sampai sini (rute di grup auth:web,pju).
 */
class DocumentAccess
{
    /** Folder unggahan aplikasi yang boleh dibaca staff. */
    private const STAFF_FOLDERS = ['personel/', 'chat_attachments/', 'ekta/', 'avatars/', 'settings/', 'tickets/'];

    /** Folder yang tidak pernah boleh dilayani streamer, untuk siapa pun. */
    private const FORBIDDEN_FOLDERS = ['firebase/', 'app-updates/', 'framework/', 'logs/'];

    /**
     * Pastikan pemanggil boleh membaca berkas ini.
     *
     * @return array|null null = staff (pencarian kandidat lama boleh dipakai);
     *                    array = daftar path relatif persis yang boleh dilayani (personel).
     */
    public static function resolve(string $cleanPath, string $filename): ?array
    {
        $lower = strtolower($cleanPath);
        foreach (self::FORBIDDEN_FOLDERS as $folder) {
            if (str_starts_with($lower, $folder) || str_contains($lower, '/' . $folder)) {
                abort(404);
            }
        }
        // Berkas tersembunyi / konfigurasi (mis. .env, .gitignore) tidak dilayani.
        if (str_starts_with($filename, '.') || str_contains($cleanPath, '/.')) {
            abort(404);
        }

        $web = Auth::guard('web')->user();
        $pju = Auth::guard('pju')->user();

        // Aset bersama kartu E-KTA (logo Komcad, tanda tangan & cap pejabat): boleh dibaca semua
        // pengguna terautentikasi. Hanya path yang persis terdaftar di pengaturan.
        if (($web || $pju) && in_array($cleanPath, self::sharedAssetPaths(), true)) {
            return [$cleanPath];
        }

        $isStaff = (bool) $pju;
        if (!$isStaff && $web && method_exists($web, 'hasRole')) {
            foreach (['admin', 'komandan', 'kordinator_matra', 'kordinator_angkatan'] as $staffRole) {
                if ($web->hasRole($staffRole)) {
                    $isStaff = true;
                    break;
                }
            }
        }

        if ($isStaff) {
            // Nama berkas tanpa folder: dicari di folder unggahan oleh streamer.
            if (!str_contains($cleanPath, '/')) {
                return null;
            }
            foreach (self::STAFF_FOLDERS as $folder) {
                if (str_starts_with($cleanPath, $folder)) {
                    return null;
                }
            }
            abort(404);
        }

        if ($web && method_exists($web, 'hasRole') && $web->hasRole('personel')) {
            $personel = $web->personel ?? null;
            $owned = $personel ? $personel->ownedDocumentPaths() : [];

            if (in_array($cleanPath, $owned, true)) {
                return [$cleanPath];
            }
            // Permintaan memakai nama berkas saja: layani path lengkap miliknya yang bernama sama.
            $matches = array_values(array_filter($owned, fn ($p) => basename($p) === $filename && str_contains($p, '.')));
            if ($cleanPath === $filename && $matches) {
                return $matches;
            }
            foreach ($owned as $ownedPath) {
                // Berkas di dalam folder milik personel (mis. chat_attachments/{uuid}/...).
                if ($ownedPath !== '' && !str_contains(basename($ownedPath), '.')
                    && str_starts_with($cleanPath, rtrim($ownedPath, '/') . '/')) {
                    return [$cleanPath];
                }
            }
        }

        abort(404);
    }

    /** Kompatibilitas: otorisasi tanpa memakai hasil resolusi. */
    public static function authorize(string $cleanPath, string $filename): void
    {
        self::resolve($cleanPath, $filename);
    }

    /**
     * Path absolut kandidat untuk daftar path relatif persis (dipakai untuk personel).
     */
    public static function exactCandidates(array $relativePaths): array
    {
        $out = [];
        foreach ($relativePaths as $rel) {
            foreach (['private', 'public', 'local'] as $disk) {
                try {
                    if (\Illuminate\Support\Facades\Storage::disk($disk)->exists($rel)) {
                        $out[] = \Illuminate\Support\Facades\Storage::disk($disk)->path($rel);
                    }
                } catch (\Throwable $e) {}
            }
        }
        return $out;
    }

    /**
     * Header aman untuk berkas yang dilayani: hanya PDF & gambar raster yang ditampilkan
     * inline; selain itu dipaksa unduh agar HTML/SVG unggahan tidak berjalan di domain ini.
     */
    public static function fileResponse(string $absolutePath)
    {
        $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
        $inline = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf',
        ];
        $headers = ['X-Content-Type-Options' => 'nosniff'];
        if (isset($inline[$ext])) {
            $headers['Content-Type'] = $inline[$ext];
            return response()->file($absolutePath, $headers);
        }
        $headers['Content-Type'] = 'application/octet-stream';
        return response()->download($absolutePath, basename($absolutePath), $headers);
    }

    /**
     * Path (sudah dinormalisasi) aset E-KTA yang dipakai bersama semua kartu.
     */
    private static function sharedAssetPaths(): array
    {
        $values = \App\Models\Setting::whereIn('key', ['ekta_logo_komcad', 'ekta_signature', 'ekta_stamp'])
            ->pluck('value')
            ->filter()
            ->all();

        return array_values(array_map(
            fn ($v) => preg_replace('#^(app/private/|app/public/|app/|private/|storage/|public/|/storage/|/admin/|admin/)+#', '', ltrim(trim((string) $v), '/')),
            $values
        ));
    }
}
