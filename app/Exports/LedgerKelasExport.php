<?php

namespace App\Exports;

use App\Models\Kelas;
use App\Models\MataPelajaran;
use App\Models\SchoolProfile;
use App\Models\TahunAjaran;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Ledger nilai satu kelas dalam bentuk lembar Excel.
 *
 * Isinya sama dengan halaman ledger (rapor.ledger): satu baris per siswa, satu kolom per
 * mapel, lalu total dan peringkat. NIS/NISN ditulis sebagai teks agar nol di depan tidak hilang.
 */
class LedgerKelasExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithTitle
{
    /** Baris judul + identitas kelas sebelum tabel nilai */
    private const BARIS_HEADER_TABEL = 6;

    /** Kolom identitas siswa (No, NIS, NISN, Nama) sebelum kolom mapel */
    private const KOLOM_IDENTITAS = 4;

    /**
     * @param  Collection<int, MataPelajaran>  $mapelList  Mapel urut kolom ledger
     * @param  array<int, array{siswa: \App\Models\Siswa, mapels: array<int, int|null>, total: int, count: int, ranking?: int|null}>  $nilai
     */
    public function __construct(
        private readonly Kelas $kelas,
        private readonly ?TahunAjaran $tahun,
        private readonly string $semester,
        private readonly ?SchoolProfile $school,
        private readonly Collection $mapelList,
        private readonly array $nilai,
    ) {}

    public function title(): string
    {
        // Nama sheet Excel maksimal 31 karakter dan tanpa karakter khusus
        $judul = preg_replace('/[\\\\\/\?\*\[\]:]/', '-', 'Ledger '.$this->kelas->nama) ?? 'Ledger';

        return mb_substr($judul, 0, 31);
    }

    /**
     * @return list<list<string|int|float|null>>
     */
    public function array(): array
    {
        $rows = [
            ['LEGER NILAI KELAS'],
            [$this->school?->name ?? ''],
            ['Kelas', $this->kelas->nama ?? '-'],
            ['Tahun Pelajaran', $this->tahun?->nama ?? '-'],
            ['Semester', ucfirst($this->semester)],
            // Baris kosong pemisah; array kosong akan dilewati oleh Laravel Excel
            [null],
        ];

        $rows[] = [
            'No',
            'NIS',
            'NISN',
            'Nama',
            ...$this->mapelList->map(fn (MataPelajaran $m) => $m->kode ?: $m->nama_mapel)->all(),
            'Total',
            'Rata-rata',
            'Peringkat',
        ];

        foreach (array_values($this->nilai) as $i => $row) {
            $siswa = $row['siswa'];

            $rows[] = [
                $i + 1,
                (string) ($siswa->nis ?? ''),
                (string) ($siswa->nisn ?? ''),
                $siswa->nama,
                ...$this->mapelList->map(fn (MataPelajaran $m) => $row['mapels'][$m->id] ?? null)->all(),
                $row['count'] > 0 ? $row['total'] : null,
                $row['count'] > 0 ? round($row['total'] / $row['count'], 2) : null,
                $row['ranking'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * NIS dan NISN pada baris siswa selalu teks; sisanya memakai deteksi bawaan.
     */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        $baris = $cell->getRow();
        $kolom = $cell->getColumn();

        if ($baris > self::BARIS_HEADER_TABEL + 1 && in_array($kolom, ['B', 'C'], true)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();

                $jumlahKolom = self::KOLOM_IDENTITAS + $this->mapelList->count() + 3;
                $kolomAkhir = Coordinate::stringFromColumnIndex($jumlahKolom);
                $barisHeader = self::BARIS_HEADER_TABEL + 1;
                $barisAkhir = $barisHeader + count($this->nilai);

                $sheet->mergeCells("A1:{$kolomAkhir}1");
                $sheet->mergeCells("A2:{$kolomAkhir}2");
                $sheet->getStyle('A1:A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
                $sheet->getStyle('A2')->getFont()->setBold(true);

                $header = $sheet->getStyle("A{$barisHeader}:{$kolomAkhir}{$barisHeader}");
                $header->getFont()->setBold(true);
                $header->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F2F2');

                $sheet->getStyle("A{$barisHeader}:{$kolomAkhir}{$barisAkhir}")
                    ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

                // Angka nilai, total, dan peringkat rata tengah; nama tetap rata kiri
                if ($barisAkhir > $barisHeader) {
                    $sheet->getStyle('A'.($barisHeader + 1).":A{$barisAkhir}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $kolomMapelAwal = Coordinate::stringFromColumnIndex(self::KOLOM_IDENTITAS + 1);
                    $sheet->getStyle($kolomMapelAwal.($barisHeader + 1).":{$kolomAkhir}{$barisAkhir}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }

                $sheet->freezePane('E'.($barisHeader + 1));
            },
        ];
    }
}
