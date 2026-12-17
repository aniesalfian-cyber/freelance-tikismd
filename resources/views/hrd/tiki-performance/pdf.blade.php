<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Performa Delivery Aplikasi TIKI</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; margin: 16px; }
        .hdr { border-bottom: 2px solid #ea580c; padding-bottom: 8px; margin-bottom: 10px; }
        .hdr-title { font-size: 14px; font-weight: bold; color: #0e1e36; }
        .hdr-sub { font-size: 9px; color: #475569; margin-top: 2px; }
        .summary-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .summary-table td { border: 1px solid #cbd5e1; padding: 5px 8px; background: #f8fafc; }
        .summary-lbl { font-size: 7.5px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .summary-val { font-size: 11px; font-weight: bold; color: #0e1e36; margin-top: 2px; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th { background: #0e1e36; color: #ffffff; text-align: left; padding: 5px 6px; font-size: 8px; }
        table.data td { border: 1px solid #cbd5e1; padding: 5px 6px; }
        table.data tr:nth-child(even) td { background: #f8fafc; }
        .right { text-align: right; }
        .center { text-align: center; }
        .footer { margin-top: 10px; font-size: 8px; color: #64748b; }
    </style>
</head>
<body>
    <div class="hdr">
        <div class="hdr-title">LAPORAN PERFORMA KINERJA KURIR DELIVERY (DATA APLIKASI TIKI)</div>
        <div class="hdr-sub">
            {{ $company['name'] ?: 'PT. Hubungan Saudara Mulia (TIKISMD)' }} &bull;
            Periode DRS: {{ $from->translatedFormat('d M Y') }} s/d {{ $to->translatedFormat('d M Y') }} &bull;
            Dok: {{ $documentNumber }}
        </div>
    </div>

    <table class="summary-table">
        <tr>
            <td>
                <div class="summary-lbl">Total Lembar DRS</div>
                <div class="summary-val">{{ $summary['total_drs'] }} DRS ({{ $summary['total_couriers'] }} Kurir)</div>
            </td>
            <td>
                <div class="summary-lbl">Total Resi</div>
                <div class="summary-val">{{ number_format($summary['total_awb']) }} Resi</div>
            </td>
            <td>
                <div class="summary-lbl">Sukses POD / Rate</div>
                <div class="summary-val">{{ number_format($summary['total_pod']) }} ({{ number_format($summary['overall_pod_rate'], 2) }}%)</div>
            </td>
            <td>
                <div class="summary-lbl">Kendala DEX</div>
                <div class="summary-val">{{ number_format($summary['total_dex']) }} Resi</div>
            </td>
            <td>
                <div class="summary-lbl">Total Berat / Pace Rata2</div>
                <div class="summary-val">{{ number_format($summary['total_weight_kg'], 1) }} kg / {{ number_format($summary['avg_awb_per_hour'], 1) }} resi/jam</div>
            </td>
        </tr>
    </table>

    <table class="data">
        <thead>
            <tr>
                <th width="4%" class="center">No</th>
                <th width="20%">Nama Kurir</th>
                <th width="12%">Kode TIKI</th>
                <th width="6%" class="center">DRS</th>
                <th width="8%" class="right">Total Resi</th>
                <th width="8%" class="right">POD</th>
                <th width="8%" class="right">DEX</th>
                <th width="9%" class="right">POD Rate</th>
                <th width="9%" class="right">Berat (kg)</th>
                <th width="9%" class="right">Pace</th>
                <th width="7%" class="center">Grade</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rankings as $idx => $r)
                <tr>
                    <td class="center">{{ $idx + 1 }}</td>
                    <td><strong>{{ $r['display_name'] }}</strong></td>
                    <td>{{ $r['tiki_courier_code'] ?: $r['tiki_courier_name'] }}</td>
                    <td class="center">{{ $r['drs_count'] }}</td>
                    <td class="right">{{ number_format($r['total_awb']) }}</td>
                    <td class="right">{{ number_format($r['pod_count']) }}</td>
                    <td class="right">{{ number_format($r['dex_count']) }}</td>
                    <td class="right"><strong>{{ number_format($r['pod_rate'], 2) }}%</strong></td>
                    <td class="right">{{ number_format($r['total_chargeable_weight'], 1) }}</td>
                    <td class="right">{{ number_format($r['avg_awb_per_hour'], 1) }}/j</td>
                    <td class="center"><strong>{{ $r['grade'] }}</strong></td>
                </tr>
            @empty
                <tr>
                    <td colspan="11" class="center">Belum ada data TIKI DRS pada periode ini.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">
        Dicetak pukul {{ now()->format('d/m/Y H:i') }} WITA &bull; {{ $company['address'] ?? '' }}
    </div>
</body>
</html>
