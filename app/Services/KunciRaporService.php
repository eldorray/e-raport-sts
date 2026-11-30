<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Kelas;
use App\Models\KunciRapor;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Satu-satunya tempat aturan kunci (finalisasi) rapor per kelas.
 *
 * Rapor dikunci per kelas + tahun ajaran + semester. Selama terkunci, semua
 * jalur tulis data rapor kelas itu (nilai mapel guru, koreksi admin, ekskul,
 * tahfidz, absen, prestasi, catatan wali) harus menolak perubahan. Admin pun
 * harus membuka kunci dulu, supaya angka yang sudah dicetak tidak berubah
 * diam-diam.
 */
final class KunciRaporService
{
    /** Pesan baku saat penyimpanan ditolak karena rapor sudah dikunci. */
    public const PESAN_TERKUNCI = 'Rapor kelas ini sudah dikunci (final). Minta admin membuka kunci bila ada yang perlu diubah.';

    /**
     * Kunci rapor yang berlaku untuk kelas pada tahun ajaran & semester, bila ada.
     */
    public function kunci(?int $kelasId, ?int $tahunId, ?string $semester): ?KunciRapor
    {
        $semester = trim((string) $semester);

        if (! $kelasId || ! $tahunId || $semester === '') {
            return null;
        }

        return KunciRapor::with('pengunci:id,name')
            ->where('kelas_id', $kelasId)
            ->where('tahun_ajaran_id', $tahunId)
            ->where('semester', $semester)
            ->first();
    }

    /**
     * Apakah rapor kelas pada tahun ajaran & semester sudah dikunci.
     */
    public function terkunci(?int $kelasId, ?int $tahunId, ?string $semester): bool
    {
        return $this->kunci($kelasId, $tahunId, $semester) !== null;
    }

    /**
     * ID kelas yang rapornya terkunci di antara daftar kelas.
     *
     * @param  iterable<int|string|null>  $kelasIds
     * @return Collection<int, int>
     */
    public function kelasTerkunci(iterable $kelasIds, ?int $tahunId, ?string $semester): Collection
    {
        $ids = collect($kelasIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        $semester = trim((string) $semester);

        if ($ids->isEmpty() || ! $tahunId || $semester === '') {
            return collect();
        }

        return KunciRapor::whereIn('kelas_id', $ids)
            ->where('tahun_ajaran_id', $tahunId)
            ->where('semester', $semester)
            ->pluck('kelas_id')
            ->map(fn ($id): int => (int) $id)
            ->values();
    }

    /**
     * ID siswa (dari daftar) yang kelasnya sudah dikunci.
     *
     * Dipakai untuk data yang lintas kelas seperti ekskul.
     *
     * @param  iterable<int|string>  $siswaIds
     * @return Collection<int, int>
     */
    public function siswaTerkunci(iterable $siswaIds, ?int $tahunId, ?string $semester): Collection
    {
        $ids = collect($siswaIds)->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $kelasPerSiswa = Siswa::whereIn('id', $ids)->pluck('kelas_id', 'id');
        $kelasTerkunci = $this->kelasTerkunci($kelasPerSiswa->values(), $tahunId, $semester);

        return $kelasPerSiswa
            ->filter(fn ($kelasId): bool => $kelasId !== null && $kelasTerkunci->contains((int) $kelasId))
            ->keys()
            ->map(fn ($id): int => (int) $id)
            ->values();
    }

    /**
     * Kunci rapor kelas. Mengunci ulang kelas yang sudah terkunci tidak mengubah apa pun.
     */
    public function kunciKelas(Kelas $kelas, int $tahunId, string $semester, User $user): KunciRapor
    {
        return KunciRapor::firstOrCreate(
            [
                'kelas_id' => $kelas->id,
                'tahun_ajaran_id' => $tahunId,
                'semester' => trim($semester),
            ],
            [
                'dikunci_oleh' => $user->id,
                'dikunci_pada' => now(),
            ],
        );
    }

    /**
     * Buka kunci rapor kelas.
     *
     * @return bool True bila ada kunci yang dibuka
     */
    public function bukaKunci(Kelas $kelas, int $tahunId, string $semester): bool
    {
        return KunciRapor::where('kelas_id', $kelas->id)
            ->where('tahun_ajaran_id', $tahunId)
            ->where('semester', trim($semester))
            ->delete() > 0;
    }
}
