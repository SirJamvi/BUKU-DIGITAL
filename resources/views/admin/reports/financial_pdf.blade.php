<!DOCTYPE html>
<html>
<head>
    <title>Laporan Keuangan</title>
    <style>
        body { font-family: 'sans-serif'; font-size: 12px; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        th, td { border: 1px solid #dddddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
        h1, h4 { text-align: center; }
        .summary { display: table; width: 100%; margin-bottom: 20px; }
        .summary-item { display: table-cell; width: 25%; text-align: center; border: 1px solid #eee; padding: 10px; }
        .text-end { text-align: right; }
        .text-success { color: green; }
        .text-danger { color: red; }
    </style>
</head>
<body>
    <h1>Laporan Keuangan</h1>

    {{-- ======================= BAGIAN YANG DIPERBAIKI ======================= --}}
    @if (isset($reportData['filters']['start_date']) && !empty($reportData['filters']['start_date']))
        <h4>Periode: {{ \Carbon\Carbon::parse($reportData['filters']['start_date'])->isoFormat('D MMM YYYY') }} - {{ \Carbon\Carbon::parse($reportData['filters']['end_date'])->isoFormat('D MMM YYYY') }}</h4>
    @else
        <h4>Periode: Semua Waktu</h4>
    @endif
    {{-- ====================================================================== --}}

    @if (!empty($reportData['missing_cogs_count']) && $reportData['missing_cogs_count'] > 0)
    <div style="background-color: #fff3cd; color: #856404; border: 1px solid #ffeeba; padding: 10px; margin-bottom: 15px; border-radius: 4px; font-size: 11px;">
        <strong>PERINGATAN AUDIT HPP:</strong> Terdapat {{ number_format($reportData['missing_cogs_count']) }} baris transaksi (Total Omset: Rp {{ number_format($reportData['missing_cogs_revenue'], 0, ',', '.') }}) tanpa snapshot HPP tersimpan. Menggunakan estimasi HPP master.
    </div>
    @endif

    <div class="summary">
        <div class="summary-item" style="width: 20%;">
            <p>Total Pemasukan</p>
            <strong>Rp {{ number_format($reportData['total_income'] ?? 0, 0, ',', '.') }}</strong>
        </div>
        <div class="summary-item" style="width: 20%;">
            <p>Total HPP (COGS)</p>
            <strong>Rp {{ number_format($reportData['total_cogs'] ?? 0, 0, ',', '.') }}</strong>
        </div>
        <div class="summary-item" style="width: 20%;">
            <p>Keuntungan Kotor</p>
            <strong>Rp {{ number_format($reportData['total_gross_profit'] ?? 0, 0, ',', '.') }}</strong>
        </div>
        <div class="summary-item" style="width: 20%;">
            <p>Beban Operasional</p>
            <strong>Rp {{ number_format($reportData['total_expense'] ?? 0, 0, ',', '.') }}</strong>
        </div>
        <div class="summary-item" style="width: 20%;">
            <p>Laba Bersih Operasional</p>
            <strong>Rp {{ number_format($reportData['net_profit'] ?? 0, 0, ',', '.') }}</strong>
        </div>
    </div>

    @php
        $recon = $reportData['reconciliation'] ?? null;
    @endphp

    @if (!empty($reportData['balances']))
    <h4 style="text-align: left; margin-bottom: 6px;">Uang Es Bersih per Metode Pembayaran (Periode Ini)</h4>
    <table style="margin-top: 0; margin-bottom: 16px;">
        <thead>
            <tr>
                <th>Metode Pembayaran</th>
                <th class="text-end">Uang Masuk</th>
                <th class="text-end">Pengeluaran Riil</th>
                <th class="text-end">Saldo Bersih Periode</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($reportData['balances'] as $bal)
            <tr>
                <td>
                    <strong>{{ $bal['name'] }}</strong>
                    @if (($bal['slug'] ?? '') === 'cash' && isset($bal['drawer_balance']) && isset($bal['owner_held_balance']))
                        <br><small style="color: #555;">Laci Kasir: Rp {{ number_format($bal['drawer_balance'], 0, ',', '.') }} | Disimpan Owner: Rp {{ number_format($bal['owner_held_balance'], 0, ',', '.') }}</small>
                    @endif
                </td>
                <td class="text-end text-success">+ Rp {{ number_format($bal['income'] ?? 0, 0, ',', '.') }}</td>
                <td class="text-end text-danger">- Rp {{ number_format($bal['expense'] ?? 0, 0, ',', '.') }}</td>
                <td class="text-end"><strong>Rp {{ number_format($bal['balance'] ?? 0, 0, ',', '.') }}</strong></td>
            </tr>
            @endforeach
            @if ($recon)
            <tr style="background-color: #eef6ff;">
                <td colspan="3"><strong>Total Gabungan Uang Es (Cash + Dana + Bank)</strong></td>
                <td class="text-end"><strong>Rp {{ number_format($recon['total_payment_balances'], 0, ',', '.') }}</strong></td>
            </tr>
            @endif
        </tbody>
    </table>
    @endif

    @if ($recon)
    <h4 style="text-align: left; margin-bottom: 6px;">Rekonsiliasi Laba Bersih Operasional vs Total Uang Es</h4>
    <table style="margin-top: 0; margin-bottom: 16px;">
        <tbody>
            <tr>
                <td><strong>Laba Bersih Operasional Cabang</strong></td>
                <td class="text-end"><strong>Rp {{ number_format($recon['net_profit'], 0, ',', '.') }}</strong></td>
            </tr>
            @if (($recon['uncollected_period_sales'] ?? 0) >= 1)
            <tr>
                <td>(-) Nota Kasbon / Pengiriman Periode Ini Belum Cair</td>
                <td class="text-end">- Rp {{ number_format($recon['uncollected_period_sales'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @if (($recon['overcollected_period_sales'] ?? 0) >= 1)
            <tr>
                <td>(+) Kelebihan / Duplikasi Pencatatan Kas Masuk Nota Periode Ini</td>
                <td class="text-end">+ Rp {{ number_format($recon['overcollected_period_sales'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @if ($recon['deposit_used_on_sales'] >= 1)
            <tr>
                <td>(-) Penjualan Menggunakan Saldo Deposit Pelanggan</td>
                <td class="text-end">- Rp {{ number_format($recon['deposit_used_on_sales'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @if ($recon['prior_or_cross_branch_settlement'] >= 1)
            <tr>
                <td>(+) Pelunasan Kasbon dari Nota Periode Sebelumnya / Lintas Cabang</td>
                <td class="text-end">+ Rp {{ number_format($recon['prior_or_cross_branch_settlement'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @if (abs($recon['customer_deposit_net']) >= 1)
            <tr>
                <td>{{ $recon['customer_deposit_net'] >= 0 ? '(+) Penerimaan Bersih Deposit Pelanggan' : '(-) Pengembalian Bersih Deposit Pelanggan' }}</td>
                <td class="text-end">{{ $recon['customer_deposit_net'] >= 0 ? '+' : '-' }} Rp {{ number_format(abs($recon['customer_deposit_net']), 0, ',', '.') }}</td>
            </tr>
            @endif
            @if (abs($recon['net_inventory_cash_impact']) >= 1)
            @if ($recon['accrual_cogs_added_back'] >= 1)
            <tr>
                <td>(+) HPP Barang Terjual (Stok Gudang Non-Kas)</td>
                <td class="text-end">+ Rp {{ number_format($recon['accrual_cogs_added_back'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @if ($recon['stock_purchase_cash_out'] >= 1)
            <tr>
                <td>(-) Pengeluaran Kas untuk Belanja / Refill Stok (HPP)</td>
                <td class="text-end">- Rp {{ number_format($recon['stock_purchase_cash_out'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @endif
            @if (abs($recon['non_operating_expense_out']) >= 1)
            <tr>
                <td>(-) Pengeluaran Non-Operasional (Kasbon Karyawan / Non-Usaha)</td>
                <td class="text-end">- Rp {{ number_format(abs($recon['non_operating_expense_out']), 0, ',', '.') }}</td>
            </tr>
            @endif
            @if (abs($recon['net_void_and_other_adjustment']) >= 1)
            <tr>
                <td>{{ $recon['net_void_and_other_adjustment'] >= 0 ? '(+) Penerimaan Kas Lainnya / Penyesuaian Void' : '(-) Refund / Pembatalan Nota Lintas Periode' }}</td>
                <td class="text-end">{{ $recon['net_void_and_other_adjustment'] >= 0 ? '+' : '-' }} Rp {{ number_format(abs($recon['net_void_and_other_adjustment']), 0, ',', '.') }}</td>
            </tr>
            @endif
            <tr style="background-color: #eef6ff;">
                <td><strong>(=) Total Uang Es Bersih Periode Ini</strong></td>
                <td class="text-end"><strong>Rp {{ number_format($recon['reconciled_cash_total'], 0, ',', '.') }}</strong></td>
            </tr>
        </tbody>
    </table>
    @endif

    <h4>Rincian Arus Kas</h4>
    <table>
        <thead>
            <tr>
                <th>Tanggal</th>
                <th>Deskripsi</th>
                <th>Kategori</th>
                <th class="text-end">Pemasukan</th>
                <th class="text-end">Pengeluaran</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($reportData['cash_flows'] as $flow)
                <tr>
                    <td>{{ \Carbon\Carbon::parse($flow->date)->isoFormat('D MMM YYYY') }}</td>
                    <td>{{ $flow->description }}</td>
                    <td>{{ $flow->category->name ?? 'N/A' }}</td>
                    <td class="text-end text-success">
                        {{ $flow->type == 'income' ? 'Rp ' . number_format($flow->amount, 0, ',', '.') : '-' }}
                    </td>
                    <td class="text-end text-danger">
                        {{ $flow->type == 'expense' ? 'Rp ' . number_format($flow->amount, 0, ',', '.') : '-' }}
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" style="text-align: center;">Tidak ada data.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>