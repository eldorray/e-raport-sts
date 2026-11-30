<?php

namespace App\Http\Controllers;

use App\Models\Ekskul;
use App\Models\EkskulPenilaian;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Mengajar;
use App\Models\Penilaian;
use App\Models\Siswa;
use App\Models\TahfidzPenilaian;
use App\Models\TahunAjaran;
use App\Services\KunciRaporService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Aplikasi guru versi PWA (mobile-first).
 *
 * Hanya dipakai oleh akun dengan role guru. Penyimpanan nilai sengaja memakai
 * rute yang sama dengan versi desktop (guru.penilaian.store) supaya aturan
 * validasi, bobot, dan hak aksesnya tetap satu sumber.
 */
class PwaGuruController extends Controller
{
    /**
     * Beranda aplikasi guru: ringkasan progres penilaian.
     *
     * @param  Request  $request  HTTP request
     * @return View Halaman beranda aplikasi guru
     */
    public function beranda(Request $request): View
    {
        $konteks = $this->konteks($request);

        if (! $konteks['guru'] || ! $konteks['tahunId']) {
            return view('guru.pwa.beranda', $konteks + $this->dataTampilan($konteks, false) + [
                'penugasan' => collect(),
                'ringkasan' => $this->ringkasanKosong(),
                'lanjutkan' => collect(),
                'kelasWali' => null,
            ]);
        }

        $penugasan = $this->penugasan($konteks);
        $ringkasan = $this->ringkasan($penugasan, $konteks);
        $lanjutkan = $this->butuhPerhatian($penugasan, $konteks)->take(3)->values();
        $kelasWali = $this->kelasWali($konteks);

        return view('guru.pwa.beranda', $konteks + $this->dataTampilan($konteks, $kelasWali !== null) + [
            'penugasan' => $penugasan,
            'ringkasan' => $ringkasan,
            'lanjutkan' => $lanjutkan,
            'kelasWali' => $kelasWali,
        ]);
    }

    /**
     * Daftar penugasan mengajar guru beserta progres pengisian nilainya.
     *
     * @param  Request  $request  HTTP request
     * @return View Halaman daftar nilai
     */
    public function nilai(Request $request): View
    {
        $konteks = $this->konteks($request);

        if (! $konteks['guru'] || ! $konteks['tahunId']) {
            return view('guru.pwa.nilai', $konteks + $this->dataTampilan($konteks, false) + [
                'perKelas' => collect(),
                'progres' => [],
                'jumlahSiswaPerKelas' => [],
            ]);
        }

        $penugasan = $this->penugasan($konteks);

        return view('guru.pwa.nilai', [
            'perKelas' => $penugasan->groupBy('kelas_id'),
            'progres' => $this->progres($penugasan, $konteks),
            'jumlahSiswaPerKelas' => $this->jumlahSiswaPerKelas($penugasan),
        ] + $konteks + $this->dataTampilan($konteks));
    }

    /**
     * Form input nilai cepat untuk satu penugasan mengajar.
     *
     * @param  Request  $request  HTTP request
     * @param  Mengajar  $mengajar  Penugasan mengajar dari route model binding
     * @return View Halaman input nilai
     */
    public function formNilai(Request $request, Mengajar $mengajar): View
    {
        $konteks = $this->konteks($request);

        if (! $konteks['guru'] || $mengajar->guru_id !== $konteks['guru']->id) {
            abort(403, __('Anda tidak memiliki akses ke penilaian ini.'));
        }

        if (! $konteks['tahunId'] || $mengajar->tahun_ajaran_id !== $konteks['tahunId']) {
            abort(404, __('Penilaian tidak tersedia untuk tahun ajaran ini.'));
        }

        $siswas = Siswa::where('kelas_id', $mengajar->kelas_id)
            ->orderBy('nama')
            ->get();

        $nilaiBySiswa = Penilaian::with('pengoreksi:id,name')
            ->where('mengajar_id', $mengajar->id)
            ->where('tahun_ajaran_id', $konteks['tahunId'])
            ->when($konteks['semester'], fn ($query) => $query->where('semester', $konteks['semester']))
            ->whereIn('siswa_id', $siswas->pluck('id'))
            ->get()
            ->keyBy('siswa_id');

        $user = $request->user();
        $kunciRapor = app(KunciRaporService::class)->kunci((int) $mengajar->kelas_id, (int) $konteks['tahunId'], $konteks['semester']);

        return view('guru.pwa.nilai-form', [
            'mengajar' => $mengajar->load(['kelas', 'mataPelajaran']),
            'siswas' => $siswas,
            'nilaiBySiswa' => $nilaiBySiswa,
            'bobotSumatif' => (float) ($user->bobot_sumatif ?? config('rapor.bobot_sumatif', 50)),
            'bobotSts' => (float) ($user->bobot_sts ?? config('rapor.bobot_sts', 50)),
            'materiTp' => $nilaiBySiswa->first()?->materi_tp,
            'canEdit' => (bool) $konteks['tahunAjaran']?->is_active && $kunciRapor === null,
            'kunciRapor' => $kunciRapor,
        ] + $konteks);
    }

    /**
     * Daftar ekskul yang diampu guru beserta progres penilaiannya.
     *
     * @param  Request  $request  HTTP request
     * @return View Halaman daftar ekskul
     */
    public function ekskul(Request $request): View
    {
        $konteks = $this->konteks($request);
        $daftar = collect();
        $progres = [];

        if ($konteks['guru']) {
            $daftar = Ekskul::where('guru_id', $konteks['guru']->id)
                ->orderBy('nama')
                ->get();

            $progres = $this->progresEkskul($daftar, $konteks);
        }

        return view('guru.pwa.ekskul', $konteks + $this->dataTampilan($konteks) + [
            'daftar' => $daftar,
            'progres' => $progres,
        ]);
    }

    /**
     * Form penilaian ekskul untuk satu ekskul yang diampu guru.
     *
     * @param  Request  $request  HTTP request
     * @param  Ekskul  $ekskul  Ekskul dari route model binding
     * @return View Halaman penilaian ekskul
     */
    public function formEkskul(Request $request, Ekskul $ekskul): View
    {
        $konteks = $this->konteks($request);

        if (! $konteks['guru'] || $ekskul->guru_id !== $konteks['guru']->id) {
            abort(403, __('Anda tidak memiliki akses ke penilaian ekskul ini.'));
        }

        $nilaiBySiswa = EkskulPenilaian::where('ekskul_id', $ekskul->id)
            ->where('guru_id', $konteks['guru']->id)
            ->when($konteks['tahunId'], fn ($query) => $query->where('tahun_ajaran_id', $konteks['tahunId']))
            ->when($konteks['semester'], fn ($query) => $query->where('semester', $konteks['semester']))
            ->get()
            ->keyBy('siswa_id');

        $peserta = $nilaiBySiswa->isNotEmpty()
            ? Siswa::with('kelas')->whereIn('id', $nilaiBySiswa->keys())->orderBy('nama')->get()
            : collect();

        // Data siswa disalin per tahun ajaran, jadi hanya tawarkan salinan tahun ajaran terpilih.
        $tersedia = $konteks['tahunId']
            ? Siswa::with('kelas')
                ->where('tahun_ajaran_id', $konteks['tahunId'])
                ->where('is_active', true)
                ->whereNotIn('id', $nilaiBySiswa->keys())
                ->orderBy('nama')
                ->get()
            : collect();

        return view('guru.pwa.ekskul-form', [
            'ekskul' => $ekskul,
            'peserta' => $peserta,
            'nilaiBySiswa' => $nilaiBySiswa,
            'tersedia' => $tersedia,
            'canEdit' => (bool) $konteks['tahunAjaran']?->is_active,
            'siswaTerkunci' => app(KunciRaporService::class)->siswaTerkunci($nilaiBySiswa->keys(), $konteks['tahunId'], $konteks['semester']),
        ] + $konteks);
    }

    /**
     * Halaman akun guru: identitas, tahun ajaran, bobot nilai, tema, sandi, dan keluar.
     *
     * @param  Request  $request  HTTP request
     * @return View Halaman akun
     */
    public function akun(Request $request): View
    {
        $konteks = $this->konteks($request);
        $user = $request->user();

        return view('guru.pwa.akun', $konteks + $this->dataTampilan($konteks) + [
            'user' => $user,
            'bobotSumatif' => (float) ($user->bobot_sumatif ?? config('rapor.bobot_sumatif', 50)),
            'bobotSts' => (float) ($user->bobot_sts ?? config('rapor.bobot_sts', 50)),
        ]);
    }

    /**
     * Halaman wali kelas: kelas yang diampu, kelengkapan nilai, dan cetak dokumen.
     *
     * @param  Request  $request  HTTP request
     * @return View Halaman wali kelas
     */
    public function wali(Request $request): View
    {
        $konteks = $this->konteks($request);
        $kelas = $this->kelasWali($konteks);

        $siswas = collect();
        $progresSiswa = [];
        $tahfidzSiap = [];
        $ringkasan = ['siswa' => 0, 'siapCetak' => 0, 'mapel' => 0];

        if ($kelas && $konteks['tahunId']) {
            $siswas = Siswa::where('kelas_id', $kelas->id)->orderBy('nama')->get();

            $mengajars = Mengajar::where('kelas_id', $kelas->id)
                ->where('tahun_ajaran_id', $konteks['tahunId'])
                ->when($konteks['semester'], fn ($query) => $query->where('semester', $konteks['semester']))
                ->get(['id', 'mata_pelajaran_id']);

            $jumlahMapel = $mengajars->pluck('mata_pelajaran_id')->unique()->count();
            $progresSiswa = $this->progresPerSiswa($mengajars->pluck('id'), $siswas, $konteks);

            $siapCetak = collect($progresSiswa)
                ->filter(fn (array $baris): bool => $jumlahMapel > 0 && $baris['lengkap'] >= $jumlahMapel)
                ->count();

            $ringkasan = [
                'siswa' => $siswas->count(),
                'siapCetak' => $siapCetak,
                'mapel' => $jumlahMapel,
            ];

            if ($siswas->isNotEmpty()) {
                $tahfidzSiap = TahfidzPenilaian::where('tahun_ajaran_id', $konteks['tahunId'])
                    ->when($konteks['semester'], fn ($query) => $query->where('semester', $konteks['semester']))
                    ->whereIn('siswa_id', $siswas->pluck('id'))
                    ->pluck('siswa_id')
                    ->map(fn (int|string $id): int => (int) $id)
                    ->all();
            }
        }

        return view('guru.pwa.wali', $konteks + $this->dataTampilan($konteks, $kelas !== null) + [
            'kelas' => $kelas,
            'siswas' => $siswas,
            'progresSiswa' => $progresSiswa,
            'tahfidzSiap' => $tahfidzSiap,
            'ringkasan' => $ringkasan,
        ]);
    }

    /**
     * Menghitung kelengkapan nilai tiap siswa pada penugasan satu kelas.
     *
     * @param  Collection<int, int>  $mengajarIds  ID penugasan mengajar kelas
     * @param  Collection<int, Siswa>  $siswas  Siswa kelas tersebut
     * @param  array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}  $konteks
     * @return array<int, array{terisi: int, lengkap: int}> Progres per ID siswa
     */
    private function progresPerSiswa(Collection $mengajarIds, Collection $siswas, array $konteks): array
    {
        if ($mengajarIds->isEmpty() || $siswas->isEmpty()) {
            return [];
        }

        return Penilaian::whereIn('mengajar_id', $mengajarIds)
            ->where('tahun_ajaran_id', $konteks['tahunId'])
            ->when($konteks['semester'], fn ($query) => $query->where('semester', $konteks['semester']))
            ->whereIn('siswa_id', $siswas->pluck('id'))
            ->selectRaw('siswa_id')
            ->selectRaw('SUM(CASE WHEN nilai_sumatif IS NOT NULL OR nilai_sts IS NOT NULL THEN 1 ELSE 0 END) as terisi')
            ->selectRaw('SUM(CASE WHEN nilai_sumatif IS NOT NULL AND nilai_sts IS NOT NULL THEN 1 ELSE 0 END) as lengkap')
            ->groupBy('siswa_id')
            ->get()
            ->mapWithKeys(function (Penilaian $baris): array {
                $atribut = $baris->getAttributes();

                return [
                    (int) $atribut['siswa_id'] => [
                        'terisi' => (int) $atribut['terisi'],
                        'lengkap' => (int) $atribut['lengkap'],
                    ],
                ];
            })
            ->all();
    }

    /**
     * Kelas yang diampu guru sebagai wali kelas pada tahun ajaran aktif.
     *
     * @param  array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}  $konteks
     */
    private function kelasWali(array $konteks): ?Kelas
    {
        if (! $konteks['guru'] || ! $konteks['tahunId']) {
            return null;
        }

        return Kelas::with('guru')
            ->where('guru_id', $konteks['guru']->id)
            ->where('tahun_ajaran_id', $konteks['tahunId'])
            ->first();
    }

    /**
     * Menghitung jumlah peserta dan yang sudah dinilai per ekskul.
     *
     * @param  Collection<int, Ekskul>  $daftar
     * @param  array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}  $konteks
     * @return array<int, array{peserta: int, dinilai: int}>
     */
    private function progresEkskul(Collection $daftar, array $konteks): array
    {
        if ($daftar->isEmpty()) {
            return [];
        }

        return EkskulPenilaian::whereIn('ekskul_id', $daftar->pluck('id'))
            ->where('guru_id', $konteks['guru']?->id)
            ->when($konteks['tahunId'], fn ($query) => $query->where('tahun_ajaran_id', $konteks['tahunId']))
            ->when($konteks['semester'], fn ($query) => $query->where('semester', $konteks['semester']))
            ->selectRaw('ekskul_id')
            ->selectRaw('COUNT(*) as peserta')
            ->selectRaw('SUM(CASE WHEN nilai IS NOT NULL THEN 1 ELSE 0 END) as dinilai')
            ->groupBy('ekskul_id')
            ->get()
            ->mapWithKeys(function (EkskulPenilaian $baris): array {
                $atribut = $baris->getAttributes();

                return [
                    (int) $atribut['ekskul_id'] => [
                        'peserta' => (int) $atribut['peserta'],
                        'dinilai' => (int) $atribut['dinilai'],
                    ],
                ];
            })
            ->all();
    }

    /**
     * Data bingkai aplikasi (layout): pilihan tahun ajaran dan status wali kelas untuk navigasi bawah.
     *
     * @param  array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}  $konteks
     * @param  bool|null  $adaKelasWali  Status wali yang sudah diketahui pemanggil (menghemat satu kueri)
     * @return array{daftarTahun: Collection<int, TahunAjaran>, adaKelasWali: bool}
     */
    private function dataTampilan(array $konteks, ?bool $adaKelasWali = null): array
    {
        return [
            'daftarTahun' => $this->daftarTahun(),
            'adaKelasWali' => $adaKelasWali ?? $this->adaKelasWali($konteks),
        ];
    }

    /**
     * Semua tahun ajaran untuk pemilih (satu baris = satu semester), terbaru lebih dulu.
     *
     * @return Collection<int, TahunAjaran>
     */
    private function daftarTahun(): Collection
    {
        return TahunAjaran::query()
            ->orderByDesc('tahun_mulai')
            ->orderByDesc('nama')
            ->orderBy('semester')
            ->get(['id', 'nama', 'semester', 'is_active']);
    }

    /**
     * Apakah guru menjadi wali kelas pada tahun ajaran terpilih.
     *
     * @param  array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}  $konteks
     */
    private function adaKelasWali(array $konteks): bool
    {
        if (! $konteks['guru'] || ! $konteks['tahunId']) {
            return false;
        }

        return Kelas::where('guru_id', $konteks['guru']->id)
            ->where('tahun_ajaran_id', $konteks['tahunId'])
            ->exists();
    }

    /**
     * Mengumpulkan konteks halaman: guru, tahun ajaran, dan semester aktif.
     *
     * @param  Request  $request  HTTP request
     * @return array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}
     */
    private function konteks(Request $request): array
    {
        $tahunId = session('selected_tahun_ajaran_id');
        $semester = session('selected_semester');

        return [
            'guru' => Guru::where('user_id', $request->user()->id)->first(),
            'tahunId' => $tahunId ? (int) $tahunId : null,
            'semester' => $semester !== null ? (string) $semester : null,
            'tahunAjaran' => $tahunId ? TahunAjaran::query()->whereKey($tahunId)->first() : null,
        ];
    }

    /**
     * Mengambil seluruh penugasan mengajar guru pada tahun ajaran & semester aktif.
     *
     * @param  array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}  $konteks
     * @return Collection<int, Mengajar>
     */
    private function penugasan(array $konteks): Collection
    {
        return Mengajar::with(['kelas', 'mataPelajaran'])
            ->where('guru_id', $konteks['guru']?->id)
            ->where('tahun_ajaran_id', $konteks['tahunId'])
            ->when($konteks['semester'], fn ($query) => $query->where('semester', $konteks['semester']))
            ->orderBy('kelas_id')
            ->orderBy('mata_pelajaran_id')
            ->get();
    }

    /**
     * Menghitung jumlah siswa terisi pada tiap penugasan.
     *
     * @param  Collection<int, Mengajar>  $penugasan
     * @param  array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}  $konteks
     * @return array<int, array{terisi: int, lengkap: int}> Progres per ID penugasan
     */
    private function progres(Collection $penugasan, array $konteks): array
    {
        if ($penugasan->isEmpty()) {
            return [];
        }

        return Penilaian::whereIn('mengajar_id', $penugasan->pluck('id'))
            ->where('tahun_ajaran_id', $konteks['tahunId'])
            ->when($konteks['semester'], fn ($query) => $query->where('semester', $konteks['semester']))
            ->selectRaw('mengajar_id')
            ->selectRaw('SUM(CASE WHEN nilai_sumatif IS NOT NULL OR nilai_sts IS NOT NULL THEN 1 ELSE 0 END) as terisi')
            ->selectRaw('SUM(CASE WHEN nilai_sumatif IS NOT NULL AND nilai_sts IS NOT NULL THEN 1 ELSE 0 END) as lengkap')
            ->groupBy('mengajar_id')
            ->get()
            ->mapWithKeys(function (Penilaian $baris): array {
                $atribut = $baris->getAttributes();

                return [
                    (int) $atribut['mengajar_id'] => [
                        'terisi' => (int) $atribut['terisi'],
                        'lengkap' => (int) $atribut['lengkap'],
                    ],
                ];
            })
            ->all();
    }

    /**
     * Menghitung jumlah siswa per kelas untuk penugasan yang sedang ditampilkan.
     *
     * @param  Collection<int, Mengajar>  $penugasan
     * @return array<int, int> Jumlah siswa per ID kelas
     */
    private function jumlahSiswaPerKelas(Collection $penugasan): array
    {
        if ($penugasan->isEmpty()) {
            return [];
        }

        return Siswa::whereIn('kelas_id', $penugasan->pluck('kelas_id')->unique())
            ->selectRaw('kelas_id, COUNT(*) as jumlah')
            ->groupBy('kelas_id')
            ->get()
            ->mapWithKeys(function (Siswa $baris): array {
                $atribut = $baris->getAttributes();

                return [(int) $atribut['kelas_id'] => (int) $atribut['jumlah']];
            })
            ->all();
    }

    /**
     * Ringkasan progres seluruh penugasan.
     *
     * @param  Collection<int, Mengajar>  $penugasan
     * @param  array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}  $konteks
     * @return array{penugasan: int, kelas: int, siswa: int, terisi: int, lengkap: int}
     */
    private function ringkasan(Collection $penugasan, array $konteks): array
    {
        $jumlahSiswa = $this->jumlahSiswaPerKelas($penugasan);
        $progres = $this->progres($penugasan, $konteks);

        $totalSiswa = 0;
        $totalTerisi = 0;
        $totalLengkap = 0;

        foreach ($penugasan as $item) {
            $totalSiswa += $jumlahSiswa[$item->kelas_id] ?? 0;
            $totalTerisi += $progres[$item->id]['terisi'] ?? 0;
            $totalLengkap += $progres[$item->id]['lengkap'] ?? 0;
        }

        return [
            'penugasan' => $penugasan->count(),
            'kelas' => $penugasan->pluck('kelas_id')->unique()->count(),
            'siswa' => $totalSiswa,
            'terisi' => $totalTerisi,
            'lengkap' => $totalLengkap,
        ];
    }

    /**
     * Penugasan yang paling perlu diisi (nilai belum lengkap), persentase terkecil lebih dulu.
     *
     * @param  Collection<int, Mengajar>  $penugasan
     * @param  array{guru: Guru|null, tahunId: int|null, semester: string|null, tahunAjaran: TahunAjaran|null}  $konteks
     * @return Collection<int, array{mengajar: Mengajar, jumlahSiswa: int, lengkap: int, terisi: int}>
     */
    private function butuhPerhatian(Collection $penugasan, array $konteks): Collection
    {
        $jumlahSiswa = $this->jumlahSiswaPerKelas($penugasan);
        $progres = $this->progres($penugasan, $konteks);

        return $penugasan
            ->filter(function (Mengajar $item) use ($jumlahSiswa, $progres): bool {
                $jumlah = $jumlahSiswa[$item->kelas_id] ?? 0;

                return $jumlah > 0 && ($progres[$item->id]['lengkap'] ?? 0) < $jumlah;
            })
            ->sortBy(fn (Mengajar $item): float => ($progres[$item->id]['lengkap'] ?? 0) / max(1, $jumlahSiswa[$item->kelas_id] ?? 0))
            ->map(fn (Mengajar $item): array => [
                'mengajar' => $item,
                'jumlahSiswa' => $jumlahSiswa[$item->kelas_id] ?? 0,
                'lengkap' => $progres[$item->id]['lengkap'] ?? 0,
                'terisi' => $progres[$item->id]['terisi'] ?? 0,
            ])
            ->values();
    }

    /**
     * Ringkasan kosong untuk kondisi tahun ajaran belum dipilih.
     *
     * @return array{penugasan: int, kelas: int, siswa: int, terisi: int, lengkap: int}
     */
    private function ringkasanKosong(): array
    {
        return ['penugasan' => 0, 'kelas' => 0, 'siswa' => 0, 'terisi' => 0, 'lengkap' => 0];
    }
}
