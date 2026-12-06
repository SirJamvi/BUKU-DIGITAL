<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Retensi Pelanggan</title>
</head>
<body style="margin:0; padding:0; background-color:#f4f6f9; font-family: Arial, Helvetica, sans-serif; color:#1f2937;">
    @php
        $summary = $analysis['summary'] ?? [];
        $customers = $analysis['customers'] ?? [];
    @endphp
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f6f9; padding:24px 12px;">
        <tr>
            <td align="center">
                <table width="680" cellpadding="0" cellspacing="0" style="max-width:680px; width:100%; background:#ffffff; border-radius:10px; overflow:hidden; box-shadow:0 2px 8px rgba(0,0,0,0.06);">
                    <!-- Header -->
                    <tr>
                        <td style="background:#1e3a8a; color:#ffffff; padding:24px 28px;">
                            <h1 style="margin:0; font-size:20px; font-weight:700;">Laporan Pelanggan Jarang Transaksi &amp; Mulai Berhenti</h1>
                            <p style="margin:6px 0 0; font-size:13px; color:#dbeafe;">
                                {{ $businessName }} &bull; Konsolidasi Seluruh Cabang &bull; {{ now()->translatedFormat('d F Y') }}
                            </p>
                        </td>
                    </tr>

                    <!-- KPI Summary -->
                    <tr>
                        <td style="padding:20px 28px 8px;">
                            <table width="100%" cellpadding="0" cellspacing="8">
                                <tr>
                                    <td width="33%" style="background:#fef2f2; border:1px solid #fecaca; border-radius:8px; padding:12px; text-align:center;">
                                        <div style="font-size:11px; color:#991b1b; text-transform:uppercase; font-weight:700;">Mulai Berhenti</div>
                                        <div style="font-size:24px; font-weight:700; color:#dc2626; margin-top:4px;">{{ $summary['mulai_berhenti_count'] ?? 0 }}</div>
                                    </td>
                                    <td width="33%" style="background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:12px; text-align:center;">
                                        <div style="font-size:11px; color:#92400e; text-transform:uppercase; font-weight:700;">Jarang Transaksi</div>
                                        <div style="font-size:24px; font-weight:700; color:#d97706; margin-top:4px;">{{ $summary['jarang_transaksi_count'] ?? 0 }}</div>
                                    </td>
                                    <td width="34%" style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:8px; padding:12px; text-align:center;">
                                        <div style="font-size:11px; color:#1e40af; text-transform:uppercase; font-weight:700;">Rata-rata Nilai Order Berisiko</div>
                                        <div style="font-size:18px; font-weight:700; color:#1d4ed8; margin-top:6px;">Rp {{ number_format((float) ($summary['potential_revenue_at_risk'] ?? 0), 0, ',', '.') }}</div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Gemini AI Insights -->
                    <tr>
                        <td style="padding:12px 28px;">
                            <div style="background:#f8fafc; border-left:4px solid #2563eb; border-radius:6px; padding:16px;">
                                <div style="font-size:13px; font-weight:700; color:#1e3a8a; margin-bottom:8px;">
                                    Ringkasan &amp; Rekomendasi AI ({{ ($aiInsights['source'] ?? 'system') === 'gemini' ? 'Gemini AI' : 'Analisis Sistem' }})
                                </div>
                                <p style="margin:0 0 10px; font-size:14px; line-height:1.5; color:#334155;">
                                    {{ $aiInsights['ringkasan_eksekutif'] ?? '-' }}
                                </p>

                                @if(!empty($aiInsights['pola_terdeteksi']))
                                    <div style="font-size:12px; font-weight:700; color:#475569; margin-top:10px;">Pola Terdeteksi:</div>
                                    <ul style="margin:4px 0 8px 18px; padding:0; font-size:13px; color:#334155; line-height:1.5;">
                                        @foreach($aiInsights['pola_terdeteksi'] as $pola)
                                            <li>{{ $pola }}</li>
                                        @endforeach
                                    </ul>
                                @endif

                                @if(!empty($aiInsights['rekomendasi_strategi']))
                                    <div style="font-size:12px; font-weight:700; color:#475569; margin-top:10px;">Rekomendasi Tindak Lanjut:</div>
                                    <ul style="margin:4px 0 0 18px; padding:0; font-size:13px; color:#334155; line-height:1.5;">
                                        @foreach($aiInsights['rekomendasi_strategi'] as $rekomendasi)
                                            <li>{{ $rekomendasi }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        </td>
                    </tr>

                    <!-- Customer List Table -->
                    <tr>
                        <td style="padding:12px 28px 24px;">
                            <h3 style="margin:0 0 10px; font-size:15px; color:#111827;">Daftar Pelanggan Prioritas ({{ count($customers) }})</h3>
                            <table width="100%" cellpadding="8" cellspacing="0" style="border-collapse:collapse; font-size:12px;">
                                <thead>
                                    <tr style="background:#f1f5f9; color:#334155; text-align:left;">
                                        <th style="border-bottom:2px solid #cbd5e1;">Pelanggan</th>
                                        <th style="border-bottom:2px solid #cbd5e1;">Cabang</th>
                                        <th style="border-bottom:2px solid #cbd5e1;">Terakhir Order</th>
                                        <th style="border-bottom:2px solid #cbd5e1;">Siklus Biasa</th>
                                        <th style="border-bottom:2px solid #cbd5e1; text-align:right;">Total Belanja</th>
                                        <th style="border-bottom:2px solid #cbd5e1; text-align:center;">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse(array_slice($customers, 0, 25) as $cust)
                                        <tr>
                                            <td style="border-bottom:1px solid #e2e8f0;">
                                                <strong>{{ $cust['name'] }}</strong><br>
                                                <span style="color:#64748b;">{{ $cust['phone'] ?: ($cust['email'] ?: '-') }}</span>
                                            </td>
                                            <td style="border-bottom:1px solid #e2e8f0;">{{ implode(', ', $cust['branches']) }}</td>
                                            <td style="border-bottom:1px solid #e2e8f0;">
                                                {{ $cust['last_tx_date'] }}<br>
                                                <span style="color:#dc2626; font-weight:600;">{{ $cust['days_since_last'] }} hari lalu</span>
                                            </td>
                                            <td style="border-bottom:1px solid #e2e8f0;">
                                                {{ $cust['avg_interval_days'] !== null ? 'Tiap ~' . $cust['avg_interval_days'] . ' hari' : 'Baru 1x transaksi' }}
                                            </td>
                                            <td style="border-bottom:1px solid #e2e8f0; text-align:right;">
                                                Rp {{ number_format((float) $cust['total_spent'], 0, ',', '.') }}
                                            </td>
                                            <td style="border-bottom:1px solid #e2e8f0; text-align:center;">
                                                @if($cust['risk_level'] === 'mulai_berhenti')
                                                    <span style="display:inline-block; background:#fee2e2; color:#b91c1c; padding:3px 8px; border-radius:12px; font-weight:700;">Mulai Berhenti</span>
                                                @else
                                                    <span style="display:inline-block; background:#fef3c7; color:#b45309; padding:3px 8px; border-radius:12px; font-weight:700;">Jarang</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="6" style="text-align:center; padding:16px; color:#64748b;">
                                                Tidak ada pelanggan yang terdeteksi berisiko minggu ini.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                            @if(count($customers) > 25)
                                <p style="margin:10px 0 0; font-size:12px; color:#64748b;">
                                    Menampilkan 25 pelanggan teratas dari total {{ count($customers) }} pelanggan berisiko. Lihat daftar lengkap di halaman Manajemen Pelanggan pada dashboard Admin.
                                </p>
                            @endif
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background:#f8fafc; padding:14px 28px; font-size:11px; color:#64748b; text-align:center; border-top:1px solid #e2e8f0;">
                            Email ini dikirim otomatis oleh sistem {{ config('app.name') }}.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
