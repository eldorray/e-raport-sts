<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kunci (finalisasi) rapor per kelas per semester.
 *
 * Satu baris berarti rapor kelas itu pada tahun ajaran & semester tersebut
 * sudah final: nilai mapel, ekskul, tahfidz, absen, prestasi, dan catatan
 * wali tidak bisa diubah sampai kuncinya dibuka lagi (baris dihapus).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kunci_rapors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kelas_id')->constrained('kelas')->cascadeOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajarans')->cascadeOnDelete();
            $table->string('semester', 20);
            $table->foreignId('dikunci_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dikunci_pada');
            $table->timestamps();
            $table->unique(['kelas_id', 'tahun_ajaran_id', 'semester'], 'kunci_rapor_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kunci_rapors');
    }
};
