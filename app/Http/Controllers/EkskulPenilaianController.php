<?php

namespace App\Http\Controllers;

use App\Models\Ekskul;
use App\Models\EkskulPenilaian;
use App\Models\Guru;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Services\KunciRaporService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EkskulPenilaianController extends Controller
{
    public function index(Request $request): View
    {
        $guru = Guru::where('user_id', $request->user()->id)->first();

        $assignments = collect();
        if ($guru) {
            $assignments = Ekskul::with('guru')
                ->where('guru_id', $guru->id)
                ->orderBy('nama')
                ->get();
        }

        return view('guru.ekskul.index', [
            'assignments' => $assignments,
        ]);
    }

    public function show(Request $request, Ekskul $ekskul): View
    {
        $guru = Guru::where('user_id', $request->user()->id)->first();
        $tahunId = session('selected_tahun_ajaran_id');
        $semester = session('selected_semester');

        if (! $guru || $ekskul->guru_id !== $guru->id) {
            abort(403, __('Anda tidak memiliki akses ke penilaian ekskul ini.'));
        }

        // Peserta milik ekskul, bukan milik pembina: pembina baru tetap melihat
        // peserta dan nilai yang diisi pembina sebelumnya.
        $existing = $this->barisPeserta($ekskul, $guru, $tahunId, $semester);

        $selectedIds = $existing->keys();

        $participants = $selectedIds->isNotEmpty()
            ? Siswa::with('kelas')->whereIn('id', $selectedIds)->orderBy('nama')->get()
            : collect();

        // Calon peserta hanya siswa aktif pada tahun ajaran yang dipilih
        $availableSiswas = $tahunId
            ? Siswa::with('kelas')
                ->where('tahun_ajaran_id', $tahunId)
                ->where('is_active', true)
                ->when($selectedIds->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $selectedIds))
                ->orderBy('nama')
                ->get()
            : collect();

        // Check if tahun ajaran is active (guru can only edit on active tahun ajaran)
        /** @var TahunAjaran|null $tahunAjaran */
        $tahunAjaran = TahunAjaran::find($tahunId);
        $canEdit = $tahunAjaran && $tahunAjaran->is_active;

        return view('guru.ekskul.show', [
            'ekskul' => $ekskul,
            'participants' => $participants,
            'availableSiswas' => $availableSiswas,
            'existing' => $existing,
            'tahunId' => $tahunId,
            'tahunAjaran' => $tahunAjaran,
            'semester' => $semester,
            'canEdit' => $canEdit,
            // Peserta dari kelas yang rapornya sudah dikunci: nilainya hanya bisa dilihat
            'siswaTerkunci' => app(KunciRaporService::class)->siswaTerkunci($selectedIds, $tahunId ? (int) $tahunId : null, $semester),
        ]);
    }

    public function store(Request $request, Ekskul $ekskul): RedirectResponse
    {
        $guru = Guru::where('user_id', $request->user()->id)->first();
        $tahunId = session('selected_tahun_ajaran_id');
        $semester = session('selected_semester');

        if (! $guru || $ekskul->guru_id !== $guru->id) {
            abort(403, __('Anda tidak memiliki akses ke penilaian ekskul ini.'));
        }

        if (! $tahunId || ! $semester) {
            return back()->withErrors(['tahun_ajaran' => __('Pilih tahun ajaran & semester terlebih dahulu.')])->withInput();
        }

        // Block guru from editing inactive tahun ajaran
        /** @var TahunAjaran|null $tahunAjaran */
        $tahunAjaran = TahunAjaran::find($tahunId);
        if (! $tahunAjaran || ! $tahunAjaran->is_active) {
            return back()->withErrors(['tahun_ajaran' => __('Tidak dapat menyimpan data pada tahun ajaran yang tidak aktif.')])->withInput();
        }

        // Form lama (dibuka sebelum tahun ajaran/semester diganti di tab lain) jangan disimpan diam-diam
        $tahunBerubah = $request->filled('tahun_ajaran_id') && (int) $request->input('tahun_ajaran_id') !== (int) $tahunId;
        $semesterBerubah = $request->filled('semester')
            && strcasecmp(trim((string) $request->input('semester')), trim((string) $semester)) !== 0;

        if ($tahunBerubah || $semesterBerubah) {
            return back()->withErrors(['tahun_ajaran' => __('Tahun ajaran atau semester sudah diganti di tab lain. Muat ulang halaman ini, lalu simpan lagi.')])->withInput();
        }

        $action = $request->input('action', 'save');
        $kunciRapor = app(KunciRaporService::class);

        if ($action === 'add') {
            $data = $request->validate([
                'siswa_ids' => ['required', 'array'],
                'siswa_ids.*' => [Rule::exists('siswas', 'id')->where('tahun_ajaran_id', $tahunId)],
            ], [
                'siswa_ids.*.exists' => __('Siswa yang dipilih tidak terdaftar pada tahun ajaran yang sedang dipilih.'),
            ]);

            $terkunci = $kunciRapor->siswaTerkunci($data['siswa_ids'], (int) $tahunId, (string) $semester);
            $data['siswa_ids'] = array_values(array_filter($data['siswa_ids'], fn ($id) => ! $terkunci->contains((int) $id)));

            if ($data['siswa_ids'] === []) {
                return back()->withErrors(['kunci_rapor' => __('Siswa yang dipilih berada di kelas yang rapornya sudah dikunci (final).')]);
            }

            DB::transaction(function () use ($data, $ekskul, $guru, $tahunId, $semester) {
                foreach ($data['siswa_ids'] as $siswaId) {
                    // Siswa yang sudah jadi peserta (dari pembina mana pun) tidak ditambah lagi
                    EkskulPenilaian::firstOrCreate([
                        'ekskul_id' => $ekskul->id,
                        'siswa_id' => $siswaId,
                        'tahun_ajaran_id' => $tahunId,
                        'semester' => $semester,
                    ], [
                        'guru_id' => $guru->id,
                    ]);
                }
            });

            return back()->with('status', __('Siswa ditambahkan ke penilaian ekskul.').$this->pesanDilewati($terkunci->count()));
        }

        if ($action === 'remove') {
            $data = $request->validate([
                'siswa_id' => ['required', 'exists:siswas,id'],
            ]);

            if ($kunciRapor->siswaTerkunci([$data['siswa_id']], (int) $tahunId, (string) $semester)->isNotEmpty()) {
                return back()->withErrors(['kunci_rapor' => __(KunciRaporService::PESAN_TERKUNCI)]);
            }

            EkskulPenilaian::where('ekskul_id', $ekskul->id)
                ->where('tahun_ajaran_id', $tahunId)
                ->where('semester', $semester)
                ->where('siswa_id', $data['siswa_id'])
                ->delete();

            return back()->with('status', __('Peserta dihapus dari penilaian ekskul.'));
        }

        $validated = $request->validate([
            'nilai' => ['sometimes', 'array'],
            'nilai.*' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'catatan' => ['sometimes', 'array'],
            'catatan.*' => ['nullable', 'string'],
        ]);

        $nilaiPayload = $validated['nilai'] ?? [];
        $catatanPayload = $validated['catatan'] ?? [];
        // Hanya terima nilai/catatan untuk siswa yang sudah menjadi peserta ekskul ini
        $peserta = $this->barisPeserta($ekskul, $guru, (int) $tahunId, (string) $semester);

        $siswaIds = array_values(array_filter(
            array_unique(array_merge(array_keys($nilaiPayload), array_keys($catatanPayload))),
            fn ($siswaId) => $peserta->has((int) $siswaId)
        ));

        // Siswa dari kelas yang rapornya sudah dikunci dilewati (ekskul lintas kelas)
        $terkunci = $kunciRapor->siswaTerkunci($siswaIds, (int) $tahunId, (string) $semester);
        $peserta = $peserta->filter(
            fn (EkskulPenilaian $baris, int $siswaId): bool => in_array($siswaId, array_map('intval', $siswaIds), true)
                && ! $terkunci->contains($siswaId)
        );

        DB::transaction(function () use ($peserta, $nilaiPayload, $catatanPayload) {
            foreach ($peserta as $siswaId => $record) {
                if (array_key_exists($siswaId, $nilaiPayload)) {
                    $record->nilai = $nilaiPayload[$siswaId] !== null ? (float) $nilaiPayload[$siswaId] : null;
                }

                if (array_key_exists($siswaId, $catatanPayload)) {
                    $record->catatan = $catatanPayload[$siswaId] !== '' ? $catatanPayload[$siswaId] : null;
                }

                $record->save();
            }
        });

        return back()->with('status', __('Penilaian ekskul disimpan.').$this->pesanDilewati($terkunci->count()));
    }

    /**
     * Keterangan tambahan bila ada siswa yang dilewati karena rapor kelasnya terkunci.
     */
    private function pesanDilewati(int $jumlah): string
    {
        return $jumlah > 0
            ? ' '.__(':jumlah siswa dilewati karena rapor kelasnya sudah dikunci.', ['jumlah' => $jumlah])
            : '';
    }

    /**
     * Baris nilai peserta sebuah ekskul, satu per siswa (siswa_id => baris).
     *
     * Baris tidak lagi dikunci dengan pembina. Bila data lama masih punya dua
     * baris untuk siswa yang sama (sisa pergantian pembina), pilih milik
     * pembina saat ini, lalu yang berisi nilai/catatan, lalu yang terbaru.
     *
     * @return \Illuminate\Support\Collection<int, EkskulPenilaian>
     */
    private function barisPeserta(Ekskul $ekskul, Guru $guru, ?int $tahunId, ?string $semester): \Illuminate\Support\Collection
    {
        return EkskulPenilaian::where('ekskul_id', $ekskul->id)
            ->when($tahunId, fn ($q) => $q->where('tahun_ajaran_id', $tahunId))
            ->when($semester, fn ($q) => $q->where('semester', $semester))
            ->get()
            ->sortByDesc(fn (EkskulPenilaian $e): array => [
                (int) ((int) $e->guru_id === (int) $guru->id),
                (int) ($e->nilai !== null) + (int) (trim((string) $e->catatan) !== ''),
                $e->updated_at?->getTimestamp() ?? 0,
                (int) $e->id,
            ])
            ->unique('siswa_id')
            ->keyBy('siswa_id');
    }
}
