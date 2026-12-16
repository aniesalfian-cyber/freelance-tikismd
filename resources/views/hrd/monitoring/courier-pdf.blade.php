<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Aktivitas Kurir {{ $report['profile']['name'] }} - {{ $documentNumber }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #0f172a; margin: 16px; }
        .header-table { width: 100%; border-bottom: 2px solid #0e1e36; padding-bottom: 8px; margin-bottom: 10px; }
        .company-name { font-size: 13px; font-weight: bold; color: #0e1e36; text-transform: uppercase; }
        .company-sub { font-size: 8.5px; color: #475569; }
        .doc-meta { text-align: right; font-size: 8.5px; color: #334155; }
        .report-title { text-align: center; font-size: 12.5px; font-weight: bold; text-transform: uppercase; color: #0e1e36; margin: 6px 0 2px; }
        .report-period { text-align: center; font-size: 9px; color: #475569; margin-bottom: 10px; }
        .profile-box { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .profile-box td { border: 1px solid #cbd5e1; padding: 5px 8px; background: #f8fafc; font-size: 9px; }
        .summary-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .summary-table td { border: 1px solid #cbd5e1; background: #ffffff; padding: 5px 8px; }
        .summary-label { font-size: 7.5px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .summary-val { font-size: 11px; font-weight: bold; color: #0e1e36; margin-top: 2px; }
        .map-section { border: 1px solid #cbd5e1; padding: 6px; background: #ffffff; margin-bottom: 10px; text-align: center; }
        .map-caption { font-size: 8.5px; font-weight: bold; color: #0e1e36; text-align: left; margin-bottom: 4px; text-transform: uppercase; }
        .map-img { width: 100%; height: auto; border: 1px solid #e2e8f0; }
        .data-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .data-table th { background: #0e1e36; color: #ffffff; border: 1px solid #0e1e36; padding: 5px 5px; font-size: 8px; text-transform: uppercase; }
        .data-table td { border: 1px solid #cbd5e1; padding: 4px 5px; font-size: 8.5px; }
        .zebra { background: #f8fafc; }
        .total-row td { background: #f1f5f9; font-weight: bold; border-top: 1.5px solid #0e1e36; font-size: 9px; }
        .sig-table { width: 100%; margin-top: 18px; text-align: center; font-size: 9px; }
        .sig-line { border-top: 1px solid #334155; display: inline-block; padding-top: 3px; width: 145px; font-weight: bold; margin-top: 42px; }
    </style>
</head>
<body>
@php
    $p = $report['profile'];
    $s = $report['summary'];
@endphp

    <table class="header-table">
        <tr>
            <td>
                <div class="company-name">{{ $company['name'] }}</div>
                <div class="company-sub">{{ $company['address'] }} | {{ $company['contact'] }}</div>
            </td>
            <td class="doc-meta">
                <div><strong>{{ $documentNumber }}</strong></div>
                <div>Dicetak: {{ $report['printed_at'] }}</div>
            </td>
        </tr>
    </table>

    <div class="report-title">LAPORAN DETAIL AKTIVITAS & RUTE KURIR</div>
    <div class="report-period">Periode: {{ $p['period_label'] }}</div>

    <!-- 1. Profil Karyawan -->
    <table class="profile-box">
        <tr>
            <td width="50%">
                <strong>Nama Karyawan:</strong> {{ $p['name'] }}<br>
                <strong>ID / NIK:</strong> {{ $p['nik'] }} (ID #{{ $p['id'] }})
            </td>
            <td width="50%">
                <strong>Divisi / Armada:</strong> {{ $p['specialization'] }} ({{ $p['vehicle_name'] }})<br>
                <strong>Role / No. HP:</strong> {{ $p['role_label'] }} | {{ $p['phone'] }}
            </td>
        </tr>
    </table>

    @php($isDeliveryMode = ($p['mode'] ?? 'pickup') === 'delivery')
    <!-- Ringkasan Total -->
    <table class="summary-table">
        <tr>
            <td>
                <div class="summary-label">Total Jarak Tempuh</div>
                <div class="summary-val">{{ number_format($s['total_distance_km'], 2) }} km</div>
            </td>
            <td>
                <div class="summary-label">{{ $isDeliveryMode ? 'Waktu Bergerak' : 'Total Waktu Tempuh' }}</div>
                <div class="summary-val">{{ $s['total_travel_formatted'] }}</div>
            </td>
            <td>
                <div class="summary-label">{{ $isDeliveryMode ? 'Waktu Berhenti' : 'Total Durasi Lokasi' }}</div>
                <div class="summary-val">{{ $s['total_dwell_formatted'] }}</div>
            </td>
            <td>
                <div class="summary-label">Rata-Rata Kecepatan</div>
                <div class="summary-val">{{ number_format($s['avg_speed_kmh'] ?? 0, 1) }} km/j</div>
            </td>
            <td>
                <div class="summary-label">{{ $isDeliveryMode ? 'Penghentian / Tugas' : 'Kunjungan / Tugas Selesai' }}</div>
                <div class="summary-val">{{ $s['total_visits'] }} titik / {{ $s['completed_tasks'] }} dari {{ $s['total_tasks'] }}</div>
            </td>
        </tr>
    </table>

    @if(!empty($report['daily_summaries']))
        <table class="data-table" style="margin-bottom: 10px;">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th style="text-align:center;">Absensi Hadir</th>
                    <th style="text-align:center;">Checkout Kantor Pusat</th>
                    <th style="text-align:center;">Persiapan Kantor</th>
                    <th style="text-align:center;">{{ $isDeliveryMode ? 'Penghentian' : 'Kunjungan' }}</th>
                    <th style="text-align:right;">Jarak</th>
                    <th style="text-align:right;">Waktu Tempuh</th>
                    <th style="text-align:right;">Kecepatan</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['daily_summaries'] as $ds)
                    <tr>
                        <td>{{ $ds['date_label'] }}</td>
                        <td style="text-align:center;">{{ $ds['check_in'] }}</td>
                        <td style="text-align:center;">{{ $ds['office_checkout'] }}</td>
                        <td style="text-align:center;">{{ $ds['office_prep_formatted'] ?? '-' }}</td>
                        <td style="text-align:center;">{{ $ds['visits'] }}</td>
                        <td style="text-align:right;">{{ number_format($ds['distance_km'], 2) }} km</td>
                        <td style="text-align:right;">{{ $ds['travel_formatted'] }}</td>
                        <td style="text-align:right;">{{ number_format($ds['avg_speed_kmh'] ?? 0, 1) }} km/j</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <!-- 2. Peta Rute Karyawan -->
    @if(!empty($routeMapDataUri))
        <div class="map-section">
            <div class="map-caption">Peta Rute Perjalanan Karyawan (K: Kantor Utama, 1..N: Urutan Kunjungan Gerai / Corporate)</div>
            <img src="{{ $routeMapDataUri }}" alt="Peta Rute {{ $p['name'] }}" class="map-img">
        </div>
    @endif

    <!-- 3, 4, & 5. Tabel Kronologis Aktivitas, Jarak Tempuh, dan Waktu Tempuh -->
    <table class="data-table">
        <thead>
            <tr>
                <th width="4%" style="text-align:center;">No</th>
                <th width="11%">Tanggal</th>
                <th width="23%">Gerai / Corporate & Tugas</th>
                <th width="14%">Berangkat Dari</th>
                <th width="9%" style="text-align:center;">Check-In</th>
                <th width="9%" style="text-align:center;">Check-Out</th>
                <th width="9%" style="text-align:right;">Jarak</th>
                <th width="10%" style="text-align:right;">Waktu Tempuh</th>
                <th width="11%">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['activities'] as $idx => $act)
                <tr class="{{ $idx % 2 === 1 ? 'zebra' : '' }}">
                    <td style="text-align:center; font-weight:bold;">{{ $act['seq'] }}</td>
                    <td>{{ $act['date_label'] }}</td>
                    <td>
                        <strong>{{ $act['outlet_name'] }}</strong><br>
                        <span style="color:#475569;">{{ $act['task_title'] }}</span>
                    </td>
                    <td>{{ $act['origin_name'] }}</td>
                    <td style="text-align:center;">{{ $act['checkin_time'] }}</td>
                    <td style="text-align:center;">{{ $act['checkout_time'] }}</td>
                    <td style="text-align:right;">{{ number_format($act['distance_km'], 2) }} km</td>
                    <td style="text-align:right;">{{ $act['travel_label'] }}</td>
                    <td>{{ $act['status_label'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="9" style="text-align:center; padding: 12px;">Tidak ada catatan aktivitas atau penugasan pada periode ini.</td>
                </tr>
            @endforelse
            @if(!empty($report['activities']))
                <tr class="total-row">
                    <td colspan="6" style="text-align:right;">TOTAL JARAK & WAKTU TEMPUH</td>
                    <td style="text-align:right;">{{ number_format($s['total_distance_km'], 2) }} km</td>
                    <td style="text-align:right;">{{ $s['total_travel_formatted'] }}</td>
                    <td></td>
                </tr>
            @endif
        </tbody>
    </table>

    <table class="sig-table">
        <tr>
            <td>
                <div>Dipersiapkan Oleh,</div>
                <div class="sig-line">Supervisor Operasional</div>
            </td>
            <td>
                <div>Diverifikasi Oleh,</div>
                <div class="sig-line">HRD Manager HSM</div>
            </td>
            <td>
                <div>Diketahui Oleh,</div>
                <div class="sig-line">{{ $p['name'] }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
