<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Alarm Dini Andon Keuangan &amp; Shift</title>
</head>
<body style="margin:0; padding:0; background-color:#f4f6f9; font-family: Arial, Helvetica, sans-serif; color:#1f2937;">
    @php
        $summary = $report['summary'] ?? [];
        $shiftVariances = $report['shift_variances'] ?? [];
        $missingClosings = $report['missing_shift_closings'] ?? [];
        $highRiskExpenses = $report['high_risk_expenses'] ?? [];
        $unprovenPayments = $report['unproven_non_cash_payments'] ?? [];
        $editedTransactions = $report['edited_transactions'] ?? [];
        $opnameMismatches = $report['opname_mismatches'] ?? [];
    @endphp
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f6f9; padding:24px 12px;">
        <tr>
            <td align="center">
                <table width="700" cellpadding="0" cellspacing="0" style="max-width:700px; width:100%; background:#ffffff; border-radius:10px; overflow:hidden; box-shadow:0 2px 8px rgba(0,0,0,0.06);">
                    <!-- Header -->
                    <tr>
                        <td style="background:#991b1b; color:#ffffff; padding:24px 28px;">
                            <div style="font-size:11px; text-transform:uppercase; letter-spacing:1px; color:#fecaca; font-weight:700;">Kaizen Andon System &bull; Exception Alert</div>
                            <h1 style="margin:6px 0 0; font-size:20px; font-weight:700;">Peringatan Dini Anomali Keuangan, Shift &amp; Stok</h1>
                            <p style="margin:6px 0 0; font-size:13px; color:#fee2e2;">
                                {{ $businessName }} &bull; Konsolidasi Seluruh Cabang &bull; {{ $report['formatted_date'] ?? ($report['date'] ?? '-') }}
                            </p>
                        </td>
                    </tr>

                    <!-- Ringkasan KPI -->
                    <tr>
                        <td style="padding:20px 28px 8px;">
                            <table width="100%" cellpadding="0" cellspacing="6">
                                <tr>
                                    <td width="33%" style="background:#fef2f2; border:1px solid #fecaca; border-radius:8px; padding:10px; text-align:center;">
                                        <div style="font-size:10px; color:#991b1b; text-transform:uppercase; font-weight:700;">Total Temuan</div>
                                        <div style="font-size:22px; font-weight:700; color:#dc2626; margin-top:4px;">{{ $summary['total_anomalies'] ?? 0 }}</div>
                                    </td>
                                    <td width="33%" style="background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:10px; text-align:center;">
                                        <div style="font-size:10px; color:#92400e; text-transform:uppercase; font-weight:700;">Shift &amp; Laci</div>
                                        <div style="font-size:22px; font-weight:700; color:#d97706; margin-top:4px;">{{ ($summary['shift_variances_count'] ?? 0) + ($summary['missing_shift_closings_count'] ?? 0) }}</div>
                                    </td>
                                    <td width="34%" style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:8px; padding:10px; text-align:center;">
                                        <div style="font-size:10px; color:#1e40af; text-transform:uppercase; font-weight:700;">Audit, Edit &amp; Opname</div>
                                        <div style="font-size:22px; font-weight:700; color:#1d4ed8; margin-top:4px;">{{ ($summary['high_risk_expenses_count'] ?? 0) + ($summary['unproven_non_cash_count'] ?? 0) + ($summary['edited_transactions_count'] ?? 0) + ($summary['opname_mismatches_count'] ?? 0) }}</div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    @if(!empty($shiftVariances))
                    <tr>
                        <td style="padding:12px 28px;">
                            <h3 style="margin:0 0 8px; font-size:14px; color:#991b1b;">1. Selisih Laci Kasir (Cash Over/Short) ({{ count($shiftVariances) }})</h3>
                            <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse; font-size:12px;">
                                <thead>
                                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; text-align:left;">
                                        <th>Cabang / Shift</th>
                                        <th>Kasir</th>
                                        <th align="right">Seharusnya</th>
                                        <th align="right">Aktual</th>
                                        <th align="right">Selisih</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($shiftVariances as $item)
                                    <tr style="border-bottom:1px solid #f1f5f9;">
                                        <td><strong>{{ $item['branch_name'] }}</strong><br><span style="color:#64748b;">Shift: {{ $item['shift_code'] }}</span></td>
                                        <td>{{ $item['cashier_name'] }}</td>
                                        <td align="right">Rp {{ number_format($item['expected_drawer_cash'], 0, ',', '.') }}</td>
                                        <td align="right">Rp {{ number_format($item['actual_cash_counted'], 0, ',', '.') }}</td>
                                        <td align="right" style="font-weight:700; color:{{ $item['variance'] < 0 ? '#dc2626' : '#d97706' }};">
                                            {{ $item['variance'] > 0 ? '+' : '' }}Rp {{ number_format($item['variance'], 0, ',', '.') }}
                                        </td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </td>
                    </tr>
                    @endif

                    @if(!empty($missingClosings))
                    <tr>
                        <td style="padding:12px 28px;">
                            <h3 style="margin:0 0 8px; font-size:14px; color:#92400e;">2. Cabang Belum Tutup Shift Meski Ada Aktivitas Tunai ({{ count($missingClosings) }})</h3>
                            <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse; font-size:12px;">
                                <thead>
                                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; text-align:left;">
                                        <th>Cabang</th>
                                        <th align="right">Transaksi Tunai</th>
                                        <th align="right">Pengeluaran Laci</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($missingClosings as $item)
                                    <tr style="border-bottom:1px solid #f1f5f9;">
                                        <td><strong>{{ $item['branch_name'] }}</strong></td>
                                        <td align="right">{{ $item['cash_tx_count'] }} nota</td>
                                        <td align="right">{{ $item['drawer_expense_count'] }} item</td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </td>
                    </tr>
                    @endif

                    @if(!empty($highRiskExpenses))
                    <tr>
                        <td style="padding:12px 28px;">
                            <h3 style="margin:0 0 8px; font-size:14px; color:#b91c1c;">3. Pengeluaran Jalur Merah — Tanpa Struk / &ge; Rp 300.000 ({{ count($highRiskExpenses) }})</h3>
                            <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse; font-size:12px;">
                                <thead>
                                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; text-align:left;">
                                        <th>Cabang / Kategori</th>
                                        <th>Keterangan</th>
                                        <th>Pemicu</th>
                                        <th align="right">Nominal</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($highRiskExpenses as $item)
                                    <tr style="border-bottom:1px solid #f1f5f9;">
                                        <td><strong>{{ $item['branch_name'] }}</strong><br><span style="color:#64748b;">{{ $item['category_name'] }} ({{ $item['cashier_name'] }})</span></td>
                                        <td>{{ \Illuminate\Support\Str::limit($item['description'], 60) }}</td>
                                        <td style="color:#b91c1c; font-weight:700;">{{ implode(', ', $item['reasons']) }}</td>
                                        <td align="right" style="font-weight:700;">Rp {{ number_format($item['amount'], 0, ',', '.') }}</td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </td>
                    </tr>
                    @endif

                    @if(!empty($unprovenPayments))
                    <tr>
                        <td style="padding:12px 28px;">
                            <h3 style="margin:0 0 8px; font-size:14px; color:#b91c1c;">4. Pelunasan Non-Tunai Tanpa Bukti Transfer WA ({{ count($unprovenPayments) }})</h3>
                            <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse; font-size:12px;">
                                <thead>
                                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; text-align:left;">
                                        <th>Nota / Cabang</th>
                                        <th>Pelanggan</th>
                                        <th>Metode / Kasir</th>
                                        <th align="right">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($unprovenPayments as $item)
                                    <tr style="border-bottom:1px solid #f1f5f9;">
                                        <td><strong>{{ $item['invoice_number'] }}</strong><br><span style="color:#64748b;">{{ $item['branch_name'] }}</span></td>
                                        <td>{{ $item['customer_name'] }}</td>
                                        <td>{{ $item['payment_method'] }} &bull; {{ $item['cashier_name'] }}</td>
                                        <td align="right" style="font-weight:700;">Rp {{ number_format($item['total_amount'], 0, ',', '.') }}</td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </td>
                    </tr>
                    @endif

                    @if(!empty($editedTransactions))
                    <tr>
                        <td style="padding:12px 28px;">
                            <h3 style="margin:0 0 8px; font-size:14px; color:#92400e;">5. Nota Diedit Hari Ini ({{ count($editedTransactions) }})</h3>
                            <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse; font-size:12px;">
                                <thead>
                                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; text-align:left;">
                                        <th>Nota / Cabang</th>
                                        <th>Editor</th>
                                        <th>Alasan</th>
                                        <th align="right">Perubahan Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($editedTransactions as $item)
                                    <tr style="border-bottom:1px solid #f1f5f9;">
                                        <td><strong>{{ $item['invoice_number'] }}</strong><br><span style="color:#64748b;">{{ $item['branch_name'] }} &bull; {{ $item['elapsed_label'] }}</span></td>
                                        <td>{{ $item['editor_name'] }} ({{ $item['editor_role'] }})</td>
                                        <td>{{ \Illuminate\Support\Str::limit($item['edit_reason'], 50) }}</td>
                                        <td align="right">
                                            Rp {{ number_format($item['before_total'], 0, ',', '.') }} &rarr; <strong>Rp {{ number_format($item['after_total'], 0, ',', '.') }}</strong>
                                        </td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </td>
                    </tr>
                    @endif

                    @if(!empty($opnameMismatches))
                    <tr>
                        <td style="padding:12px 28px;">
                            <h3 style="margin:0 0 8px; font-size:14px; color:#1e40af;">6. Selisih Stock Opname ({{ count($opnameMismatches) }})</h3>
                            <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse; font-size:12px;">
                                <thead>
                                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; text-align:left;">
                                        <th>Produk / Cabang</th>
                                        <th>Petugas</th>
                                        <th align="right">Selisih Qty</th>
                                        <th align="right">Estimasi Nilai</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($opnameMismatches as $item)
                                    <tr style="border-bottom:1px solid #f1f5f9;">
                                        <td><strong>{{ $item['product_name'] }}</strong><br><span style="color:#64748b;">{{ $item['branch_name'] }}</span></td>
                                        <td>{{ $item['cashier_name'] }}</td>
                                        <td align="right" style="font-weight:700; color:{{ $item['quantity'] < 0 ? '#dc2626' : '#059669' }};">
                                            {{ $item['quantity'] > 0 ? '+' : '' }}{{ $item['quantity'] }}
                                        </td>
                                        <td align="right">Rp {{ number_format($item['estimated_value'], 0, ',', '.') }}</td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </td>
                    </tr>
                    @endif

                    <!-- Footer -->
                    <tr>
                        <td style="background:#f8fafc; padding:16px 28px; font-size:12px; color:#64748b; border-top:1px solid #e2e8f0;">
                            Email ini dikirim otomatis oleh <strong>Kaizen Andon System</strong> hanya ketika ditemukan anomali (<em>exception-based</em>). Silakan tindak lanjuti melalui menu <strong>Audit Bukti Kasir</strong> atau <strong>Business Intelligence</strong> di panel Admin.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
