@php
    $perusahaan = $settings['perusahaan'] ?? 'PT. LAKSAMANA MUDA BERSATU';
    $alamat = $settings['alamat'] ?? 'Coffee & Live Space, Pekanbaru';
    // Letter texts come from the rekrutmenSuratPenawaran setting; explicit variables override it.
    $kota = $kota ?? ($settings['kota'] ?? 'Pekanbaru');
    $tanggalSurat = $tanggalSurat ?? '';
    $lampiran = $lampiran ?? ($settings['lampiran'] ?? '-');
    $perihal = $perihal ?? ($settings['perihal'] ?? 'Surat Penawaran Kerja');
    $pembuka = $pembuka ?? ($settings['pembuka'] ?? '');
    $ketentuan = $ketentuan ?? ($settings['ketentuan'] ?? []);
    $sop = $sop ?? ($settings['sop'] ?? []);
    $judulSop = $judulSop ?? ($settings['judul_sop'] ?? 'STANDARD PROSEDUR SELAMA TRAINING');
    $trainingMulai = \Carbon\CarbonImmutable::parse($training['mulai'])->locale('id');
    $trainingSelesai = \Carbon\CarbonImmutable::parse($training['selesai'])->locale('id');
    $kontrakMulai = \Carbon\CarbonImmutable::parse($kontrak['mulai'])->locale('id');
    $kontrakSelesai = \Carbon\CarbonImmutable::parse($kontrak['selesai'])->locale('id');
    $kontrakBulan = (int) $rincian['kontrak_bulan'];
    $durasiKontrak = $kontrakBulan >= 12 && $kontrakBulan % 12 === 0
        ? ($kontrakBulan / 12).' Tahun'
        : $kontrakBulan.' Bulan';
    $totalTraining = \App\Modules\Hris\Services\SuratPenawaran::total($rincian['komponen_training']);
    $totalKontrak = \App\Modules\Hris\Services\SuratPenawaran::total($rincian['komponen_kontrak']);
    $komponenTeks = collect($rincian['komponen_kontrak'])->first(fn ($item) => isset($item['teks']) && $item['teks'] !== null);
    $tunjanganTeks = $komponenTeks
        ? 'tunjangan '.mb_strtolower(trim(str_ireplace('Charge', '', preg_replace('/^(TJ|Tj)\s+/u', '', $komponenTeks['nama']))))
        : null;
    $renderList = function ($items) {
        return is_array($items) ? $items : [];
    };
    // Escapes HR text, then allows **bold** and _italic_ markers only.
    $fmt = function ($teks) {
        $html = e((string) $teks);
        $html = preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', $html);
        return preg_replace('/(?<![\w])_(.+?)_(?![\w])/u', '<i>$1</i>', $html);
    };
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 1.2cm 1.8cm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5pt; line-height: 1.25; color: #111; }
        .kop { width: 100%; border-collapse: collapse; }
        .kop td { border: 0; padding: 0; vertical-align: middle; }
        .logo-cell { width: 3cm; }
        .logo { height: 2cm; }
        .brand { text-align: center; font: bold 15pt Helvetica, sans-serif; text-transform: uppercase; }
        .address { text-align: center; font-size: 8.5pt; margin-top: 2pt; }
        .kop-rule { border: 0; border-top: .8pt solid #000; margin: 2pt 0 0; }
        .title { text-align: center; font: bold 12.5pt Helvetica, sans-serif; text-decoration: underline; margin: 4pt 0 1pt; }
        .confidential { text-align: center; color: #d40000; font: bold italic 12pt Helvetica, sans-serif; }
        .title-rule { border: 0; border-top: .8pt solid #000; width: 90%; margin: 3pt auto 4pt; }
        .identitas { margin-left: .3cm; border-collapse: collapse; }
        .identitas td { padding: 0 3pt 1pt 0; vertical-align: top; }
        .identitas .label { width: 3cm; }
        p { margin: 2pt 0; text-align: justify; }
        .salam { margin-top: 2pt; }
        .nama { font-family: Helvetica, sans-serif; }
        .rincian { width: 100%; border-collapse: collapse; margin: 2pt 0 3pt; }
        .rincian td { padding: 0; vertical-align: top; }
        .rincian .label { width: 5.6cm; white-space: nowrap; }
        .rincian .value { padding-left: 0; }
        .section { display: block; margin: 4pt 0 1pt; }
        .components { width: 100%; border-collapse: collapse; margin: 0; }
        .components td { padding: .5pt 0; vertical-align: top; line-height: 1.05; }
        .components td:first-child { width: 5.6cm; white-space: nowrap; }
        .components .line td { border-bottom: .6pt solid #000; }
        .components .total { font-weight: bold; }
        .components .total td { font-size: 9pt; white-space: nowrap; }
        ol { list-style: none; counter-reset: item; padding: 0; margin: 1pt 0 2pt; font-size: inherit; line-height: 1; }
        li { counter-increment: item; position: relative; padding-left: .6cm; text-align: justify; margin: 0; }
        li::before { content: counter(item) "."; position: absolute; left: 0; width: .5cm; text-align: left; }
        ol[type="a"] { counter-reset: subitem; margin: 1pt 0 0 .6cm; }
        ol[type="a"] li { counter-increment: subitem; }
        ol[type="a"] li::before { content: counter(subitem, lower-alpha) "."; }
        .page-two { page-break-before: always; }
        .sop-title { text-align: center; font: bold 12pt Helvetica, sans-serif; text-decoration: underline; margin: 4pt 0 5pt; }
        .signature { width: 100%; border-collapse: collapse; margin-top: .5cm; table-layout: fixed; }
        .signature td { width: 50%; padding: 0; vertical-align: top; }
        .signature .heading, .signature .city, .signature .sign-name { font: bold 10.5pt Helvetica, sans-serif; }
        .signature .city { padding-top: .5cm; }
        .signature .blank { height: 2cm; }
        .signature .sign-line { border-top: .8pt solid #000; width: 7cm; margin-bottom: 3pt; }
    </style>
</head>
<body>
    <table class="kop">
        <tr><td class="logo-cell"><img class="logo" src="{{ $logo }}"></td><td><div class="brand">{{ $perusahaan }}</div><div class="address">{{ $alamat }}</div></td></tr>
    </table>
    <hr class="kop-rule">
    <div class="title">OFFERING LETTER</div>
    <div class="confidential">(CONFIDENTIAL)</div>
    <hr class="title-rule">
    <table class="identitas">
        <tr><td class="label">Nomor</td><td>:</td><td>{{ $nomor }}</td></tr>
        <tr><td class="label">Lampiran</td><td>:</td><td>{{ $lampiran }}</td></tr>
        <tr><td class="label">Perihal</td><td>:</td><td><i>{{ $perihal }}</i></td></tr>
    </table>
    <p class="salam">Dengan hormat,<br>Yth.<br><b class="nama">Sdr. {{ $nama }}</b></p>
    <p>{{ $pembuka }}</p>
    <table class="rincian">
        <tr><td class="label">Posisi</td><td class="value">: {{ $posisi }}</td></tr>
        <tr><td class="label">Status Pegawai</td><td class="value">: {{ $rincian['status_pegawai'] }}</td></tr>
    </table>
    <b class="section">Periode Training</b>
    <table class="rincian">
        <tr><td class="label">Durasi Training</td><td>: {{ $trainingMulai->translatedFormat('j F Y') }} - {{ $trainingSelesai->translatedFormat('j F Y') }}</td></tr>
        <tr><td class="label">Waktu Kerja</td><td>: {{ $rincian['waktu_kerja'] }}</td></tr>
        <tr><td class="label">Waktu Libur</td><td>: {{ $rincian['waktu_libur'] }}</td></tr>
    </table>
    <table class="components">
        @foreach ($rincian['komponen_training'] as $index => $item)
            <tr class="{{ $index === count($rincian['komponen_training']) - 1 ? 'line' : '' }}"><td>{{ $item['nama'] }}</td><td>: {{ \App\Modules\Hris\Services\SuratPenawaran::rupiah((int) $item['nominal']) }}</td></tr>
        @endforeach
        <tr class="total"><td>Total</td><td>: {{ \App\Modules\Hris\Services\SuratPenawaran::rupiah($totalTraining, false) }}</td></tr>
    </table>
    <ol>
        @foreach ($renderList($ketentuan) as $butir)
            <li>{!! $fmt(is_array($butir) ? ($butir['teks'] ?? '') : $butir) !!}
                @if (is_array($butir) && !empty($butir['sub']))<ol type="a">@foreach ($butir['sub'] as $sub)<li>{!! $fmt(is_array($sub) ? ($sub['teks'] ?? '') : $sub) !!}</li>@endforeach</ol>@endif
            </li>
        @endforeach
    </ol>
    <b class="section">Periode Kontrak {{ $durasiKontrak }} (Setelah Lulus Training)</b>
    <table class="rincian">
        <tr><td class="label">Durasi Kontrak</td><td>: {{ $kontrakMulai->translatedFormat('j F Y') }} - {{ $kontrakSelesai->translatedFormat('j F Y') }}</td></tr>
        <tr><td class="label">Waktu Kerja</td><td>: {{ $rincian['waktu_kerja'] }}</td></tr>
        <tr><td class="label">Waktu Libur</td><td>: {{ $rincian['waktu_libur_kontrak'] }}</td></tr>
    </table>
    <table class="components">
        @foreach ($rincian['komponen_kontrak'] as $index => $item)
            <tr class="{{ $index === count($rincian['komponen_kontrak']) - 1 ? 'line' : '' }}"><td>{{ $item['nama'] }}</td><td>: @if (isset($item['teks']) && $item['teks'] !== null){{ $item['teks'] }}@else Rp  {{ number_format((int) ($item['nominal'] ?? 0), 0, ',', '.') }},-@endif</td></tr>
        @endforeach
        <tr class="total"><td>Total</td><td>: <b>Rp. {{ number_format($totalKontrak, 0, ',', '.') }},-</b>@if ($tunjanganTeks) <b><i> (belum termasuk {{ $tunjanganTeks }})</i></b>@endif</td></tr>
    </table>

    <div class="page-two">
        <table class="kop">
            <tr><td class="logo-cell"><img class="logo" src="{{ $logo }}"></td><td><div class="brand">{{ $perusahaan }}</div><div class="address">{{ $alamat }}</div></td></tr>
        </table>
        <hr class="kop-rule">
        <div class="sop-title">{{ $judulSop }}</div>
        <ol>
            @foreach ($renderList($sop) as $butir)
                <li>{!! $fmt(is_array($butir) ? ($butir['teks'] ?? '') : $butir) !!}
                    @if (is_array($butir) && !empty($butir['sub']))<ol type="a">@foreach ($butir['sub'] as $sub)<li>{!! $fmt(is_array($sub) ? ($sub['teks'] ?? '') : $sub) !!}</li>@endforeach</ol>@endif
                </li>
            @endforeach
        </ol>
        <table class="signature">
            <tr><td class="heading">PEMBERI KERJA</td><td class="heading">PENERIMA KERJA</td></tr>
            <tr><td class="city">{{ $kota }}, {{ $tanggalSurat }}</td><td class="city">&nbsp;</td></tr>
            <tr><td class="blank">&nbsp;</td><td class="blank">&nbsp;</td></tr>
            <tr><td><div class="sign-line"></div><div class="sign-name">{{ $perusahaan }}</div></td><td><div class="sign-line"></div><div class="sign-name">{{ $nama }}</div></td></tr>
        </table>
    </div>
</body>
</html>
