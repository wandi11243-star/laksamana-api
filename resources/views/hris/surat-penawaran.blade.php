<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 42mm 25mm 30mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 11pt; line-height: 1.65; color: #222; }
        .header { border-bottom: 2px solid #333; padding-bottom: 12px; margin-bottom: 30px; }
        .brand { font-size: 19pt; font-weight: bold; }
        .muted { color: #555; }
        .date { text-align: right; margin: 24px 0; }
        .body p { margin: 12px 0; }
        .signature { margin-top: 48px; }
    </style>
</head>
<body>
    <div class="header"><div class="brand">Laksamana Muda</div><div class="muted">Coffee &amp; Live Space, Pekanbaru</div></div>
    <div class="date">Pekanbaru, {{ $tanggalSurat }}</div>
    <div>Kepada Yth.<br><strong>{{ $nama }}</strong></div>
    <div class="body">
        <p>Dengan senang hati kami menawarkan kepada Anda posisi <strong>{{ $posisi }}</strong> di divisi {{ $divisi }}, sebagai {{ $jenis }}.</p>
        <p>{{ ucfirst($gaji) }}, dengan tanggal mulai kerja {{ $tanggalMulai }}.</p>
        @if ($catatan !== '')<p>Catatan: {{ $catatan }}</p>@endif
        <p>Mohon konfirmasi penerimaan tawaran ini melalui WhatsApp. Terima kasih.</p>
    </div>
    <div class="signature">Hormat kami,<br><br><br><strong>HR Laksamana Muda</strong></div>
</body>
</html>
