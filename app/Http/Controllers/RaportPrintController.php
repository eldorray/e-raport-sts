<?php

namespace App\Http\Controllers;

use App\Models\EkskulPenilaian;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Mengajar;
use App\Models\Penilaian;
use App\Models\PrintSetting;
use App\Models\RaporMetadata;
use App\Models\SchoolProfile;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use App\Services\GradeDescriptorService;
use App\Services\PenyimpananNilaiService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * Controller untuk mencetak rapor siswa.
 *
 * Menangani tampilan cetak rapor dengan nilai, deskripsi, dan metadata.
 */
class RaportPrintController extends Controller
{
    /**
     * Menampilkan halaman cetak rapor siswa.
     *
     * @param  Request  $request  HTTP request
     * @param  Siswa  $siswa  Instance siswa dari route model binding
     * @return View Halaman cetak rapor
     */
    public function show(Request $request, Siswa $siswa): View|\Illuminate\Http\RedirectResponse
    {
        $tahunId = $request->integer('tahun_ajaran_id') ?: session('selected_tahun_ajaran_id');
        $semester = $request->input('semester') ?: session('selected_semester');

        $this->validateContext($tahunId, $semester);
        $this->authorizeAccess($request->user(), $siswa, $tahunId);

        $kelas = $siswa->kelas;

        // Validate student has a class assigned
        if (! $kelas) {
            return redirect()->back()->with('error', __('Siswa belum ditempatkan di kelas. Silakan tetapkan kelas terlebih dahulu.'));
        }

        $wali = $kelas->guru;

        $school = SchoolProfile::first();
        $printSetting = PrintSetting::first();
        $tahun = TahunAjaran::find($tahunId);

        $gradeService = new GradeDescriptorService;
        $nilai = $this->buildNilaiCollection($siswa->id, $tahunId, $semester, $gradeService);

        $ekskul = EkskulPenilaian::with('ekskul')
            ->where('siswa_id', $siswa->id)
            ->where('tahun_ajaran_id', $tahunId)
            ->where('semester', $semester)
            ->get();
        $ekskul = $this->satuBarisPerEkskul($ekskul);

        $meta = $this->getOrCreateMetadata($tahunId, $semester, $siswa->id, $kelas->id, $wali?->id);
        $prestasi = collect($meta->prestasi ?? [])->values()->take(3);

        $printPlace = $this->resolvePrintPlace($printSetting, $school);
        $raporDate = $this->resolveRaporDate($printSetting, $meta);
        $watermarkDataUrl = $this->buildWatermarkDataUrl($printSetting, $school);
        $namaYayasan = $printSetting?->nama_yayasan;

        return view('rapor.print', compact(
            'school',
            'siswa',
            'kelas',
            'wali',
            'tahunId',
            'semester',
            'tahun',
            'nilai',
            'ekskul',
            'meta',
            'prestasi',
            'printPlace',
            'raporDate',
            'watermarkDataUrl',
            'namaYayasan',
        ));
    }

    /**
     * Menampilkan halaman cetak rapor seluruh siswa aktif dalam satu kelas.
     *
     * @param  Request  $request  HTTP request
     * @param  Kelas  $kelas  Instance kelas dari route model binding
     * @return View Halaman cetak rapor satu kelas
     */
    public function kelas(Request $request, Kelas $kelas): View
    {
        return view('rapor.print-kelas', $this->buildKelasData($request, $kelas));
    }

    /**
     * Mengunduh rapor seluruh siswa aktif satu kelas sebagai file ZIP berisi satu PDF per siswa.
     *
     * Data, hak akses, dan konteks tahun ajaran/semester sama dengan kelas(). Cocok untuk
     * mengirim rapor digital ke orang tua satu per satu.
     */
    public function kelasPdf(Request $request, Kelas $kelas): BinaryFileResponse|\Illuminate\Http\RedirectResponse
    {
        $data = $this->buildKelasData($request, $kelas);

        if ($data['lembars']->isEmpty()) {
            return redirect()->back()->with('error', __('Belum ada siswa aktif di kelas ini.'));
        }

        // Satu PDF per siswa bisa memakan waktu untuk kelas besar
        @set_time_limit(300);

        $shared = [
            'school' => $data['school'],
            'kelas' => $data['kelas'],
            'wali' => $data['wali'],
            'tahun' => $data['tahun'],
            'semester' => $data['semester'],
            'printPlace' => $data['printPlace'],
            'namaYayasan' => $data['namaYayasan'],
            'watermarkText' => $this->resolveWatermarkText(PrintSetting::first(), $data['school']),
            'logoKiri' => $this->imageDataUri($data['school']?->logo ? storage_path('app/public/'.$data['school']->logo) : null),
            'logoKanan' => $this->imageDataUri($data['school']?->logo_right
                ? storage_path('app/public/'.$data['school']->logo_right)
                : public_path('images/logo-kemenag.png')),
        ];

        $zipPath = tempnam(sys_get_temp_dir(), 'rapor-kelas-');
        $zip = new ZipArchive;

        if ($zipPath === false || $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            abort(500, __('Gagal membuat file ZIP rapor.'));
        }

        foreach ($data['lembars']->values() as $i => $lembar) {
            $pdf = Pdf::loadView('rapor.pdf', [...$shared, ...$lembar])
                // F4 / folio 210 x 330 mm, sama dengan @page cetak rapor
                ->setPaper([0, 0, 595.28, 935.43]);

            $namaPdf = sprintf('%02d - %s.pdf', $i + 1, $this->sanitizeFilename($lembar['siswa']->nama));
            $zip->addFromString($namaPdf, $pdf->output());
        }

        $zip->close();

        $namaZip = $this->sanitizeFilename(sprintf(
            'Rapor %s - %s %s.zip',
            $data['kelas']->nama,
            $data['tahun']->nama ?? '',
            ucfirst($data['semester']),
        ));

        return response()->download($zipPath, $namaZip, ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
    }

    /**
     * Data bersama untuk cetak rapor satu kelas (HTML) dan unduhan PDF-nya.
     *
     * Konteks tahun ajaran & semester diambil dari kelas itu sendiri (bukan dari
     * query string). Metadata rapor hanya dibaca, tidak dibuat, agar pratinjau
     * tidak meninggalkan baris RaporMetadata.
     *
     * @return array<string, mixed>
     */
    private function buildKelasData(Request $request, Kelas $kelas): array
    {
        $this->authorizeKelasAccess($request->user(), $kelas);

        $tahun = $kelas->tahun_ajaran_id ? TahunAjaran::find($kelas->tahun_ajaran_id) : null;
        // Satu baris TahunAjaran = satu semester; sesi hanya cadangan bila kolomnya kosong
        $semester = $tahun?->semester ?: session('selected_semester');

        if (! $tahun || ! $semester) {
            abort(422, __('Kelas ini belum terhubung dengan tahun ajaran dan semester.'));
        }

        $tahunId = $tahun->id;
        $semester = (string) $semester;

        $siswas = $kelas->siswas()
            ->where('is_active', true)
            ->orderBy('nama')
            ->get();
        $siswaIds = $siswas->pluck('id');

        $wali = $kelas->guru;
        $school = SchoolProfile::first();
        $printSetting = PrintSetting::first();

        $metaPerSiswa = RaporMetadata::query()
            ->where('tahun_ajaran_id', $tahunId)
            ->where('semester', $semester)
            ->whereIn('siswa_id', $siswaIds)
            ->get()
            ->keyBy('siswa_id');

        $ekskulPerSiswa = EkskulPenilaian::with('ekskul')
            ->where('tahun_ajaran_id', $tahunId)
            ->where('semester', $semester)
            ->whereIn('siswa_id', $siswaIds)
            ->get()
            ->groupBy('siswa_id')
            ->map(fn (\Illuminate\Support\Collection $baris) => $this->satuBarisPerEkskul($baris));

        $gradeService = new GradeDescriptorService;

        $lembars = $siswas->map(fn (Siswa $siswa): array => $this->buildLembar(
            $siswa,
            $tahunId,
            $semester,
            $metaPerSiswa->get($siswa->id) ?? $this->makeDefaultMetadata($tahunId, $semester, $siswa->id, $kelas->id, $wali?->id),
            $ekskulPerSiswa->get($siswa->id, collect()),
            $printSetting,
            $gradeService,
        ));

        return [
            'school' => $school,
            'kelas' => $kelas,
            'wali' => $wali,
            'tahun' => $tahun,
            'semester' => $semester,
            'lembars' => $lembars,
            'printPlace' => $this->resolvePrintPlace($printSetting, $school),
            'watermarkDataUrl' => $this->buildWatermarkDataUrl($printSetting, $school),
            'namaYayasan' => $printSetting?->nama_yayasan,
        ];
    }

    /**
     * Membuang karakter yang tidak boleh ada di nama file unduhan.
     */
    private function sanitizeFilename(string $nama): string
    {
        $bersih = preg_replace('/[\\\\\/:*?"<>|]+/', '-', $nama) ?? $nama;

        return trim((string) preg_replace('/\s+/', ' ', $bersih));
    }

    /**
     * Gambar lokal sebagai data URI agar Dompdf tidak perlu mengambil URL (tanpa akses jaringan/chroot).
     */
    private function imageDataUri(?string $path): ?string
    {
        if (! $path || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $mime = mime_content_type($path) ?: 'image/png';

        if (! str_starts_with($mime, 'image/')) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path));
    }

    /**
     * Data satu siswa untuk partial rapor.partials.lembar (sama seperti yang disiapkan show()).
     *
     * @param  \Illuminate\Support\Collection<int, EkskulPenilaian>  $ekskul
     * @return array<string, mixed>
     */
    private function buildLembar(
        Siswa $siswa,
        int $tahunId,
        string $semester,
        RaporMetadata $meta,
        \Illuminate\Support\Collection $ekskul,
        ?PrintSetting $printSetting,
        GradeDescriptorService $gradeService
    ): array {
        return [
            'siswa' => $siswa,
            'nilai' => $this->buildNilaiCollection($siswa->id, $tahunId, $semester, $gradeService),
            'ekskul' => $ekskul,
            'meta' => $meta,
            'prestasi' => collect($meta->prestasi ?? [])->values()->take(3),
            'raporDate' => $this->resolveRaporDate($printSetting, $meta),
        ];
    }

    /**
     * Satu baris per ekskul untuk seorang siswa.
     *
     * Pergantian pembina dapat menyisakan dua baris untuk ekskul yang sama
     * (satu milik pembina lama, satu milik pembina baru). Cetak baris yang
     * sudah berisi nilai/catatan, lalu yang terbaru diubah.
     *
     * @param  \Illuminate\Support\Collection<int, EkskulPenilaian>  $ekskul
     * @return \Illuminate\Support\Collection<int, EkskulPenilaian>
     */
    private function satuBarisPerEkskul(\Illuminate\Support\Collection $ekskul): \Illuminate\Support\Collection
    {
        return $ekskul
            ->sortByDesc(fn (EkskulPenilaian $e): array => [
                (int) ($e->nilai !== null) + (int) (trim((string) $e->catatan) !== ''),
                $e->updated_at?->getTimestamp() ?? 0,
                (int) $e->id,
            ])
            ->unique('ekskul_id')
            ->sortBy('id')
            ->values();
    }

    /**
     * Otorisasi cetak rapor satu kelas: admin semua kelas, guru hanya kelas yang ia walikan.
     */
    private function authorizeKelasAccess(User $user, Kelas $kelas): void
    {
        $roleSlug = strtolower((string) ($user->role ?? ''));

        if ($roleSlug === 'admin') {
            return;
        }

        if ($roleSlug !== 'guru') {
            abort(403, __('Anda tidak memiliki akses ke kelas ini.'));
        }

        $guru = Guru::where('user_id', $user->id)->first();

        // Guru mapel yang bukan wali kelas tidak boleh mencetak rapor satu kelas
        if (! $guru || ! $kelas->guru_id || (int) $kelas->guru_id !== (int) $guru->id) {
            abort(403, __('Anda tidak memiliki akses ke kelas ini.'));
        }
    }

    /**
     * Metadata default di memori (tidak disimpan) untuk siswa yang belum punya metadata rapor.
     */
    private function makeDefaultMetadata(int $tahunId, string $semester, int $siswaId, ?int $kelasId, ?int $waliId): RaporMetadata
    {
        return new RaporMetadata([
            'tahun_ajaran_id' => $tahunId,
            'semester' => $semester,
            'siswa_id' => $siswaId,
            'kelas_id' => $kelasId,
            'wali_guru_id' => $waliId,
            'tanggal_rapor' => now(),
            'prestasi' => [],
        ]);
    }

    /**
     * Validasi konteks tahun ajaran dan semester.
     */
    private function validateContext(?int $tahunId, ?string $semester): void
    {
        if (! $tahunId || ! $semester) {
            abort(422, __('Pilih tahun ajaran dan semester terlebih dahulu.'));
        }
    }

    /**
     * Otorisasi akses ke rapor siswa.
     */
    private function authorizeAccess(User $user, Siswa $siswa, int $tahunId): void
    {
        $roleSlug = strtolower((string) ($user->role ?? ''));
        $isAdmin = $roleSlug === 'admin';

        if ($isAdmin) {
            return;
        }

        $isGuru = $roleSlug === 'guru';
        if (! $isGuru) {
            abort(403, __('Anda tidak memiliki akses ke rapor siswa ini.'));
        }

        $guru = Guru::where('user_id', $user->id)->first();
        if (! $guru) {
            abort(403, __('Akun Anda belum terhubung dengan data guru.'));
        }

        $kelas = $siswa->kelas;
        $wali = $kelas?->guru;

        $isWali = $wali && $wali->id === $guru->id;
        $isMengajar = Mengajar::where('guru_id', $guru->id)
            ->where('tahun_ajaran_id', $tahunId)
            ->when($kelas?->id, fn ($q) => $q->where('kelas_id', $kelas->id))
            ->exists();

        if (! $isWali && ! $isMengajar) {
            abort(403, __('Anda tidak memiliki akses ke rapor siswa ini.'));
        }
    }

    /**
     * Build koleksi nilai dengan deskriptor menggunakan GradeDescriptorService.
     *
     * @return \Illuminate\Support\Collection<int, array{mapel: \App\Models\MataPelajaran|null, sumatif: float|null, sts: float|null, rapor: float|null, deskripsi: string, descriptor: array{predikat: string, keterangan: string, kalimat: string}|null, kelompok: string|null, urutan: string|null}>
     */
    private function buildNilaiCollection(
        int $siswaId,
        int $tahunId,
        string $semester,
        GradeDescriptorService $gradeService
    ): \Illuminate\Support\Collection {
        $penyimpanan = app(PenyimpananNilaiService::class);

        return Penilaian::with(['mataPelajaran', 'guru.user', 'mengajar.guru.user'])
            ->where('siswa_id', $siswaId)
            ->where('tahun_ajaran_id', $tahunId)
            ->where('semester', $semester)
            ->get()
            // Pergantian guru dapat menyisakan beberapa penilaian untuk mapel
            // yang sama. Cetak satu baris: terlengkap, lalu perubahan terbaru
            // (aturan yang sama dengan ledger).
            ->sortByDesc(fn (Penilaian $n): array => Penilaian::prioritasCetak($n))
            ->unique('mata_pelajaran_id')
            ->map(function ($n) use ($gradeService, $penyimpanan) {
                // Bobot snapshot milik jadwal, bukan bobot terkini akun guru
                $bobot = $penyimpanan->bobotMengajar($n->mengajar, $n->guru?->user);
                $bobotSumatif = $bobot['sumatif'];
                $bobotSts = $bobot['sts'];

                $result = $gradeService->calculateWithDescriptor(
                    $n->nilai_sumatif,
                    $n->nilai_sts,
                    $n->materi_tp,
                    $bobotSumatif,
                    $bobotSts,
                );

                return [
                    'mapel' => $n->mataPelajaran,
                    'sumatif' => $n->nilai_sumatif,
                    'sts' => $n->nilai_sts,
                    'rapor' => $result['rapor'],
                    'deskripsi' => $this->buildFallbackDeskripsi($n->materi_tp),
                    'descriptor' => $result['descriptor'],
                    'kelompok' => $n->mataPelajaran?->kelompok,
                    'urutan' => $n->mataPelajaran?->urutan,
                ];
            })
            ->sortBy(fn ($row) => sprintf(
                '%s-%03d-%s',
                $row['kelompok'] ?? 'Z',
                $row['urutan'] ?? 999,
                $row['mapel']?->nama_mapel
            ))
            ->values();
    }

    /**
     * Teks fallback untuk kolom Capaian Kompetensi ketika deskriptor belum bisa
     * dihitung (nilai sumatif/STS belum lengkap).
     */
    private function buildFallbackDeskripsi(?string $materiTp): string
    {
        $materi = trim((string) $materiTp);

        if ($materi === '') {
            return __('Nilai belum lengkap.');
        }

        return __('Nilai belum lengkap untuk materi: :materi', ['materi' => $materi]);
    }

    /**
     * Get or create rapor metadata.
     */
    private function getOrCreateMetadata(
        int $tahunId,
        string $semester,
        int $siswaId,
        ?int $kelasId,
        ?int $waliId
    ): RaporMetadata {
        return RaporMetadata::firstOrCreate([
            'tahun_ajaran_id' => $tahunId,
            'semester' => $semester,
            'siswa_id' => $siswaId,
        ], [
            'kelas_id' => $kelasId,
            'wali_guru_id' => $waliId,
            'tanggal_rapor' => now(),
            'prestasi' => [],
        ]);
    }

    /**
     * Resolve print place from settings or school profile.
     */
    private function resolvePrintPlace(?PrintSetting $printSetting, ?SchoolProfile $school): string
    {
        return $printSetting?->tempat_cetak ?? $school?->city ?? 'Tangerang';
    }

    /**
     * Resolve rapor date from settings or metadata.
     */
    private function resolveRaporDate(?PrintSetting $printSetting, RaporMetadata $meta): \Carbon\Carbon
    {
        return $printSetting?->tanggal_cetak_rapor ?? $meta->tanggal_rapor ?? now();
    }

    /**
     * Build watermark SVG data URL.
     */
    private function buildWatermarkDataUrl(?PrintSetting $printSetting, ?SchoolProfile $school): ?string
    {
        $watermarkText = $this->resolveWatermarkText($printSetting, $school);

        if (! $watermarkText) {
            return null;
        }

        $svg = sprintf(
            "<svg xmlns='http://www.w3.org/2000/svg' width='150' height='100' viewBox='0 0 150 100'><text x='0' y='30' fill='#2e6b3a' font-size='14' font-family='Times New Roman,serif' transform='rotate(30 0 30)'>%s</text></svg>",
            $watermarkText,
        );

        return 'data:image/svg+xml,'.rawurlencode($svg);
    }

    /**
     * Teks watermark: dari pengaturan cetak (boleh dikosongkan), atau nama sekolah bila belum ada pengaturan.
     */
    private function resolveWatermarkText(?PrintSetting $printSetting, ?SchoolProfile $school): ?string
    {
        if ($printSetting) {
            $watermarkText = trim((string) $printSetting->watermark);

            return $watermarkText === '' ? null : $watermarkText;
        }

        return $school?->name ?: 'MI Daarul Hikmah';
    }
}
