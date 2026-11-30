<?php

declare(strict_types=1);

use App\Models\Guru;
use App\Models\Kelas;
use App\Models\MataPelajaran;
use App\Models\Mengajar;
use App\Models\Penilaian;
use App\Models\RaporMetadata;
use App\Models\SchoolProfile;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;

beforeEach(function () {
    $this->tahun = TahunAjaran::create([
        'nama' => '2025/2026',
        'tahun_mulai' => 2025,
        'tahun_selesai' => 2026,
        'semester' => 'Genap',
        'is_active' => true,
    ]);

    SchoolProfile::create([
        'name' => 'MI Nurul Jihad',
        'nsm' => '111236710001',
        'npsn' => '60700001',
        'email' => 'mi@example.test',
        'address' => 'Jl. Contoh No. 1',
        'city' => 'Tangerang',
        'headmaster' => 'IDA ROSIDA, S.Pd',
    ]);

    $this->userWali = User::factory()->create(['role' => 'guru', 'is_active' => true]);
    $this->wali = Guru::create([
        'user_id' => $this->userWali->id,
        'nama' => 'SATIYAH, S.Pd',
        'nip' => '198001012005011002',
        'jenis_kelamin' => 'P',
        'is_active' => true,
    ]);

    $userGuruLain = User::factory()->create(['role' => 'guru', 'is_active' => true]);
    $this->guruLain = Guru::create([
        'user_id' => $userGuruLain->id,
        'nama' => 'Guru Lain',
        'nip' => '198001012005011009',
        'jenis_kelamin' => 'L',
        'is_active' => true,
    ]);
    $this->userGuruLain = $userGuruLain;

    $this->kelas = Kelas::create(['nama' => '6A', 'tingkat' => '6', 'tahun_ajaran_id' => $this->tahun->id, 'guru_id' => $this->wali->id]);

    $this->ahmad = Siswa::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'kelas_id' => $this->kelas->id,
        'nis' => '0012',
        'nisn' => '0081234567',
        'nama' => 'Ahmad Fauzi',
        'jenis_kelamin' => 'L',
        'is_active' => true,
    ]);
    $this->budi = Siswa::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'kelas_id' => $this->kelas->id,
        'nis' => '0013',
        'nama' => 'Budi Santoso',
        'jenis_kelamin' => 'L',
        'is_active' => true,
    ]);
    Siswa::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'kelas_id' => $this->kelas->id,
        'nis' => '0099',
        'nama' => 'Dodi Sudah Pindah',
        'jenis_kelamin' => 'L',
        'is_active' => false,
    ]);

    $this->mapel = MataPelajaran::create(['kode' => 'MTK', 'nama_mapel' => 'Matematika', 'kelompok' => 'A', 'urutan' => '1']);
    $mengajar = Mengajar::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'semester' => 'Genap',
        'kelas_id' => $this->kelas->id,
        'mata_pelajaran_id' => $this->mapel->id,
        'guru_id' => $this->wali->id,
    ]);

    foreach ([[$this->ahmad, 80, 90], [$this->budi, 70, 70]] as [$siswa, $sumatif, $sts]) {
        Penilaian::create([
            'tahun_ajaran_id' => $this->tahun->id,
            'semester' => 'Genap',
            'kelas_id' => $this->kelas->id,
            'siswa_id' => $siswa->id,
            'mata_pelajaran_id' => $this->mapel->id,
            'guru_id' => $this->wali->id,
            'mengajar_id' => $mengajar->id,
            'nilai_sumatif' => $sumatif,
            'nilai_sts' => $sts,
        ]);
    }

    $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    $this->sesi = ['selected_tahun_ajaran_id' => $this->tahun->id, 'selected_semester' => 'Genap'];
});

describe('ekspor ledger ke Excel', function () {
    it('mengunduh xlsx berisi nilai, total, dan peringkat yang sama dengan halaman ledger', function () {
        $response = $this->actingAs($this->admin)
            ->withSession($this->sesi)
            ->get(route('rapor.ledger.excel', $this->kelas))
            ->assertOk()
            ->assertDownload('Ledger 6A - 2025-2026 Genap.xlsx');

        $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        expect($sheet->getTitle())->toBe('Ledger 6A')
            ->and($sheet->getCell('A1')->getValue())->toBe('LEGER NILAI KELAS')
            ->and($sheet->getCell('A2')->getValue())->toBe('MI Nurul Jihad')
            ->and($sheet->getCell('B3')->getValue())->toBe('6A')
            ->and($sheet->rangeToArray('A7:H7')[0])->toBe(['No', 'NIS', 'NISN', 'Nama', 'MTK', 'Total', 'Rata-rata', 'Peringkat']);

        // Ahmad: (80 + 90) / 2 = 85, peringkat 1; NIS/NISN tetap teks dengan nol di depan
        expect($sheet->getCell('B8')->getValue())->toBe('0012')
            ->and($sheet->getCell('C8')->getValue())->toBe('0081234567')
            ->and($sheet->getCell('D8')->getValue())->toBe('Ahmad Fauzi')
            ->and((int) $sheet->getCell('E8')->getValue())->toBe(85)
            ->and((int) $sheet->getCell('H8')->getValue())->toBe(1)
            ->and($sheet->getCell('D9')->getValue())->toBe('Budi Santoso')
            ->and((int) $sheet->getCell('E9')->getValue())->toBe(70)
            ->and((int) $sheet->getCell('H9')->getValue())->toBe(2);
    });

    it('menampilkan tombol unduh Excel di halaman ledger', function () {
        $this->actingAs($this->admin)
            ->withSession($this->sesi)
            ->get(route('rapor.ledger', $this->kelas))
            ->assertOk()
            ->assertSee(route('rapor.ledger.excel', ['kelas' => $this->kelas->id, 'tahun_ajaran_id' => $this->tahun->id, 'semester' => 'Genap']));
    });

    it('mengizinkan wali kelas dan menolak guru yang bukan walinya', function () {
        $this->actingAs($this->userWali)
            ->withSession($this->sesi)
            ->get(route('rapor.ledger.excel', $this->kelas))
            ->assertOk();

        $this->actingAs($this->userGuruLain)
            ->withSession($this->sesi)
            ->get(route('rapor.ledger.excel', $this->kelas))
            ->assertForbidden();
    });

    it('meminta tahun ajaran dan semester dipilih', function () {
        $this->actingAs($this->admin)
            ->get(route('rapor.ledger.excel', $this->kelas))
            ->assertStatus(422);
    });
});

describe('unduh PDF rapor satu kelas', function () {
    it('mengunduh ZIP berisi satu PDF per siswa aktif, urut nama', function () {
        $response = $this->actingAs($this->admin)
            ->withSession($this->sesi)
            ->get(route('rapor.print-kelas.pdf', $this->kelas))
            ->assertOk()
            ->assertDownload('Rapor 6A - 2025-2026 Genap.zip');

        $zip = new ZipArchive;
        expect($zip->open($response->getFile()->getPathname()))->toBeTrue();

        $nama = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nama[] = $zip->getNameIndex($i);
            expect(substr((string) $zip->getFromIndex($i), 0, 5))->toBe('%PDF-');
        }
        $zip->close();

        expect($nama)->toBe(['01 - Ahmad Fauzi.pdf', '02 - Budi Santoso.pdf']);
    });

    it('tidak membuat RaporMetadata saat mengunduh', function () {
        $this->actingAs($this->admin)
            ->withSession($this->sesi)
            ->get(route('rapor.print-kelas.pdf', $this->kelas))
            ->assertOk();

        expect(RaporMetadata::count())->toBe(0);
    });

    it('menolak guru yang bukan wali kelas', function () {
        $this->actingAs($this->userGuruLain)
            ->withSession($this->sesi)
            ->get(route('rapor.print-kelas.pdf', $this->kelas))
            ->assertForbidden();
    });

    it('kembali dengan pesan bila kelas belum punya siswa aktif', function () {
        $kelasKosong = Kelas::create(['nama' => '6C', 'tingkat' => '6', 'tahun_ajaran_id' => $this->tahun->id, 'guru_id' => $this->wali->id]);

        $this->actingAs($this->admin)
            ->withSession($this->sesi)
            ->from(route('rapor.index'))
            ->get(route('rapor.print-kelas.pdf', $kelasKosong))
            ->assertRedirect(route('rapor.index'))
            ->assertSessionHas('error');
    });

    it('menampilkan tombol unduh ZIP di halaman cetak satu kelas', function () {
        $this->actingAs($this->admin)
            ->withSession($this->sesi)
            ->get(route('rapor.print-kelas', $this->kelas))
            ->assertOk()
            ->assertSee(route('rapor.print-kelas.pdf', $this->kelas), false);
    });
});
