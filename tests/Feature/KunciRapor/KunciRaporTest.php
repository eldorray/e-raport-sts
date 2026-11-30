<?php

declare(strict_types=1);

use App\Models\Ekskul;
use App\Models\EkskulPenilaian;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\KunciRapor;
use App\Models\MataPelajaran;
use App\Models\Mengajar;
use App\Models\Penilaian;
use App\Models\RaporMetadata;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use App\Services\KunciRaporService;

beforeEach(function () {
    $this->tahun = TahunAjaran::create([
        'nama' => '2025/2026',
        'tahun_mulai' => 2025,
        'tahun_selesai' => 2026,
        'semester' => 'Ganjil',
        'is_active' => true,
    ]);

    $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

    $this->wali = Guru::factory()->create(['nama' => 'Wali 4A', 'is_active' => true]);
    $this->userWali = User::findOrFail($this->wali->user_id);

    $this->guruMapel = Guru::factory()->create(['nama' => 'Guru Mapel', 'is_active' => true]);
    $this->userGuruMapel = User::findOrFail($this->guruMapel->user_id);

    $this->kelas = Kelas::create([
        'nama' => '4A',
        'tingkat' => '4',
        'tahun_ajaran_id' => $this->tahun->id,
        'guru_id' => $this->wali->id,
    ]);

    $this->kelasLain = Kelas::create([
        'nama' => '4B',
        'tingkat' => '4',
        'tahun_ajaran_id' => $this->tahun->id,
    ]);

    $mapel = MataPelajaran::create(['nama_mapel' => 'Matematika', 'kode' => 'MTK']);

    $this->mengajar = Mengajar::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'semester' => 'Ganjil',
        'kelas_id' => $this->kelas->id,
        'mata_pelajaran_id' => $mapel->id,
        'guru_id' => $this->guruMapel->id,
        'jtm' => 4,
    ]);

    $this->siswa = Siswa::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'kelas_id' => $this->kelas->id,
        'nis' => '3001',
        'nama' => 'Siswa 4A',
        'jenis_kelamin' => 'L',
        'is_active' => true,
    ]);

    $this->siswaLain = Siswa::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'kelas_id' => $this->kelasLain->id,
        'nis' => '3002',
        'nama' => 'Siswa 4B',
        'jenis_kelamin' => 'P',
        'is_active' => true,
    ]);

    $this->sesi = [
        'selected_tahun_ajaran_id' => $this->tahun->id,
        'selected_semester' => 'Ganjil',
    ];

    $this->kunciKelas = fn () => app(KunciRaporService::class)
        ->kunciKelas($this->kelas, $this->tahun->id, 'Ganjil', $this->admin);
});

it('wali kelas dapat mengunci rapor kelasnya sendiri', function () {
    $this->actingAs($this->userWali)
        ->withSession($this->sesi)
        ->post(route('rapor.kunci.store', $this->kelas))
        ->assertRedirect()
        ->assertSessionHas('status');

    $kunci = KunciRapor::firstOrFail();
    expect($kunci->kelas_id)->toBe($this->kelas->id)
        ->and($kunci->tahun_ajaran_id)->toBe($this->tahun->id)
        ->and($kunci->semester)->toBe('Ganjil')
        ->and($kunci->dikunci_oleh)->toBe($this->userWali->id);
});

it('guru yang bukan wali kelas tidak dapat mengunci rapor', function () {
    $this->actingAs($this->userGuruMapel)
        ->withSession($this->sesi)
        ->post(route('rapor.kunci.store', $this->kelas))
        ->assertForbidden();

    expect(KunciRapor::count())->toBe(0);
});

it('hanya admin yang dapat membuka kunci rapor', function () {
    ($this->kunciKelas)();

    $this->actingAs($this->userWali)
        ->withSession($this->sesi)
        ->delete(route('rapor.kunci.destroy', $this->kelas))
        ->assertForbidden();

    expect(KunciRapor::count())->toBe(1);

    $this->actingAs($this->admin)
        ->withSession($this->sesi)
        ->delete(route('rapor.kunci.destroy', $this->kelas))
        ->assertRedirect()
        ->assertSessionHas('status');

    expect(KunciRapor::count())->toBe(0);
});

it('menolak kunci untuk kelas dari tahun ajaran lain', function () {
    $tahunLain = TahunAjaran::create([
        'nama' => '2024/2025',
        'tahun_mulai' => 2024,
        'tahun_selesai' => 2025,
        'semester' => 'Genap',
        'is_active' => false,
    ]);

    $this->actingAs($this->admin)
        ->withSession(['selected_tahun_ajaran_id' => $tahunLain->id, 'selected_semester' => 'Genap'])
        ->post(route('rapor.kunci.store', $this->kelas))
        ->assertStatus(422);

    expect(KunciRapor::count())->toBe(0);
});

it('guru tidak dapat menyimpan atau mereset nilai di kelas yang terkunci', function () {
    Penilaian::create([
        'tahun_ajaran_id' => $this->tahun->id,
        'semester' => 'Ganjil',
        'kelas_id' => $this->kelas->id,
        'siswa_id' => $this->siswa->id,
        'mata_pelajaran_id' => $this->mengajar->mata_pelajaran_id,
        'guru_id' => $this->guruMapel->id,
        'mengajar_id' => $this->mengajar->id,
        'nilai_sumatif' => 70,
        'nilai_sts' => 70,
    ]);

    ($this->kunciKelas)();

    $this->actingAs($this->userGuruMapel)
        ->withSession($this->sesi)
        ->post(route('guru.penilaian.store', $this->mengajar), [
            'nilai_sumatif' => [$this->siswa->id => 95],
            'nilai_sts' => [$this->siswa->id => 95],
        ])
        ->assertSessionHasErrors('kunci_rapor');

    $this->actingAs($this->userGuruMapel)
        ->withSession($this->sesi)
        ->delete(route('guru.penilaian.reset', $this->mengajar))
        ->assertSessionHasErrors('kunci_rapor');

    $this->assertDatabaseHas('penilaians', [
        'siswa_id' => $this->siswa->id,
        'nilai_sumatif' => 70,
        'nilai_sts' => 70,
    ]);
});

it('guru kembali bisa menyimpan nilai setelah kunci dibuka', function () {
    ($this->kunciKelas)();
    app(KunciRaporService::class)->bukaKunci($this->kelas, $this->tahun->id, 'Ganjil');

    $this->actingAs($this->userGuruMapel)
        ->withSession($this->sesi)
        ->post(route('guru.penilaian.store', $this->mengajar), [
            'nilai_sumatif' => [$this->siswa->id => 88],
            'nilai_sts' => [$this->siswa->id => 90],
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Nilai disimpan.');
});

it('form nilai guru menampilkan status terkunci dan menonaktifkan isian', function () {
    ($this->kunciKelas)();

    $this->actingAs($this->userGuruMapel)
        ->withSession($this->sesi)
        ->get(route('guru.penilaian.show', $this->mengajar))
        ->assertOk()
        ->assertSee('Rapor kelas ini sudah dikunci (final).')
        ->assertViewHas('canEdit', false);
});

it('admin tidak dapat mengoreksi nilai di kelas yang terkunci', function () {
    ($this->kunciKelas)();

    $this->actingAs($this->admin)
        ->post(route('koreksi-nilai.store', $this->mengajar), [
            'nilai_sumatif' => [$this->siswa->id => 60],
            'nilai_sts' => [$this->siswa->id => 60],
        ])
        ->assertSessionHasErrors('kunci_rapor');

    expect(Penilaian::count())->toBe(0);

    $this->actingAs($this->admin)
        ->get(route('koreksi-nilai.show', $this->mengajar))
        ->assertOk()
        ->assertViewHas('bisaSimpan', false);
});

it('wali kelas tidak dapat mengubah absen, prestasi, dan catatan saat terkunci', function () {
    ($this->kunciKelas)();

    $this->actingAs($this->userWali)
        ->withSession($this->sesi)
        ->post(route('rapor.absen.store'), [
            'kelas_id' => $this->kelas->id,
            'absen' => [$this->siswa->id => ['sakit' => 3, 'izin' => 0, 'alpa' => 0]],
        ])
        ->assertSessionHasErrors('kunci_rapor');

    $this->actingAs($this->userWali)
        ->withSession($this->sesi)
        ->post(route('rapor.catatan.store'), [
            'kelas_id' => $this->kelas->id,
            'catatan' => [$this->siswa->id => 'Catatan baru'],
        ])
        ->assertSessionHasErrors('kunci_rapor');

    expect(RaporMetadata::count())->toBe(0);

    $this->actingAs($this->userWali)
        ->withSession($this->sesi)
        ->get(route('rapor.absen', ['kelas_id' => $this->kelas->id]))
        ->assertOk()
        ->assertViewHas('canEdit', false)
        ->assertSee('Rapor kelas ini sudah dikunci (final).');
});

it('kunci hanya berlaku untuk semester yang dikunci', function () {
    ($this->kunciKelas)();

    $layanan = app(KunciRaporService::class);

    expect($layanan->terkunci($this->kelas->id, $this->tahun->id, 'Ganjil'))->toBeTrue()
        ->and($layanan->terkunci($this->kelas->id, $this->tahun->id, 'Genap'))->toBeFalse()
        ->and($layanan->terkunci($this->kelasLain->id, $this->tahun->id, 'Ganjil'))->toBeFalse();
});

it('nilai ekskul siswa dari kelas terkunci dilewati, kelas lain tetap tersimpan', function () {
    $pembina = Guru::factory()->create(['nama' => 'Pembina Pramuka', 'is_active' => true]);
    $ekskul = Ekskul::create(['nama' => 'Pramuka', 'guru_id' => $pembina->id]);

    foreach ([$this->siswa, $this->siswaLain] as $siswa) {
        EkskulPenilaian::create([
            'ekskul_id' => $ekskul->id,
            'guru_id' => $pembina->id,
            'siswa_id' => $siswa->id,
            'tahun_ajaran_id' => $this->tahun->id,
            'semester' => 'Ganjil',
        ]);
    }

    ($this->kunciKelas)();

    $this->actingAs(User::findOrFail($pembina->user_id))
        ->withSession($this->sesi)
        ->post(route('guru.ekskul.store', $ekskul), [
            'nilai' => [$this->siswa->id => 90, $this->siswaLain->id => 85],
        ])
        ->assertSessionHas('status', 'Penilaian ekskul disimpan. 1 siswa dilewati karena rapor kelasnya sudah dikunci.');

    expect(EkskulPenilaian::where('siswa_id', $this->siswa->id)->value('nilai'))->toBeNull()
        ->and((float) EkskulPenilaian::where('siswa_id', $this->siswaLain->id)->value('nilai'))->toBe(85.0);

    $this->actingAs(User::findOrFail($pembina->user_id))
        ->withSession($this->sesi)
        ->post(route('guru.ekskul.store', $ekskul), [
            'action' => 'remove',
            'siswa_id' => $this->siswa->id,
        ])
        ->assertSessionHasErrors('kunci_rapor');

    expect(EkskulPenilaian::where('siswa_id', $this->siswa->id)->exists())->toBeTrue();
});

it('halaman cetak rapor menampilkan tombol kunci untuk wali dan buka kunci untuk admin', function () {
    $this->actingAs($this->userWali)
        ->withSession($this->sesi)
        ->get(route('rapor.index', ['kelas_id' => $this->kelas->id]))
        ->assertOk()
        ->assertSee('Kunci rapor (final)');

    ($this->kunciKelas)();

    $this->actingAs($this->userWali)
        ->withSession($this->sesi)
        ->get(route('rapor.index', ['kelas_id' => $this->kelas->id]))
        ->assertOk()
        ->assertDontSee('Buka kunci rapor')
        ->assertSee('Rapor kelas ini sudah dikunci (final).');

    $this->actingAs($this->admin)
        ->withSession($this->sesi)
        ->get(route('rapor.index', ['kelas_id' => $this->kelas->id]))
        ->assertOk()
        ->assertSee('Buka kunci rapor');
});

it('penilaian tahfidz siswa di kelas terkunci tidak bisa disimpan atau direset', function () {
    ($this->kunciKelas)();

    $this->actingAs($this->admin)
        ->withSession($this->sesi)
        ->post(route('tahfidz.store', $this->siswa), ['pembimbing_id' => $this->wali->id])
        ->assertSessionHasErrors('kunci_rapor');

    $this->actingAs($this->admin)
        ->withSession($this->sesi)
        ->delete(route('tahfidz.reset', $this->siswa))
        ->assertSessionHasErrors('kunci_rapor');

    $this->actingAs($this->admin)
        ->withSession($this->sesi)
        ->get(route('tahfidz.show', $this->siswa))
        ->assertOk()
        ->assertViewHas('canEdit', false);
});

it('form nilai di aplikasi guru dan daftar koreksi admin menandai kelas terkunci', function () {
    ($this->kunciKelas)();

    $this->actingAs($this->userGuruMapel)
        ->withSession($this->sesi)
        ->get(route('guru.pwa.nilai.form', $this->mengajar))
        ->assertOk()
        ->assertViewHas('canEdit', false)
        ->assertSee('Rapor kelas ini sudah dikunci (final).');

    $this->actingAs($this->admin)
        ->withSession($this->sesi)
        ->get(route('koreksi-nilai.index'))
        ->assertOk()
        ->assertViewHas('kelasTerkunci', fn ($ids) => $ids->contains($this->kelas->id) && ! $ids->contains($this->kelasLain->id));
});
