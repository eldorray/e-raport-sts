<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Model untuk entitas Penilaian.
 *
 * Merepresentasikan data penilaian siswa per mata pelajaran dalam sistem rapor.
 * Menyimpan nilai sumatif, STS, dan materi/TP yang dinilai.
 *
 * @property int $id
 * @property int $tahun_ajaran_id
 * @property string $semester
 * @property int $kelas_id
 * @property int $siswa_id
 * @property int $mata_pelajaran_id
 * @property int $guru_id
 * @property int $mengajar_id
 * @property string|null $materi_tp
 * @property float|null $nilai_sumatif
 * @property float|null $nilai_sts
 * @property int|null $dikoreksi_oleh
 * @property \Carbon\Carbon|null $dikoreksi_pada
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property-read TahunAjaran $tahunAjaran
 * @property-read Kelas $kelas
 * @property-read Siswa $siswa
 * @property-read MataPelajaran|null $mataPelajaran
 * @property-read Guru|null $guru
 * @property-read Mengajar|null $mengajar
 * @property-read User|null $pengoreksi
 */
class Penilaian extends Model
{
    /** @use HasFactory<\Illuminate\Database\Eloquent\Factories\Factory<static>> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tahun_ajaran_id',
        'semester',
        'kelas_id',
        'siswa_id',
        'mata_pelajaran_id',
        'guru_id',
        'mengajar_id',
        'materi_tp',
        'nilai_sumatif',
        'nilai_sts',
        'dikoreksi_oleh',
        'dikoreksi_pada',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'nilai_sumatif' => 'float',
        'nilai_sts' => 'float',
        'dikoreksi_oleh' => 'integer',
        'dikoreksi_pada' => 'datetime',
    ];

    /**
     * Kunci urutan untuk memilih satu baris bila ada beberapa baris nilai
     * untuk siswa dan mapel yang sama (mis. sisa pergantian guru).
     *
     * Urutkan menurun: baris terlengkap dulu, lalu perubahan terbaru. Dipakai
     * oleh cetak rapor dan ledger agar keduanya selalu memilih baris yang sama.
     *
     * @return array{int, int, int}
     */
    public static function prioritasCetak(self $n): array
    {
        return [
            (int) ($n->nilai_sumatif !== null) + (int) ($n->nilai_sts !== null),
            $n->updated_at?->getTimestamp() ?? 0,
            (int) $n->id,
        ];
    }

    /**
     * Mendapatkan tahun ajaran penilaian.
     *
     * @return BelongsTo<TahunAjaran, $this>
     */
    public function tahunAjaran(): BelongsTo
    {
        return $this->belongsTo(TahunAjaran::class);
    }

    /**
     * Mendapatkan kelas tempat penilaian.
     *
     * @return BelongsTo<Kelas, $this>
     */
    public function kelas(): BelongsTo
    {
        return $this->belongsTo(Kelas::class);
    }

    /**
     * Mendapatkan siswa yang dinilai.
     *
     * @return BelongsTo<Siswa, $this>
     */
    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
    }

    /**
     * Mendapatkan mata pelajaran penilaian.
     *
     * @return BelongsTo<MataPelajaran, $this>
     */
    public function mataPelajaran(): BelongsTo
    {
        return $this->belongsTo(MataPelajaran::class);
    }

    /**
     * Mendapatkan guru penilai.
     *
     * @return BelongsTo<Guru, $this>
     */
    public function guru(): BelongsTo
    {
        return $this->belongsTo(Guru::class);
    }

    /**
     * Mendapatkan mengajar terkait penilaian.
     *
     * @return BelongsTo<Mengajar, $this>
     */
    public function mengajar(): BelongsTo
    {
        return $this->belongsTo(Mengajar::class);
    }

    /**
     * Admin yang terakhir mengoreksi baris nilai ini (null bila belum pernah
     * dikoreksi atau perubahan terakhir dilakukan oleh guru).
     *
     * @return BelongsTo<User, $this>
     */
    public function pengoreksi(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dikoreksi_oleh');
    }
}
