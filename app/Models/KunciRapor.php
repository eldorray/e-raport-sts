<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tanda bahwa rapor satu kelas pada satu tahun ajaran & semester sudah final.
 *
 * @property int $id
 * @property int $kelas_id
 * @property int $tahun_ajaran_id
 * @property string $semester
 * @property int|null $dikunci_oleh
 * @property Carbon $dikunci_pada
 * @property-read User|null $pengunci
 * @property-read Kelas $kelas
 */
class KunciRapor extends Model
{
    protected $table = 'kunci_rapors';

    protected $fillable = [
        'kelas_id',
        'tahun_ajaran_id',
        'semester',
        'dikunci_oleh',
        'dikunci_pada',
    ];

    protected $casts = [
        'kelas_id' => 'integer',
        'tahun_ajaran_id' => 'integer',
        'dikunci_oleh' => 'integer',
        'dikunci_pada' => 'datetime',
    ];

    /**
     * @return BelongsTo<Kelas, $this>
     */
    public function kelas(): BelongsTo
    {
        return $this->belongsTo(Kelas::class);
    }

    /**
     * User (admin atau wali kelas) yang mengunci rapor.
     *
     * @return BelongsTo<User, $this>
     */
    public function pengunci(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dikunci_oleh');
    }
}
