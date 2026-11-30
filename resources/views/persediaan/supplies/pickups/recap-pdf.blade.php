<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Lampiran Rekap Barang Keluar</title>
    <style>
        @page { margin: 36pt; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #111827; }
        .report-header { text-align: center; margin-bottom: 18px; }
        h1 { font-size: 15pt; margin: 6px 0; }
        p { margin: 4px 0; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #64748b; padding: 6px; vertical-align: top; }
        th { background: #e2e8f0; text-align: left; }
        .muted { color: #475569; font-size: 9pt; }
        .empty { text-align: center; }
    </style>
</head>
<body>
    <div class="report-header">
        <p>Pengadilan Tinggi Agama Papua Barat</p>
        <h1>Lampiran Rekap Barang Keluar</h1>
        <p>Periode {{ \Carbon\Carbon::parse($filters['from'])->format('d/m/Y') }} s.d. {{ \Carbon\Carbon::parse($filters['to'])->format('d/m/Y') }}</p>
        @if(($filters['search'] ?? '') !== '')
            <p>Kata kunci: {{ $filters['search'] }}</p>
        @endif
    </div>
    <table>
        <thead>
            <tr>
                <th style="width: 6%">No.</th>
                <th style="width: 46%">Barang</th>
                <th style="width: 21%">Total keluar</th>
                <th style="width: 27%">Sisa stok saat dicetak</th>
            </tr>
        </thead>
        <tbody>
            @forelse($summary as $row)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>
                        {{ $row['name'] }}
                        @if(optional($row['item'])->code)
                            <div class="muted">{{ $row['item']->code }}</div>
                        @endif
                    </td>
                    <td>
                        @foreach($row['totals'] as $unit => $quantity)
                            <div>{{ number_format($quantity, 0, ',', '.') }} {{ $unit }}</div>
                        @endforeach
                    </td>
                    <td>
                        @if($row['item'])
                            {{ $row['item']->stock_label }}
                            @if($row['item']->has_unit_stock)
                                <div class="muted">Stok satuan: {{ $row['item']->unit_stock_label }}</div>
                            @endif
                        @else
                            <span class="muted">Tidak tersedia</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="empty">Tidak ada pengambilan barang yang sesuai dengan filter.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
