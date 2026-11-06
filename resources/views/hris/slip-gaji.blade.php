<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Slip Gaji - {{ $nama }} - {{ $labelBulan }}</title>
<style>
  @page {
    size: A4 portrait;
    margin: 8mm 12mm 6mm 12mm;
  }
  * {
    box-sizing: border-box;
    font-family: "DejaVu Sans", Arial, sans-serif;
  }
  body {
    font-size: 7.5pt;
    line-height: 1.25;
    color: #1c1c1e;
    margin: 0;
    padding: 0;
    background: #ffffff;
  }
  table {
    width: 100%;
    border-collapse: collapse;
  }
  .text-right {
    text-align: right;
  }
  .text-center {
    text-align: center;
  }
  .font-bold {
    font-weight: bold;
  }
  .brand-title {
    font-size: 13pt;
    font-weight: bold;
    color: #1c1c1e;
    letter-spacing: -0.3px;
  }
  .brand-subtitle {
    font-size: 7pt;
    color: #6b6f7e;
    margin-top: 1px;
    font-weight: bold;
    letter-spacing: 0.5px;
  }
  .pill {
    display: inline-block;
    padding: 2.5px 8px;
    border-radius: 20px;
    font-size: 6.5pt;
    font-weight: bold;
    letter-spacing: 0.3px;
  }
  .pill-dark {
    background: #1c1c1e;
    color: #ffffff;
  }
  .pill-yellow {
    background: #fff4c4;
    color: #746019;
    border: 1px solid #ffd02f;
  }
  .pill-success {
    background: #d3f3dc;
    color: #187574;
    border: 1px solid #a3e6be;
  }
  .hero-card {
    background: #fff8e0;
    border: 1.5px solid #fcb900;
    border-radius: 6px;
    padding: 7px 11px;
    margin-top: 6px;
    page-break-inside: avoid;
  }
  .hero-label {
    font-size: 7pt;
    font-weight: bold;
    color: #746019;
    letter-spacing: 0.8px;
    text-transform: uppercase;
  }
  .hero-amount {
    font-size: 17pt;
    font-weight: 800;
    color: #1c1c1e;
    letter-spacing: -0.5px;
    margin-top: 1px;
  }
  .hero-terbilang {
    font-size: 6.5pt;
    font-style: italic;
    color: #555a6a;
    margin-top: 1px;
  }
  .hero-transfer {
    font-size: 7pt;
    color: #2c2c34;
    margin-top: 3px;
    word-wrap: break-word;
  }
  .hero-formula {
    font-size: 7pt;
    color: #6b6f7e;
    background: #ffffff;
    border: 1px solid #e0e2e8;
    border-radius: 4px;
    padding: 3px 6px;
    display: inline-block;
    margin-top: 3px;
  }
  .stats-table {
    margin-top: 6px;
    border: 1px solid #e0e2e8;
    border-radius: 5px;
    background: #f7f8fa;
    page-break-inside: avoid;
  }
  .stats-td {
    padding: 4px 3px;
    text-align: center;
    border-right: 1px solid #e0e2e8;
  }
  .stats-td:last-child {
    border-right: none;
  }
  .stats-val {
    font-size: 8.5pt;
    font-weight: bold;
    color: #1c1c1e;
  }
  .stats-lbl {
    font-size: 6pt;
    color: #6b6f7e;
    margin-top: 0.5px;
    text-transform: uppercase;
    letter-spacing: 0.3px;
  }
  .section-card {
    border: 1px solid #e0e2e8;
    border-radius: 5px;
    margin-top: 5px;
    overflow: hidden;
    page-break-inside: avoid;
  }
  .section-header {
    background: #f7f8fa;
    border-bottom: 1px solid #e0e2e8;
    padding: 4px 8px;
    font-weight: bold;
    font-size: 7pt;
    letter-spacing: 0.4px;
  }
  .section-header.earnings {
    color: #1c1c1e;
    border-left: 3px solid #ffd02f;
  }
  .section-header.deductions {
    color: #600000;
    border-left: 3px solid #ff9999;
    background: #fff5f5;
  }
  .data-table tr {
    page-break-inside: avoid;
  }
  .data-table td {
    padding: 2.5px 8px;
    font-size: 7pt;
    border-bottom: 1px solid #f0f2f5;
    word-wrap: break-word;
  }
  .data-table tr:last-child td {
    border-bottom: none;
  }
  .item-title {
    font-weight: 600;
    color: #1c1c1e;
  }
  .item-sub {
    font-size: 6pt;
    color: #6b6f7e;
    margin-top: 0.5px;
  }
  .subtotal-row td {
    background: #fafbfc;
    border-top: 1.5px solid #e0e2e8;
    font-weight: bold;
    font-size: 7.5pt;
    padding: 4px 8px;
  }
  .footer-box {
    border-top: 1px solid #e0e2e8;
    padding-top: 5px;
    margin-top: 7px;
    page-break-inside: avoid;
  }
</style>
</head>
<body>

<!-- KOP SURAT -->
<table style="width:100%;">
  <tr>
    <td style="width:55%; vertical-align:middle;">
      <table>
        <tr>
          @if (!empty($logo))
            <td style="width:46px; vertical-align:middle;">
              <img src="{{ $logo }}" style="width:38px; height:38px;" alt="Logo">
            </td>
          @endif
          <td style="vertical-align:middle; padding-left:4px;">
            <div class="brand-title">Laksamana Muda</div>
            <div class="brand-subtitle">COFFEE &amp; LIVE SPACE</div>
          </td>
        </tr>
      </table>
    </td>
    <td style="width:45%; vertical-align:middle; text-align:right;">
      <span class="pill pill-dark">SLIP GAJI KRU</span>
      <span class="pill pill-yellow">{{ $labelBulanKapital }}</span>
    </td>
  </tr>
</table>

<!-- KARTU THP -->
<div class="hero-card">
  <table style="width:100%;">
    <tr>
      <td style="width:58%; vertical-align:top;">
        <div class="hero-label">Total Diterima (Take Home Pay)</div>
        <div class="hero-amount">{{ $thpRupiah }}</div>
        @if (!empty($terbilang))
          <div class="hero-terbilang">{{ $terbilang }}</div>
        @endif
        @if (!empty($bank_nama) || !empty($bank_no))
          <div class="hero-transfer">
            Transfer ke: <strong>{{ $bank_nama }} {{ $bank_no }}</strong> a.n. <strong>{{ $nama }}</strong>
          </div>
        @endif
      </td>
      <td style="width:42%; vertical-align:top; text-align:right;">
        <div style="font-size:8.5pt; font-weight:bold; color:#1c1c1e;">{{ $nama }}</div>
        @if (!empty($posisiTeks))
          <div style="font-size:6.5pt; color:#6b6f7e; margin-top:2px;">{{ $posisiTeks }}</div>
        @endif
        @if ($masaKerjaBulan > 0)
          <div style="font-size:6.5pt; color:#6b6f7e; margin-top:1px;">Masa Kerja: <strong>{{ $masaKerjaBulan }} Bln</strong></div>
        @endif
        <div class="hero-formula">
          Kotor <strong>{{ $totalKotorRupiah }}</strong>@if ($totalPotongan > 0) &minus; Potongan <strong>{{ $totalPotonganRupiah }}</strong>@endif
        </div>
      </td>
    </tr>
  </table>
</div>

<!-- RINGKASAN KEHADIRAN (MINI STATS STRIP) -->
@php
  $hkTeks = $hariKerjaTeks ?? (isset($hariKerja) && $hariKerja !== null ? \App\Modules\Hris\Services\HrisSlipService::formatAngka($hariKerja) : null);
  $hdTeks = $hadirTeks ?? (isset($hadir) && $hadir !== null ? \App\Modules\Hris\Services\HrisSlipService::formatAngka($hadir) : '0');
  $colStyle = $hkTeks !== null ? 'width:20%;' : 'width:25%;';
@endphp
<table class="stats-table" style="width:100%;">
  <tr>
    @if ($hkTeks !== null)
      <td class="stats-td" style="{{ $colStyle }}">
        <div class="stats-val">{{ $hkTeks }} Hari</div>
        <div class="stats-lbl">Hari Kerja</div>
      </td>
    @endif
    <td class="stats-td" style="{{ $colStyle }}">
      <div class="stats-val">{{ $hdTeks }} Hari</div>
      <div class="stats-lbl">Kehadiran</div>
    </td>
    <td class="stats-td" style="{{ $colStyle }}">
      <div class="stats-val">{{ $hariMakan }} Hari</div>
      <div class="stats-lbl">Makan Efektif</div>
    </td>
    <td class="stats-td" style="{{ $colStyle }}">
      <div class="stats-val">{{ $lemburJamTeks }} Jam</div>
      <div class="stats-lbl">Jam Lembur</div>
    </td>
    <td class="stats-td" style="{{ $colStyle }}">
      <div class="stats-val">{{ $telatKali }} Kali / {{ $alpaHari }}</div>
      <div class="stats-lbl">Telat / Alpa</div>
    </td>
  </tr>
</table>

<!-- TABEL PENERIMAAN -->
<div class="section-card">
  <div class="section-header earnings">
    KOMPONEN PENERIMAAN &amp; TUNJANGAN
  </div>
  <table class="data-table" style="width:100%;">
    @if (!empty($keteranganPergantian))
      <tr>
        <td colspan="2">
          <div class="item-sub">{{ $keteranganPergantian }}</div>
        </td>
      </tr>
    @endif
    @if ($pokok > 0)
      <tr>
        <td style="width:72%;">
          <div class="item-title">Gaji Pokok</div>
        </td>
        <td style="width:28%; text-align:right; font-weight:bold;">{{ $pokokRupiah }}</td>
      </tr>
    @endif
    @if (!empty($adaKomponen))
      @foreach ($daftarKomponen as $komp)
        <tr>
          <td>
            <div class="item-title">{{ $komp['nama'] }}</div>
          </td>
          <td style="text-align:right; font-weight:bold;">{{ $komp['rupiah'] }}</td>
        </tr>
      @endforeach
      @if ($uangMakan > 0)
        <tr>
          <td>
            <div class="item-title">Uang Makan</div>
            @if ($hariMakan > 0)
              <div class="item-sub">{{ $hariMakan }} hari makan</div>
            @endif
          </td>
          <td style="text-align:right; font-weight:bold;">{{ $uangMakanRupiah }}</td>
        </tr>
      @endif
    @else
      @if ($tunjanganJabatan > 0)
        <tr>
          <td>
            <div class="item-title">Tunjangan Jabatan</div>
          </td>
          <td style="text-align:right; font-weight:bold;">{{ $tunjanganJabatanRupiah }}</td>
        </tr>
      @endif
      @if ($transportMakan > 0)
        <tr>
          <td>
            <div class="item-title">Transport + Uang Makan</div>
            @if ($hariMakan > 0)
              <div class="item-sub">{{ $hariMakan }} hari makan</div>
            @endif
          </td>
          <td style="text-align:right; font-weight:bold;">{{ $transportMakanRupiah }}</td>
        </tr>
      @endif
      @if ($tunjanganKehadiran > 0)
        <tr>
          <td>
            <div class="item-title">Tunjangan Kehadiran</div>
          </td>
          <td style="text-align:right; font-weight:bold;">{{ $tunjanganKehadiranRupiah }}</td>
        </tr>
      @endif
    @endif
    @if ($lembur > 0)
      <tr>
        <td>
          <div class="item-title">Upah Lembur</div>
          @if ($lemburJam > 0)
            <div class="item-sub">{{ $lemburJamTeks }} jam lembur</div>
          @endif
        </td>
        <td style="text-align:right; font-weight:bold;">{{ $lemburRupiah }}</td>
      </tr>
    @endif
    @if ($klaim > 0)
      <tr>
        <td>
          <div class="item-title">Reimbursement Klaim</div>
        </td>
        <td style="text-align:right; font-weight:bold;">{{ $klaimRupiah }}</td>
      </tr>
    @endif
    @if ($thr > 0)
      <tr>
        <td>
          <div class="item-title">Tunjangan Hari Raya (THR)</div>
        </td>
        <td style="text-align:right; font-weight:bold;">{{ $thrRupiah }}</td>
      </tr>
    @endif
    @if ($tunjanganPajak > 0)
      <tr>
        <td>
          <div class="item-title">Tunjangan PPh 21</div>
        </td>
        <td style="text-align:right; font-weight:bold;">{{ $tunjanganPajakRupiah }}</td>
      </tr>
    @endif
    @if (!empty($bonus) && $bonus > 0)
      <tr>
        <td>
          <div class="item-title">Bonus</div>
        </td>
        <td style="text-align:right; font-weight:bold;">{{ $bonusRupiah }}</td>
      </tr>
    @endif
    @foreach ($daftarTambahan as $tb)
      <tr>
        <td>
          <div class="item-title">{{ $tb['nama'] }}</div>
        </td>
        <td style="text-align:right; font-weight:bold;">{{ $tb['rupiah'] }}</td>
      </tr>
    @endforeach
    @if ($rapel != 0)
      <tr>
        <td>
          <div class="item-title">Rapel Koreksi</div>
        </td>
        <td style="text-align:right; font-weight:bold;">{{ $rapelRupiah }}</td>
      </tr>
    @endif
    @if (!empty($pembulatan) && $pembulatan != 0)
      <tr>
        <td>
          <div class="item-title">Pembulatan</div>
        </td>
        <td style="text-align:right; font-weight:bold;">{{ $pembulatanRupiah }}</td>
      </tr>
    @endif
    <tr class="subtotal-row">
      <td>TOTAL PENGHASILAN KOTOR</td>
      <td style="text-align:right; color:#1c1c1e;">{{ $totalKotorRupiah }}</td>
    </tr>
  </table>
</div>

<!-- TABEL POTONGAN (HILANG JIKA TOTAL POTONGAN NOL) -->
@if ($totalPotongan > 0)
  <div class="section-card">
    <div class="section-header deductions">
      KOMPONEN POTONGAN &amp; KEWAJIBAN
    </div>
    <table class="data-table" style="width:100%;">
      @if ($pphTer > 0)
        <tr>
          <td style="width:72%;">
            <div class="item-title">PPh 21 (TER)</div>
          </td>
          <td style="width:28%; text-align:right; font-weight:bold; color:#600000;">{{ $pphTerRupiah }}</td>
        </tr>
      @endif
      @if ($bpjsKesehatan > 0)
        <tr>
          <td>
            <div class="item-title">BPJS Kesehatan</div>
          </td>
          <td style="text-align:right; font-weight:bold; color:#600000;">{{ $bpjsKesehatanRupiah }}</td>
        </tr>
      @endif
      @if ($bpjsKetenagakerjaan > 0)
        <tr>
          <td>
            <div class="item-title">BPJS Ketenagakerjaan (JHT + JP)</div>
          </td>
          <td style="text-align:right; font-weight:bold; color:#600000;">{{ $bpjsKetenagakerjaanRupiah }}</td>
        </tr>
      @endif
      @if (!empty($bpjsLain) && $bpjsLain > 0)
        <tr>
          <td>
            <div class="item-title">BPJS Karyawan</div>
          </td>
          <td style="text-align:right; font-weight:bold; color:#600000;">{{ $bpjsLainRupiah }}</td>
        </tr>
      @endif
      @if ($dendaTelat > 0)
        <tr>
          <td>
            <div class="item-title">Denda Keterlambatan</div>
            @if ($telatKali > 0)
              <div class="item-sub">{{ $telatKali }} kali terlambat</div>
            @endif
          </td>
          <td style="text-align:right; font-weight:bold; color:#600000;">{{ $dendaTelatRupiah }}</td>
        </tr>
      @endif
      @if ($dendaAlpa > 0)
        <tr>
          <td>
            <div class="item-title">Denda Alpa</div>
            @if ($alpaHari > 0)
              <div class="item-sub">{{ $alpaHari }} hari alpa</div>
            @endif
          </td>
          <td style="text-align:right; font-weight:bold; color:#600000;">{{ $dendaAlpaRupiah }}</td>
        </tr>
      @endif
      @if (!empty($dendaLain) && $dendaLain > 0)
        <tr>
          <td>
            <div class="item-title">Denda</div>
          </td>
          <td style="text-align:right; font-weight:bold; color:#600000;">{{ $dendaLainRupiah }}</td>
        </tr>
      @endif
      @foreach ($daftarPotonganLain as $pt)
        <tr>
          <td>
            <div class="item-title">{{ $pt['nama'] }}</div>
          </td>
          <td style="text-align:right; font-weight:bold; color:#600000;">{{ $pt['rupiah'] }}</td>
        </tr>
      @endforeach
      <tr class="subtotal-row">
        <td style="color:#600000;">TOTAL POTONGAN</td>
        <td style="text-align:right; color:#600000;">{{ $totalPotonganRupiah }}</td>
      </tr>
    </table>
  </div>
@endif

<!-- CATATAN KAKI -->
<div class="footer-box">
  <table style="width:100%;">
    <tr>
      <td style="vertical-align:middle; font-size:6.5pt; color:#6b6f7e;">
        Dokumen ini dibuat oleh sistem HRIS Laksamana Muda.
      </td>
      <td style="vertical-align:middle; text-align:right; font-size:6.5pt; color:#8e91a0;">
        Dicetak: {{ $waktuCetak }}
      </td>
    </tr>
  </table>
</div>

</body>
</html>
