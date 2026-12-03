<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Cakupan data staff (koordinator) berdasarkan profil personel-nya.
 *
 * Tabel users TIDAK punya kolom matra/angkatan, sehingga pengecekan lama
 * `$user->matra` selalu null dan filter koordinator tidak pernah berlaku.
 * Helper ini memakai `$user->personel` dan gagal-tertutup ('__none__') bila
 * koordinator belum punya profil personel.
 */
class StaffScope
{
    public const NONE = '__none__';

    /**
     * @return array{0: ?string, 1: ?string} [matra, angkatan]; null = tidak dibatasi.
     */
    public static function resolve($user = null): array
    {
        $user = $user ?: (Auth::guard('web')->user() ?: Auth::guard('pju')->user());
        if (!$user) {
            return [self::NONE, self::NONE];
        }
        if (!method_exists($user, 'hasRole') || $user instanceof \App\Models\Pju) {
            // Akun PJU membawa kolom matra sendiri (kosong = pimpinan pusat, tanpa batas).
            return [!empty($user->matra) ? $user->matra : null, null];
        }
        if ($user->hasRole('admin') || $user->hasRole('komandan')) {
            return [null, null];
        }
        if ($user->hasRole('kordinator_matra')) {
            return [$user->personel?->matra ?: self::NONE, null];
        }
        if ($user->hasRole('kordinator_angkatan')) {
            return [$user->personel?->matra ?: self::NONE, $user->personel?->angkatan ?: self::NONE];
        }
        // Peran lain (mis. personel) tidak punya cakupan staff.
        return [self::NONE, self::NONE];
    }

    /** Terapkan cakupan ke query Personel. */
    public static function applyToPersonel($query, $user = null, string $prefix = '')
    {
        [$matra, $angkatan] = self::resolve($user);
        return $query
            ->when($matra, fn ($q) => $q->where($prefix . 'matra', $matra))
            ->when($angkatan, fn ($q) => $q->where($prefix . 'angkatan', $angkatan));
    }

    /** Terapkan cakupan ke query model yang punya relasi `personel`. */
    public static function applyViaPersonel($query, $user = null, string $relation = 'personel')
    {
        [$matra, $angkatan] = self::resolve($user);
        if (!$matra && !$angkatan) {
            return $query;
        }
        return $query->whereHas($relation, function ($p) use ($matra, $angkatan) {
            $p->when($matra, fn ($q) => $q->where('matra', $matra))
              ->when($angkatan, fn ($q) => $q->where('angkatan', $angkatan));
        });
    }

    /** Apakah personel ini berada dalam cakupan pemanggil. */
    public static function allows($personel, $user = null): bool
    {
        if (!$personel) {
            return false;
        }
        [$matra, $angkatan] = self::resolve($user);
        if ($matra && $personel->matra !== $matra) {
            return false;
        }
        if ($angkatan && (string) $personel->angkatan !== (string) $angkatan) {
            return false;
        }
        return true;
    }

    /** 404 bila personel di luar cakupan (tidak membocorkan keberadaan data). */
    public static function authorize($personel, $user = null): void
    {
        abort_unless(self::allows($personel, $user), 404);
    }
}
