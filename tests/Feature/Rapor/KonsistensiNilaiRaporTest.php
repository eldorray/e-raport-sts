<?php

declare(strict_types=1);

use App\Models\Ekskul;
use App\Models\EkskulPenilaian;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\MataPelajaran;
use App\Models\Mengajar;
use App\Models\Penilaian;
use App\Models\SchoolProfile;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;

beforeEach(function () {
    SchoolProfile::create([
        'name' => 'MI Uji',
        'nsm' => '111236710001',
        'npsn' => '60700001',
        'email' => 'mi@example.test',
        'address' => 'Jl. Uji',
        'city' => 'Tangerang',
        'headmaster' => 'Kepala Madrasah',
    ]);
    $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    $this->tahun = TahunAjaran::create([
        'nama' => '2026/2027',
        'tahun_mulai' => 2026,
        'tahun_selesai' => 2027,
        'semester' => 'Ganjil',
        'is_active' => true,
    ]);
    $this->kelas = Kelas::create(['nama' => '2A', 'tingkat' => '2', 'tahun_ajaran_id' => $this->tahun->id]);
    $this->siswa = Siswa::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'kelas_id' => $this->kelas->id,
        'nis' => '2001',
        'nama' => 'Siswa Uji',
        'jenis_kelamin' => 'L',
        'is_active' => true,
    ]);
    $this->mapel = MataPelajaran::create([
        'kode' => 'MTK', 'nama_mapel' => 'Matematika', 'kelompok' => 'Umum', 'urutan' => '1',
    ]);

    $this->guruLama = Guru::factory()->create(['nama' => 'Guru Lama', 'is_active' => true]);
    $this->guruBaru = Guru::factory()->create(['nama' => 'Guru Baru', 'is_active' => true]);
    $this->userGuruLama = User::findOrFail($this->guruLama->user_id);
    $this->userGuruBaru = User::findOrFail($this->guruBaru->user_id);
    $this->userGuruLama->update(['bobot_sumatif' => 50, 'bobot_sts' => 50]);
    $this->userGuruBaru->update(['bobot_sumatif' => 50, 'bobot_sts' => 50]);

    $this->mengajar = Mengajar::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'semester' => 'Ganjil',
        'kelas_id' => $this->kelas->id,
        'mata_pelajaran_id' => $this->mapel->id,
        'guru_id' => $this->guruLama->id,
    ]);

    $this->sesi = [
        'selected_tahun_ajaran_id' => $this->tahun->id,
        'selected_semester' => 'Ganjil',
    ];

    $this->nilaiRapor = function (): ?float {
        $response = $this->actingAs($this->admin)->get(route('rapor.print', [
            'siswa' => $this->siswa->id,
            'tahun_ajaran_id' => $this->tahun->id,
            'semester' => 'Ganjil',
        ]))->assertOk();

        return $response->viewData('nilai')[0]['rapor'] ?? null;
    };

    $this->nilaiLedger = function (): ?int {
        $response = $this->actingAs($this->admin)->get(route('rapor.ledger', [
            'kelas' => $this->kelas,
            'tahun_ajaran_id' => $this->tahun->id,
            'semester' => 'Ganjil',
        ]))->assertOk();

        return $response->viewData('nilai')[0]['mapels'][$this->mapel->id] ?? null;
    };

    $this->simpanSebagai = function (User $user, array $nilai) {
        return $this->actingAs($user)
            ->withSession($this->sesi)
            ->post(route('guru.penilaian.store', $this->mengajar), $nilai);
    };
});

it('memakai bobot yang tersimpan di jadwal, bukan bobot terkini akun guru', function () {
    $this->userGuruLama->update(['bobot_sumatif' => 60, 'bobot_sts' => 40]);

    ($this->simpanSebagai)($this->userGuruLama, [
        'nilai_sumatif' => [$this->siswa->id => 90],
        'nilai_sts' => [$this->siswa->id => 70],
    ])->assertSessionHasNoErrors();

    // 90*0.6 + 70*0.4 = 82
    expect(($this->nilaiRapor)())->toBe(82.0)
        ->and(($this->nilaiLedger)())->toBe(82);

    // Semester berikutnya guru mengganti bobot di akunnya: rapor lama tetap
    $this->userGuruLama->update(['bobot_sumatif' => 30, 'bobot_sts' => 70]);

    expect(($this->nilaiRapor)())->toBe(82.0)
        ->and(($this->nilaiLedger)())->toBe(82);

    // Guru pengampu diganti: rapor tetap memakai bobot saat nilai disimpan
    $this->actingAs($this->admin)->put(route('mengajar.update', $this->mengajar), [
        'kelas_id' => $this->kelas->id,
        'mata_pelajaran_id' => $this->mapel->id,
        'guru_id' => $this->guruBaru->id,
    ])->assertSessionHasNoErrors();
    $this->userGuruBaru->update(['bobot_sumatif' => 80, 'bobot_sts' => 20]);

    expect(($this->nilaiRapor)())->toBe(82.0)
        ->and(($this->nilaiLedger)())->toBe(82);
});

it('memindahkan baris nilai ke guru baru saat guru pengampu diganti', function () {
    ($this->simpanSebagai)($this->userGuruLama, [
        'nilai_sumatif' => [$this->siswa->id => 80],
        'nilai_sts' => [$this->siswa->id => null],
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->admin)->put(route('mengajar.update', $this->mengajar), [
        'kelas_id' => $this->kelas->id,
        'mata_pelajaran_id' => $this->mapel->id,
        'guru_id' => $this->guruBaru->id,
    ])->assertSessionHasNoErrors();

    $baris = Penilaian::where('mengajar_id', $this->mengajar->id)->get();
    expect($baris)->toHaveCount(1)
        ->and($baris[0]->guru_id)->toBe($this->guruBaru->id);

    // Guru baru melengkapi nilai di baris yang sama, bukan baris kedua
    ($this->simpanSebagai)($this->userGuruBaru->fresh(), [
        'nilai_sumatif' => [$this->siswa->id => 80],
        'nilai_sts' => [$this->siswa->id => 90],
    ])->assertSessionHasNoErrors();

    $this->assertDatabaseCount('penilaians', 1);
    expect(($this->nilaiRapor)())->toBe(85.0)
        ->and(($this->nilaiLedger)())->toBe(85);
});

it('memindahkan baris nilai juga saat guru diganti lewat simpan jadwal massal', function () {
    ($this->simpanSebagai)($this->userGuruLama, [
        'nilai_sumatif' => [$this->siswa->id => 80],
        'nilai_sts' => [$this->siswa->id => 70],
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->admin)->withSession($this->sesi)->post(route('mengajar.store'), [
        'kelas_id' => $this->kelas->id,
        'items' => [['mata_pelajaran_id' => $this->mapel->id, 'guru_id' => $this->guruBaru->id]],
    ])->assertSessionHasNoErrors();

    expect(Penilaian::where('mengajar_id', $this->mengajar->id)->pluck('guru_id')->all())
        ->toBe([$this->guruBaru->id]);
});

it('ledger dan rapor memilih baris yang sama bila data lama masih ganda', function () {
    // Sisa pergantian guru sebelum perbaikan: guru baru baru mengisi sebagian
    foreach ([[$this->guruLama, 80, 90, 2], [$this->guruBaru, 100, null, 1]] as [$guru, $sumatif, $sts, $hariLalu]) {
        Penilaian::create([
            'tahun_ajaran_id' => $this->tahun->id,
            'semester' => 'Ganjil',
            'kelas_id' => $this->kelas->id,
            'siswa_id' => $this->siswa->id,
            'mata_pelajaran_id' => $this->mapel->id,
            'guru_id' => $guru->id,
            'mengajar_id' => $this->mengajar->id,
            'nilai_sumatif' => $sumatif,
            'nilai_sts' => $sts,
            'updated_at' => now()->subDays($hariLalu),
        ]);
    }

    expect(($this->nilaiRapor)())->toBe(85.0)
        ->and(($this->nilaiLedger)())->toBe(85);

    // Guru diganti lagi ke guru baru: baris yang bentrok tidak ditimpa atau dihapus
    $this->mengajar->update(['guru_id' => $this->guruBaru->id]);
    $this->assertDatabaseCount('penilaians', 2);
});

it('menolak memindah kelas atau mapel jadwal yang sudah punya nilai', function (string $kolom) {
    ($this->simpanSebagai)($this->userGuruLama, [
        'nilai_sumatif' => [$this->siswa->id => 80],
        'nilai_sts' => [$this->siswa->id => 70],
    ])->assertSessionHasNoErrors();

    $kelasLain = Kelas::create(['nama' => '2B', 'tingkat' => '2', 'tahun_ajaran_id' => $this->tahun->id]);
    $mapelLain = MataPelajaran::create(['kode' => 'IPA', 'nama_mapel' => 'IPA', 'kelompok' => 'Umum', 'urutan' => '2']);

    $data = [
        'kelas_id' => $kolom === 'kelas' ? $kelasLain->id : $this->kelas->id,
        'mata_pelajaran_id' => $kolom === 'mapel' ? $mapelLain->id : $this->mapel->id,
        'guru_id' => $this->guruLama->id,
    ];

    $this->actingAs($this->admin)->put(route('mengajar.update', $this->mengajar), $data)
        ->assertSessionHasErrors('mengajar');

    $this->mengajar->refresh();
    expect($this->mengajar->kelas_id)->toBe($this->kelas->id)
        ->and($this->mengajar->mata_pelajaran_id)->toBe($this->mapel->id);
})->with(['kelas', 'mapel']);

it('tetap mengizinkan memindah kelas atau mapel jadwal yang belum punya nilai', function () {
    $mapelLain = MataPelajaran::create(['kode' => 'IPA', 'nama_mapel' => 'IPA', 'kelompok' => 'Umum', 'urutan' => '2']);

    $this->actingAs($this->admin)->put(route('mengajar.update', $this->mengajar), [
        'kelas_id' => $this->kelas->id,
        'mata_pelajaran_id' => $mapelLain->id,
        'guru_id' => $this->guruLama->id,
    ])->assertSessionHasNoErrors();

    expect($this->mengajar->fresh()->mata_pelajaran_id)->toBe($mapelLain->id);
});

it('pembina ekskul baru melanjutkan peserta lama dan rapor mencetak ekskul sekali', function () {
    $ekskul = Ekskul::create(['nama' => 'Pramuka', 'guru_id' => $this->guruLama->id]);
    EkskulPenilaian::create([
        'ekskul_id' => $ekskul->id,
        'guru_id' => $this->guruLama->id,
        'siswa_id' => $this->siswa->id,
        'tahun_ajaran_id' => $this->tahun->id,
        'semester' => 'Ganjil',
        'nilai' => 85,
    ]);

    $ekskul->update(['guru_id' => $this->guruBaru->id]);
    $userBaru = $this->userGuruBaru->fresh();

    $this->actingAs($userBaru)->withSession($this->sesi)
        ->get(route('guru.ekskul.show', $ekskul))
        ->assertOk()
        ->assertSee('Siswa Uji');

    // Menambah siswa yang sudah jadi peserta tidak membuat baris kedua
    $this->actingAs($userBaru)->withSession($this->sesi)
        ->post(route('guru.ekskul.store', $ekskul), ['action' => 'add', 'siswa_ids' => [$this->siswa->id]])
        ->assertSessionHasNoErrors();
    $this->assertDatabaseCount('ekskul_penilaians', 1);

    $this->actingAs($userBaru)->withSession($this->sesi)
        ->post(route('guru.ekskul.store', $ekskul), ['nilai' => [$this->siswa->id => 90]])
        ->assertSessionHasNoErrors();

    $this->assertDatabaseCount('ekskul_penilaians', 1);
    expect((float) EkskulPenilaian::first()->nilai)->toBe(90.0);
});

it('mencetak ekskul sekali walau data lama punya baris ganda dari dua pembina', function () {
    $ekskul = Ekskul::create(['nama' => 'Pramuka', 'guru_id' => $this->guruBaru->id]);
    foreach ([[$this->guruLama, 85], [$this->guruBaru, null]] as [$guru, $nilai]) {
        EkskulPenilaian::create([
            'ekskul_id' => $ekskul->id,
            'guru_id' => $guru->id,
            'siswa_id' => $this->siswa->id,
            'tahun_ajaran_id' => $this->tahun->id,
            'semester' => 'Ganjil',
            'nilai' => $nilai,
        ]);
    }

    $response = $this->actingAs($this->admin)->get(route('rapor.print', [
        'siswa' => $this->siswa->id,
        'tahun_ajaran_id' => $this->tahun->id,
        'semester' => 'Ganjil',
    ]))->assertOk();

    expect($response->viewData('ekskul'))->toHaveCount(1)
        ->and((float) $response->viewData('ekskul')[0]->nilai)->toBe(85.0);

    $kelas = $this->actingAs($this->admin)->get(route('rapor.print-kelas', $this->kelas))->assertOk();
    expect($kelas->viewData('lembars')[0]['ekskul'])->toHaveCount(1);
});
