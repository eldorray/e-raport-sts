<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Guru;
use App\Models\Kelas;
use App\Services\KunciRaporService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Kunci / buka kunci (finalisasi) rapor per kelas.
 *
 * Mengunci boleh dilakukan admin atau wali kelas tersebut. Membuka kunci
 * hanya admin (rute ada di grup admin), supaya rapor yang sudah final tidak
 * dibuka-tutup sendiri oleh guru.
 *
 * Konteks tahun ajaran & semester diambil dari sesi, sama seperti halaman
 * rapor lainnya.
 */
class KunciRaporController extends Controller
{
    public function __construct(private readonly KunciRaporService $kunciRapor) {}

    /**
     * Kunci rapor satu kelas pada tahun ajaran & semester terpilih.
     */
    public function store(Request $request, Kelas $kelas): RedirectResponse
    {
        [$tahunId, $semester] = $this->konteks($request, $kelas);

        if ($request->user()->role !== 'admin') {
            $guru = Guru::where('user_id', $request->user()->id)->first();

            if (! $guru || (int) $kelas->guru_id !== (int) $guru->id) {
                abort(403, __('Hanya admin atau wali kelas ini yang dapat mengunci rapor.'));
            }
        }

        $this->kunciRapor->kunciKelas($kelas, $tahunId, $semester, $request->user());

        return back()->with('status', __('Rapor kelas :kelas dikunci. Nilai dan data rapor kelas ini tidak bisa diubah sampai kuncinya dibuka admin.', ['kelas' => $kelas->nama]));
    }

    /**
     * Buka kunci rapor satu kelas (khusus admin).
     */
    public function destroy(Request $request, Kelas $kelas): RedirectResponse
    {
        [$tahunId, $semester] = $this->konteks($request, $kelas);

        $dibuka = $this->kunciRapor->bukaKunci($kelas, $tahunId, $semester);

        return back()->with('status', $dibuka
            ? __('Kunci rapor kelas :kelas dibuka. Nilai dan data rapor kelas ini bisa diubah lagi.', ['kelas' => $kelas->nama])
            : __('Rapor kelas :kelas memang belum dikunci.', ['kelas' => $kelas->nama]));
    }

    /**
     * Tahun ajaran & semester dari sesi, dan pastikan kelas milik tahun ajaran itu.
     *
     * @return array{0: int, 1: string}
     */
    private function konteks(Request $request, Kelas $kelas): array
    {
        $tahunId = (int) session('selected_tahun_ajaran_id');
        $semester = trim((string) session('selected_semester'));

        if (! $tahunId || $semester === '') {
            abort(422, __('Pilih tahun ajaran dan semester terlebih dahulu.'));
        }

        if ((int) $kelas->tahun_ajaran_id !== $tahunId) {
            abort(422, __('Kelas ini bukan milik tahun ajaran yang sedang dipilih.'));
        }

        // Form lama (dibuka sebelum semester diganti di tab lain) jangan diproses diam-diam
        if ($request->filled('semester') && strcasecmp(trim((string) $request->input('semester')), $semester) !== 0) {
            abort(422, __('Tahun ajaran atau semester sudah diganti di tab lain. Muat ulang halaman ini.'));
        }

        return [$tahunId, $semester];
    }
}
