{{--
    Rapor satu siswa untuk Dompdf (unduhan PDF satu kelas).
    Isinya mengikuti rapor.partials.lembar, tetapi tata letaknya memakai tabel karena
    Dompdf tidak mendukung flex/grid. Logo dikirim sebagai data URI.
--}}
@php
    \Carbon\Carbon::setLocale('id');
    $sebutan = $school?->sebutan() ?? 'Madrasah';
@endphp
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Rapor {{ $siswa->nama }}</title>
    <style>
        @page {
            margin: 12mm 10mm;
        }

        body {
            font-family: 'Times New Roman', serif;
            color: #111;
            font-size: 12px;
            margin: 0;
        }

        .watermark {
            position: fixed;
            top: 45%;
            left: 0;
            right: 0;
            text-align: center;
            font-size: 48px;
            color: #2e6b3a;
            opacity: 0.08;
            transform: rotate(-30deg);
        }

        .nama-halaman {
            position: fixed;
            top: -9mm;
            right: 0;
            font-size: 10px;
        }

        .ganti-halaman {
            page-break-before: always;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        .kop td {
            vertical-align: middle;
        }

        .kop {
            border-bottom: 1px solid #111;
            margin-bottom: 12px;
        }

        .kop .logo {
            width: 70px;
            height: 70px;
        }

        .kop .judul {
            text-align: center;
            padding-bottom: 8px;
        }

        .kop h1 {
            margin: 0;
            font-size: 18px;
            text-transform: uppercase;
        }

        .kop h2 {
            margin: 2px 0;
            font-size: 16px;
            text-transform: uppercase;
        }

        .kop p {
            margin: 0;
            font-size: 12px;
        }

        .info td {
            padding: 3px 6px;
            vertical-align: top;
        }

        .info td.label {
            width: 110px;
        }

        .section-title {
            text-align: center;
            font-weight: bold;
            font-size: 14px;
            margin: 10px 0 6px;
            text-transform: uppercase;
        }

        .garis th,
        .garis td {
            border: 1px solid #000;
            padding: 5px;
        }

        .garis th {
            text-align: center;
        }

        .group-row td {
            font-weight: bold;
            background: #f6f6f6;
        }

        .tengah {
            text-align: center;
        }

        .kolom {
            width: 50%;
            vertical-align: top;
        }

        .kolom-kiri {
            padding-right: 6px;
        }

        .kolom-kanan {
            padding-left: 6px;
        }

        .block {
            border: 1px solid #000;
            padding: 8px;
        }

        .block h3 {
            margin: 0 0 6px;
            font-size: 13px;
            text-transform: uppercase;
            text-align: center;
        }

        .small th,
        .small td {
            font-size: 11px;
        }

        .note {
            font-size: 11px;
            border: 1px solid #000;
            padding: 8px;
            min-height: 60px;
        }

        .ttd {
            margin-top: 20px;
            line-height: 1.5;
            page-break-inside: avoid;
        }

        .ttd td {
            vertical-align: top;
        }

        .ttd-nama {
            margin-top: 56px;
            font-weight: bold;
        }

        .ttd-garis {
            width: 160px;
            margin-top: 72px;
            border-bottom: 1px solid #000;
        }
    </style>
</head>

<body>
    @if ($watermarkText)
        <div class="watermark">{{ $watermarkText }}</div>
    @endif
    <div class="nama-halaman">{{ $siswa->nama }}</div>

    {{-- Halaman 1: identitas dan nilai --}}
    <table class="kop">
        <tr>
            <td style="width:80px;">
                @if ($logoKiri)
                    <img src="{{ $logoKiri }}" alt="logo" class="logo">
                @endif
            </td>
            <td class="judul">
                @if ($namaYayasan)
                    <h1>{{ $namaYayasan }}</h1>
                @endif
                <h2>{{ $school->name ?? 'Nama ' . $sebutan }}</h2>
                <p>{{ $school->address ?? '-' }}</p>
                <p>{{ $school->district ?? '' }} {{ $school?->city ? '• ' . $school->city : '' }}
                    {{ $school?->province ? '• ' . $school->province : '' }}</p>
            </td>
            <td style="width:80px; text-align:right;">
                @if ($logoKanan)
                    <img src="{{ $logoKanan }}" alt="logo kanan" class="logo">
                @endif
            </td>
        </tr>
    </table>

    <table class="info">
        <tr>
            <td class="label">Nama</td>
            <td>: {{ $siswa->nama }}</td>
            <td class="label">Kelas</td>
            <td>: {{ $kelas->nama ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">NISN</td>
            <td>: {{ $siswa->nisn ?? '-' }}</td>
            <td class="label">Semester</td>
            <td>: {{ ucfirst($semester) }}</td>
        </tr>
        <tr>
            <td class="label">{{ $sebutan }}</td>
            <td>: {{ $school->name ?? '-' }}</td>
            <td class="label">Tahun Ajaran</td>
            <td>: {{ $tahun?->nama ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">Alamat</td>
            <td colspan="3">: {{ $school->address ?? '-' }}</td>
        </tr>
    </table>
    <hr style="margin:12px 0; border: none; border-top: 1px solid #000;" />
    <div class="section-title">Capaian Hasil Belajar Asessment Tengah Semester (ASTS)</div>
    <table class="garis">
        <thead>
            <tr>
                <th style="width:6%">No</th>
                <th style="width:44%">Mata Pelajaran</th>
                <th style="width:12%">Nilai Akhir</th>
                <th>Capaian Kompetensi</th>
            </tr>
        </thead>
        <tbody>
            @php
                $currentGroup = null;
                $i = 1;
            @endphp
            @forelse($nilai as $row)
                @php $kel = $row['kelompok'] ?? null; @endphp
                @if ($kel !== $currentGroup)
                    <tr class="group-row">
                        <td colspan="4">{{ $kel ?? 'Mata Pelajaran' }}</td>
                    </tr>
                    @php $currentGroup = $kel; @endphp
                @endif
                <tr>
                    <td class="tengah">{{ $i++ }}</td>
                    <td>{{ $row['mapel']?->nama_mapel ?? '-' }}</td>
                    <td class="tengah">{{ $row['rapor'] ?? '-' }}</td>
                    <td>
                        @if (!empty($row['descriptor']))
                            <div><strong>{{ $row['descriptor']['predikat'] }} •
                                    {{ $row['descriptor']['keterangan'] }}</strong></div>
                            <div>{{ $row['descriptor']['kalimat'] }}</div>
                        @else
                            {{ $row['deskripsi'] ?? '' }}
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" class="tengah" style="padding:12px;">Belum ada nilai.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    {{-- Halaman 2: ekskul, prestasi, kehadiran, catatan, tanda tangan --}}
    <div class="ganti-halaman"></div>
    <table>
        <tr>
            <td class="kolom kolom-kiri">
                <div class="block">
                    <h3>Ekstrakurikuler</h3>
                    <table class="garis small">
                        <thead>
                            <tr>
                                <th style="width:8%">No</th>
                                <th style="width:42%">Kegiatan</th>
                                <th style="width:15%">Predikat</th>
                                <th>Keterangan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($ekskul->values() as $idx => $item)
                                <tr>
                                    <td class="tengah">{{ $idx + 1 }}</td>
                                    <td>{{ $item->ekskul?->nama ?? '-' }}</td>
                                    <td class="tengah">{{ $item->predikat ?? '-' }}</td>
                                    <td>{{ $item->predikat_keterangan ?? '' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="tengah" style="padding:10px;">Belum ada data.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </td>
            <td class="kolom kolom-kanan">
                <div class="block">
                    <h3>Prestasi</h3>
                    <table class="garis small">
                        <thead>
                            <tr>
                                <th style="width:8%">No</th>
                                <th style="width:35%">Jenis Prestasi</th>
                                <th>Keterangan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($prestasi as $idx => $p)
                                <tr>
                                    <td class="tengah">{{ $idx + 1 }}</td>
                                    <td>{{ $p['jenis'] ?? '' }}</td>
                                    <td>{{ $p['keterangan'] ?? '' }}</td>
                                </tr>
                            @empty
                                @for ($k = 1; $k <= 3; $k++)
                                    <tr>
                                        <td class="tengah">{{ $k }}</td>
                                        <td>&nbsp;</td>
                                        <td>&nbsp;</td>
                                    </tr>
                                @endfor
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    <table style="margin-top:12px;">
        <tr>
            <td class="kolom kolom-kiri">
                <div class="block">
                    <h3>Ketidakhadiran</h3>
                    <table class="garis small">
                        <tr>
                            <td style="width:60%">Sakit</td>
                            <td class="tengah">{{ $meta->sakit ?? 0 }}</td>
                            <td>Hari</td>
                        </tr>
                        <tr>
                            <td>Izin</td>
                            <td class="tengah">{{ $meta->izin ?? 0 }}</td>
                            <td>Hari</td>
                        </tr>
                        <tr>
                            <td>Alpa</td>
                            <td class="tengah">{{ $meta->alpa ?? 0 }}</td>
                            <td>Hari</td>
                        </tr>
                    </table>
                    <h3 style="margin-top:8px;">Catatan Wali Kelas</h3>
                    <div class="note">{!! nl2br(e($meta->catatan_wali ?? '')) !!}</div>
                </div>
            </td>
            <td class="kolom kolom-kanan">
                <div class="block">
                    <h3>Tanggapan Orang Tua/Wali</h3>
                    <div class="note" style="height:120px;">{!! nl2br(e($meta->tanggapan_ortu ?? '')) !!}</div>
                </div>
            </td>
        </tr>
    </table>

    {{-- Tanda tangan: Orang Tua/Wali (kiri), tanggal + Wali Kelas (kanan), Kepala Madrasah/Sekolah (tengah bawah) --}}
    <div class="ttd">
        <table>
            <tr>
                <td>
                    <div>&nbsp;</div>
                    <div>Orang Tua/Wali</div>
                    <div class="ttd-garis"></div>
                </td>
                <td style="width:45%;">
                    <div>{{ $printPlace }}, {{ optional($raporDate)->translatedFormat('d F Y') }}</div>
                    <div>Wali Kelas</div>
                    <div class="ttd-nama">{{ $wali->nama ?? '—' }}</div>
                </td>
            </tr>
        </table>
        <div style="margin-top:18px; text-align:center;">
            <div>Mengetahui</div>
            <div>Kepala {{ $sebutan }}</div>
            <div class="ttd-nama">{{ $school?->headmaster ?: '—' }}</div>
            <div>NIP. {{ $school?->nip_headmaster ?: '-' }}</div>
        </div>
    </div>
</body>

</html>
