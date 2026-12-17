<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Performa Kurir Delivery TIKI - {{ $docNumber }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #0f172a; margin: 16px; }
        .header-table { width: 100%; border-bottom: 2px solid #0e1e36; padding-bottom: 8px; margin-bottom: 10px; }
        .company-name { font-size: 14px; font-weight: bold; color: #0e1e36; text-transform: uppercase; }
        .company-sub { font-size: 8.5px; color: #475569; }
        .doc-meta { text-align: right; font-size: 8.5px; color: #334155; }
        .report-title { text-align: center; font-size: 12.5px; font-weight: bold; text-transform: uppercase; color: #0e1e36; margin: 6px 0 2px; }
        .report-period { text-align: center; font-size: 9px; color: #475569; margin-bottom: 10px; }
        .summary-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .summary-table td { border: 1px solid #cbd5e1; background: #f8fafc; padding: 5px 8px; }
        .summary-label { font-size: 7.5px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .summary-val { font-size: 11px; font-weight: bold; color: #0e1e36; margin-top: 2px; }
        .data-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .data-table th { background: #0e1e36; color: #ffffff; border: 1px solid #0e1e36; padding: 5px 6px; font-size: 8px; text-transform: uppercase; }
        .data-table td { border: 1px solid #cbd5e1; padding: 4px 6px; font-size: 8.5px; }
        .zebra { background: #f1f5f9; }
        .sig-table { width: 100%; margin-top: 18px; text-align: center; font-size: 9px; }
        .sig-line { border-top: 1px solid #334155; display: inline-block; padding-top: 3px; width: 150px; font-weight: bold; margin-top: 44px; }
    </style>
</head>
<body>
    @php($s = $data['summary'])

    <table class="header-table">
        <tr>
            <td>
                <div class="company-name">{{ $company['name'] }}</div>
                <div class="company-sub">{{ $company['address'] }} | {{ $company['contact'] }}</div>
            </td>
            <td class="doc-meta">
                <div><strong>{{ $docNumber }}</strong></div>
                <div>Dicetak: {{ $printedAt }}</div>
            </td>
        </tr>
    </table>

    <div class="report-title">LAPORAN PERFORMA KURIR DELIVERY BERDASARKAN DATA APLIKASI TIKI</div>
    <div class="report-period">Periode DRS: {{ $data['period_label'] }}</div>

    <table class="summary-table">
        <tr>
            <td>
                <div class="summary-label">Total DRS</div>
                <div class="summary-val">{{ number_format($s['total_drs']) }} lembar ({{ $s['total_couriers'] }} kurir)</div>
            </td>
            <td>
                <div class="summary-label">Total Resi</div>
                <div class="summary-val">{{ number_format($s['total_resi']) }} resi</div>
            </td>
            <td>
                <div class="summary-label">Terkirim (POD)</div>
                <div class="summary-val">{{ number_format($s['total_pod']) }} ({{ number_format($s['success_rate'], 1) }}%)</div>
            </td>
            <td>
                <div class="summary-label">Exception (DEX)</div>
                <div class="summary-val">{{ number_format($s['total_dex']) }} resi</div>
            </td>
            <td>
                <div class="summary-label">Berat &amp; Nilai COD/DFOD</div>
                <div class="summary-val">{{ number_format($s['total_actual_weight'], 1) }} kg / Rp {{ number_format($s['total_cod_value'] + $s['total_dfod_value'], 0, ',', '.') }}</div>
            </td>
        </tr>
    </table>

    <table class="data-table">
        <thead>
            <tr>
                <th width="4%" style="text-align:center;">Rank</th>
                <th width="20%">Nama Kurir</th>
                <th width="12%" style="text-align:center;">Kode TIKI</th>
                <th width="9%" style="text-align:center;">DRS / Hari</th>
                <th width="8%" style="text-align:center;">Total Resi</th>
                <th width="7%" style="text-align:center;">POD</th>
                <th width="7%" style="text-align:center;">DEX</th>
                <th width="9%" style="text-align:center;">Rasio POD</th>
                <th width="10%" style="text-align:right;">Berat Act</th>
                <th width="14%" style="text-align:center;">Kecepatan / Grade</th>
            </tr>
        </thead>
        <tbody>
            @forelse($data['leaderboard'] as $idx => $row)
                <tr class="{{ $idx % 2 === 1 ? 'zebra' : '' }}">
                    <td style="text-align:center; font-weight:bold;">{{ $idx + 1 }}</td>
                    <td><strong>{{ $row['display_name'] }}</strong><br><span style="color:#475569;">TIKI: {{ $row['tiki_courier_name'] }}</span></td>
                    <td style="text-align:center;">{{ $row['tiki_courier_code'] }}</td>
                    <td style="text-align:center;">{{ $row['drs_count'] }} / {{ $row['active_days'] }}h</td>
                    <td style="text-align:center; font-weight:bold;">{{ number_format($row['total_resi']) }}</td>
                    <td style="text-align:center; font-weight:bold; color:#047857;">{{ number_format($row['pod_count']) }}</td>
                    <td style="text-align:center; font-weight:bold; color:#b91c1c;">{{ number_format($row['dex_count']) }}</td>
                    <td style="text-align:center; font-weight:bold;">{{ number_format($row['success_rate'], 1) }}%</td>
                    <td style="text-align:right;">{{ number_format($row['total_actual_weight'], 1) }} kg</td>
                    <td style="text-align:center;">
                        {{ $row['pod_per_hour'] > 0 ? $row['pod_per_hour'].' resi/jam' : '-' }} (Grade {{ $row['grade'] }})
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="10" style="text-align:center; padding: 14px;">Belum ada data DRS aplikasi TIKI pada periode ini.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <table class="sig-table">
        <tr>
            <td width="50%"></td>
            <td width="50%">
                <div>Samarinda, {{ now()->translatedFormat('d F Y') }}</div>
                <div style="font-weight:bold;">Mengetahui, Admin HRD / Operasional</div>
                <div class="sig-line">( ............................................ )</div>
            </td>
        </tr>
    </table>
</body>
</html>
