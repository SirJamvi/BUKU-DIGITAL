<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Keuangan - {{ $reportData['business_name'] ?? 'Buku Digital' }}</title>
    <style>
        @page {
            margin: 14mm 12mm 16mm 12mm;
        }
        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 9.5px;
            line-height: 1.4;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        .pdf-footer {
            position: fixed;
            bottom: -11mm;
            left: 0;
            right: 0;
            height: 9mm;
            border-top: 1px solid #cbd5e1;
            padding-top: 3px;
            font-size: 8px;
            color: #64748b;
        }
        .pdf-footer-table {
            width: 100%;
            border-collapse: collapse;
            margin: 0;
        }
        .pdf-footer-table td {
            border: none;
            padding: 0;
        }
        .page-number:after {
            content: counter(page);
        }

        /* Kop Laporan */
        .header-banner {
            background-color: #1e293b;
            color: #ffffff;
            padding: 12px 14px;
            border-radius: 4px;
            margin-bottom: 12px;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        .header-table td {
            border: none;
            padding: 0;
            vertical-align: top;
        }
        .biz-name {
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #93c5fd;
            font-weight: bold;
            margin-bottom: 2px;
        }
        .doc-title {
            font-size: 16px;
            font-weight: bold;
            margin: 0;
            color: #ffffff;
        }
        .scope-badge {
            display: inline-block;
            margin-top: 5px;
            padding: 2px 7px;
            background-color: #334155;
            border: 1px solid #475569;
            border-radius: 3px;
            font-size: 8.5px;
            color: #e2e8f0;
        }
        .meta-right {
            text-align: right;
            font-size: 8.5px;
            color: #cbd5e1;
        }
        .meta-right strong {
            color: #ffffff;
        }

        /* Section Title */
        .section-title {
            font-size: 10.5px;
            font-weight: bold;
            color: #0f172a;
            border-left: 3px solid #2563eb;
            padding: 2px 0 2px 7px;
            margin: 12px 0 6px 0;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        /* Standard Data Tables */
        table.data-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin-bottom: 10px;
        }
        table.data-table thead {
            display: table-header-group;
        }
        table.data-table tr {
            page-break-inside: avoid;
        }
        table.data-table th {
            background-color: #f1f5f9;
            color: #334155;
            font-weight: bold;
            font-size: 8.5px;
            text-transform: uppercase;
            border: 1px solid #cbd5e1;
            padding: 5px 6px;
            text-align: left;
            word-wrap: break-word;
        }
        table.data-table td {
            border: 1px solid #e2e8f0;
            padding: 5px 6px;
            vertical-align: top;
            word-wrap: break-word;
        }
        table.data-table tbody tr:nth-child(even) {
            background-color: #f8fafc;
        }

        /* KPI Summary Table */
        table.kpi-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin-bottom: 8px;
        }
        table.kpi-table td {
            width: 20%;
            border: 1px solid #cbd5e1;
            background-color: #f8fafc;
            padding: 7px 6px;
            text-align: center;
            vertical-align: middle;
        }
        .kpi-label {
            font-size: 8px;
            color: #64748b;
            text-transform: uppercase;
            margin-bottom: 3px;
        }
        .kpi-value {
            font-size: 11px;
            font-weight: bold;
            color: #0f172a;
        }

        /* Holding strip */
        .holding-strip {
            background-color: #f1f5f9;
            border: 1px solid #cbd5e1;
            padding: 5px 8px;
            margin-bottom: 10px;
            font-size: 8.5px;
        }

        /* Alerts & Info boxes */
        .alert-warning {
            background-color: #fffbeb;
            border: 1px solid #fde68a;
            color: #92400e;
            padding: 7px 9px;
            margin-bottom: 10px;
            font-size: 8.5px;
        }
        .info-box {
            background-color: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            padding: 6px 9px;
            margin-bottom: 8px;
            font-size: 8.5px;
        }

        /* Row highlights & utilities */
        .row-subtotal td {
            background-color: #f1f5f9 !important;
            font-weight: bold;
            border-top: 1px solid #94a3b8;
        }
        .row-total td {
            background-color: #eff6ff !important;
            font-weight: bold;
            color: #0f172a;
            border-top: 1.5px solid #2563eb;
            border-bottom: 1.5px solid #2563eb;
        }
        .row-group-head td {
            background-color: #e2e8f0 !important;
            font-weight: bold;
            color: #1e293b;
            font-size: 8.5px;
            text-transform: uppercase;
        }
        .text-end { text-align: right !important; }
        .text-center { text-align: center !important; }
        .text-success { color: #15803d; }
        .text-danger { color: #b91c1c; }
        .text-primary { color: #1d4ed8; }
        .text-muted { color: #64748b; }
        .small { font-size: 8px; }
        .fw-bold { font-weight: bold; }
    </style>
</head>
<body>
@php
    $startDate = $reportData['filters']['start_date'] ?? null;
    $endDate = $reportData['filters']['end_date'] ?? null;
    if ($startDate && $endDate) {
        $periodLabel = \Carbon\Carbon::parse($startDate)->isoFormat('D MMM YYYY') . ' s/d ' . \Carbon\Carbon::parse($endDate)->isoFormat('D MMM YYYY');
    } elseif ($startDate) {
        $periodLabel = 'Mulai ' . \Carbon\Carbon::parse($startDate)->isoFormat('D MMM YYYY');
    } elseif ($endDate) {
        $periodLabel = 'Sampai ' . \Carbon\Carbon::parse($endDate)->isoFormat('D MMM YYYY');
    } else {
        $periodLabel = 'Semua Waktu';
    }

    $generatedAt = !empty($reportData['generated_at'])
        ? \Carbon\Carbon::parse($reportData['generated_at'])->isoFormat('D MMM YYYY HH:mm')
        : now()->isoFormat('D MMM YYYY HH:mm');

    $recon = $reportData['reconciliation'] ?? null;
    $categorySummary = collect($reportData['category_summary'] ?? []);
    $incomeCategories = $categorySummary->where('type', 'income')->values();
    $expenseCategories = $categorySummary->where('type', 'expense')->values();
    $dailySummary = collect($reportData['daily_summary'] ?? []);
    $dailyGroupedBy = $reportData['daily_summary_grouped_by'] ?? 'day';
    $nonSaleFlows = collect($reportData['non_sale_flows'] ?? []);
    $nonSaleTotalCount = (int) ($reportData['non_sale_flows_total_count'] ?? $nonSaleFlows->count());
    $nonSaleLimit = (int) ($reportData['non_sale_flows_limit'] ?? 200);
    $totalFlowsCount = (int) ($reportData['cash_flows_count'] ?? 0);
@endphp

    {{-- Fixed Footer untuk seluruh halaman --}}
    <div class="pdf-footer">
        <table class="pdf-footer-table">
            <tr>
                <td style="width: 70%;">{{ $reportData['business_name'] ?? 'Buku Digital' }} &bull; {{ $reportData['branch_label'] ?? 'Semua Cabang' }} &bull; Periode: {{ $periodLabel }}</td>
                <td style="width: 30%; text-align: right;">Halaman <span class="page-number"></span></td>
            </tr>
        </table>
    </div>

    {{-- Kop Laporan --}}
    <div class="header-banner">
        <table class="header-table">
            <tr>
                <td style="width: 58%;">
                    <div class="biz-name">{{ $reportData['business_name'] ?? 'Buku Digital' }}</div>
                    <h1 class="doc-title">LAPORAN KEUANGAN</h1>
                    <div class="scope-badge">Cakupan: {{ $reportData['branch_label'] ?? 'Semua Cabang (Konsolidasi)' }}</div>
                </td>
                <td style="width: 42%;" class="meta-right">
                    <div>Periode: <strong>{{ $periodLabel }}</strong></div>
                    <div>Dicetak: <strong>{{ $generatedAt }}</strong></div>
                    <div>Oleh: <strong>{{ $reportData['generated_by'] ?? 'Admin' }}</strong></div>
                    <div>Total Mutasi Kas: <strong>{{ number_format($totalFlowsCount, 0, ',', '.') }} baris</strong></div>
                </td>
            </tr>
        </table>
    </div>

    {{-- Peringatan Audit HPP --}}
    @if (!empty($reportData['missing_cogs_count']) && $reportData['missing_cogs_count'] > 0)
    <div class="alert-warning">
        <strong>PERINGATAN AUDIT HPP:</strong> Terdapat {{ number_format($reportData['missing_cogs_count'], 0, ',', '.') }} baris transaksi (Total Omset: Rp {{ number_format($reportData['missing_cogs_revenue'] ?? 0, 0, ',', '.') }}) tanpa snapshot HPP tersimpan. Sistem menggunakan estimasi HPP master produk.
    </div>
    @endif

    {{-- Section 1: Ringkasan Profitabilitas --}}
    <div class="section-title">1. Ringkasan Profitabilitas (Laba Rugi)</div>
    <table class="kpi-table">
        <tr>
            <td>
                <div class="kpi-label">Omset Penjualan</div>
                <div class="kpi-value text-success">Rp {{ number_format($reportData['total_income'] ?? 0, 0, ',', '.') }}</div>
            </td>
            <td>
                <div class="kpi-label">Total HPP (COGS)</div>
                <div class="kpi-value">Rp {{ number_format($reportData['total_cogs'] ?? 0, 0, ',', '.') }}</div>
            </td>
            <td>
                <div class="kpi-label">Laba Kotor</div>
                <div class="kpi-value text-primary">Rp {{ number_format($reportData['total_gross_profit'] ?? 0, 0, ',', '.') }}</div>
            </td>
            <td>
                <div class="kpi-label">Beban Operasional</div>
                <div class="kpi-value text-danger">Rp {{ number_format($reportData['total_expense'] ?? 0, 0, ',', '.') }}</div>
            </td>
            <td>
                <div class="kpi-label">Laba Bersih Ops.</div>
                <div class="kpi-value {{ ($reportData['net_profit'] ?? 0) >= 0 ? 'text-success' : 'text-danger' }}">
                    Rp {{ number_format($reportData['net_profit'] ?? 0, 0, ',', '.') }}
                </div>
            </td>
        </tr>
    </table>

    @if (($reportData['owner_expenses_total'] ?? 0) > 0)
    <div class="holding-strip">
        <strong>Info Holding / Owner:</strong> Beban Owner / Holding pada periode ini sebesar
        <strong class="text-danger">Rp {{ number_format($reportData['owner_expenses_total'], 0, ',', '.') }}</strong>
        &rarr; Laba Bersih Setelah Beban Holding:
        <strong class="{{ ($reportData['holding_net_profit'] ?? 0) >= 0 ? 'text-success' : 'text-danger' }}">
            Rp {{ number_format($reportData['holding_net_profit'] ?? 0, 0, ',', '.') }}
        </strong>
    </div>
    @endif

    {{-- Section 2: Uang Es Bersih per Metode Pembayaran --}}
    @if (!empty($reportData['balances']))
    <div class="section-title">2. Uang Es Bersih per Metode Pembayaran (Periode Ini)</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 40%;">Metode Pembayaran</th>
                <th style="width: 20%;" class="text-end">Uang Masuk</th>
                <th style="width: 20%;" class="text-end">Pengeluaran Riil</th>
                <th style="width: 20%;" class="text-end">Saldo Bersih Periode</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($reportData['balances'] as $bal)
            <tr>
                <td>
                    <strong>{{ $bal['name'] }}</strong>
                    @if (($bal['slug'] ?? '') === 'cash' && isset($bal['drawer_balance']) && isset($bal['owner_held_balance']))
                        <br><span class="small text-muted">Laci Kasir: Rp {{ number_format($bal['drawer_balance'], 0, ',', '.') }} | Disimpan Owner: Rp {{ number_format($bal['owner_held_balance'], 0, ',', '.') }}</span>
                    @endif
                </td>
                <td class="text-end text-success">+ Rp {{ number_format($bal['income'] ?? 0, 0, ',', '.') }}</td>
                <td class="text-end text-danger">- Rp {{ number_format($bal['expense'] ?? 0, 0, ',', '.') }}</td>
                <td class="text-end fw-bold">Rp {{ number_format($bal['balance'] ?? 0, 0, ',', '.') }}</td>
            </tr>
            @endforeach
            @if ($recon)
            <tr class="row-total">
                <td colspan="3">Total Gabungan Uang Es (Cash + Dana + Transfer Bank)</td>
                <td class="text-end">Rp {{ number_format($recon['total_payment_balances'] ?? 0, 0, ',', '.') }}</td>
            </tr>
            @endif
        </tbody>
    </table>
    @endif

    {{-- Section 3: Rekonsiliasi Laba Bersih vs Uang Es --}}
    @if ($recon)
    <div class="section-title">3. Rekonsiliasi Laba Bersih Operasional vs Total Uang Es</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 72%;">Komponen Rekonsiliasi</th>
                <th style="width: 28%;" class="text-end">Nominal</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="fw-bold">Laba Bersih Operasional Cabang</td>
                <td class="text-end fw-bold">Rp {{ number_format($recon['net_profit'] ?? 0, 0, ',', '.') }}</td>
            </tr>
            @if (($recon['uncollected_period_sales'] ?? 0) >= 1)
            <tr>
                <td>(-) Nota Kasbon / Pengiriman Periode Ini Belum Cair</td>
                <td class="text-end text-danger">- Rp {{ number_format($recon['uncollected_period_sales'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @if (($recon['overcollected_period_sales'] ?? 0) >= 1)
            <tr>
                <td>(+) Kelebihan / Duplikasi Pencatatan Kas Masuk Nota Periode Ini</td>
                <td class="text-end text-success">+ Rp {{ number_format($recon['overcollected_period_sales'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @if (($recon['deposit_used_on_sales'] ?? 0) >= 1)
            <tr>
                <td>(-) Penjualan Menggunakan Saldo Deposit Pelanggan</td>
                <td class="text-end text-danger">- Rp {{ number_format($recon['deposit_used_on_sales'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @if (($recon['prior_or_cross_branch_settlement'] ?? 0) >= 1)
            <tr>
                <td>(+) Pelunasan Kasbon dari Nota Periode Sebelumnya / Lintas Cabang</td>
                <td class="text-end text-success">+ Rp {{ number_format($recon['prior_or_cross_branch_settlement'], 0, ',', '.') }}</td>
            </tr>
            @endif
            @if (abs($recon['customer_deposit_net'] ?? 0) >= 1)
            <tr>
                <td>{{ $recon['customer_deposit_net'] >= 0 ? '(+) Penerimaan Bersih Deposit Pelanggan' : '(-) Pengembalian Bersih Deposit Pelanggan' }}</td>
                <td class="text-end {{ $recon['customer_deposit_net'] >= 0 ? 'text-success' : 'text-danger' }}">
                    {{ $recon['customer_deposit_net'] >= 0 ? '+' : '-' }} Rp {{ number_format(abs($recon['customer_deposit_net']), 0, ',', '.') }}
                </td>
            </tr>
            @endif
            @if (abs($recon['net_inventory_cash_impact'] ?? 0) >= 1)
                @if (($recon['accrual_cogs_added_back'] ?? 0) >= 1)
                <tr>
                    <td>(+) HPP Barang Terjual (Stok Gudang Non-Kas)</td>
                    <td class="text-end text-success">+ Rp {{ number_format($recon['accrual_cogs_added_back'], 0, ',', '.') }}</td>
                </tr>
                @endif
                @if (($recon['stock_purchase_cash_out'] ?? 0) >= 1)
                <tr>
                    <td>(-) Pengeluaran Kas untuk Belanja / Refill Stok (HPP)</td>
                    <td class="text-end text-danger">- Rp {{ number_format($recon['stock_purchase_cash_out'], 0, ',', '.') }}</td>
                </tr>
                @endif
            @endif
            @if (abs($recon['non_operating_expense_out'] ?? 0) >= 1)
            <tr>
                <td>(-) Pengeluaran Non-Operasional (Kasbon Karyawan / Non-Usaha)</td>
                <td class="text-end text-danger">- Rp {{ number_format(abs($recon['non_operating_expense_out']), 0, ',', '.') }}</td>
            </tr>
            @endif
            @if (abs($recon['net_void_and_other_adjustment'] ?? 0) >= 1)
            <tr>
                <td>{{ $recon['net_void_and_other_adjustment'] >= 0 ? '(+) Penerimaan Kas Lainnya / Penyesuaian Void' : '(-) Refund / Pembatalan Nota Lintas Periode' }}</td>
                <td class="text-end {{ $recon['net_void_and_other_adjustment'] >= 0 ? 'text-success' : 'text-danger' }}">
                    {{ $recon['net_void_and_other_adjustment'] >= 0 ? '+' : '-' }} Rp {{ number_format(abs($recon['net_void_and_other_adjustment']), 0, ',', '.') }}
                </td>
            </tr>
            @endif
            <tr class="row-total">
                <td>(=) Total Uang Es Bersih Periode Ini</td>
                <td class="text-end">Rp {{ number_format($recon['reconciled_cash_total'] ?? 0, 0, ',', '.') }}</td>
            </tr>
            @if (abs($recon['unexplained_gap'] ?? 0) >= 1)
            <tr>
                <td class="small text-danger">Catatan: Selisih rekonsiliasi tak terjelaskan</td>
                <td class="text-end small text-danger">Rp {{ number_format($recon['unexplained_gap'], 0, ',', '.') }}</td>
            </tr>
            @endif
        </tbody>
    </table>
    @endif

    {{-- Section 4: Rekapitulasi Arus Kas per Kategori & Jenis Arus --}}
    <div class="section-title">4. Rekapitulasi Arus Kas per Kategori &amp; Jenis Arus</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 30%;">Jenis Arus</th>
                <th style="width: 28%;">Kategori</th>
                <th style="width: 14%;">Klasifikasi</th>
                <th style="width: 10%;" class="text-center">Jml</th>
                <th style="width: 18%;" class="text-end">Total Nominal</th>
            </tr>
        </thead>
        <tbody>
            @if ($incomeCategories->isNotEmpty())
                <tr class="row-group-head">
                    <td colspan="5">Pemasukan (Kas Masuk)</td>
                </tr>
                @foreach ($incomeCategories as $catRow)
                <tr>
                    <td>{{ $catRow['flow_label'] }}</td>
                    <td>{{ $catRow['category_name'] }}</td>
                    <td>{{ $catRow['category_type'] }}</td>
                    <td class="text-center">{{ number_format($catRow['count'], 0, ',', '.') }}</td>
                    <td class="text-end text-success">Rp {{ number_format($catRow['total'], 0, ',', '.') }}</td>
                </tr>
                @endforeach
                <tr class="row-subtotal">
                    <td colspan="3">Subtotal Pemasukan ({{ number_format($incomeCategories->sum('count'), 0, ',', '.') }} mutasi)</td>
                    <td class="text-center">{{ number_format($incomeCategories->sum('count'), 0, ',', '.') }}</td>
                    <td class="text-end text-success">Rp {{ number_format($incomeCategories->sum('total'), 0, ',', '.') }}</td>
                </tr>
            @endif

            @if ($expenseCategories->isNotEmpty())
                <tr class="row-group-head">
                    <td colspan="5">Pengeluaran &amp; Mutasi Keluar</td>
                </tr>
                @foreach ($expenseCategories as $catRow)
                <tr>
                    <td>{{ $catRow['flow_label'] }}</td>
                    <td>{{ $catRow['category_name'] }}</td>
                    <td>{{ $catRow['category_type'] }}</td>
                    <td class="text-center">{{ number_format($catRow['count'], 0, ',', '.') }}</td>
                    <td class="text-end text-danger">Rp {{ number_format($catRow['total'], 0, ',', '.') }}</td>
                </tr>
                @endforeach
                <tr class="row-subtotal">
                    <td colspan="3">Subtotal Pengeluaran &amp; Setoran ({{ number_format($expenseCategories->sum('count'), 0, ',', '.') }} mutasi)</td>
                    <td class="text-center">{{ number_format($expenseCategories->sum('count'), 0, ',', '.') }}</td>
                    <td class="text-end text-danger">Rp {{ number_format($expenseCategories->sum('total'), 0, ',', '.') }}</td>
                </tr>
            @endif

            @if ($incomeCategories->isEmpty() && $expenseCategories->isEmpty())
                <tr>
                    <td colspan="5" class="text-center text-muted">Tidak ada mutasi arus kas pada periode ini.</td>
                </tr>
            @endif
        </tbody>
    </table>

    {{-- Section 5: Rekapitulasi Arus Kas Harian / Bulanan --}}
    <div class="section-title">5. Rekapitulasi Arus Kas {{ $dailyGroupedBy === 'month' ? 'Bulanan' : 'Harian' }}</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 22%;">{{ $dailyGroupedBy === 'month' ? 'Bulan' : 'Tanggal' }}</th>
                <th style="width: 10%;" class="text-center">Mutasi</th>
                <th style="width: 17%;" class="text-end">Kas Masuk</th>
                <th style="width: 17%;" class="text-end">Pengeluaran Riil</th>
                <th style="width: 17%;" class="text-end">Setoran Shift</th>
                <th style="width: 17%;" class="text-end">Arus Bersih</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($dailySummary as $day)
            <tr>
                <td>{{ $day['label'] }}</td>
                <td class="text-center">{{ number_format($day['count'], 0, ',', '.') }}</td>
                <td class="text-end text-success">Rp {{ number_format($day['income'], 0, ',', '.') }}</td>
                <td class="text-end text-danger">Rp {{ number_format($day['real_expense'], 0, ',', '.') }}</td>
                <td class="text-end text-muted">Rp {{ number_format($day['handover'], 0, ',', '.') }}</td>
                <td class="text-end fw-bold {{ $day['net'] >= 0 ? 'text-success' : 'text-danger' }}">
                    Rp {{ number_format($day['net'], 0, ',', '.') }}
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="6" class="text-center text-muted">Tidak ada data harian pada periode ini.</td>
            </tr>
            @endforelse
            @if ($dailySummary->isNotEmpty())
            <tr class="row-total">
                <td>Total Periode</td>
                <td class="text-center">{{ number_format($dailySummary->sum('count'), 0, ',', '.') }}</td>
                <td class="text-end">Rp {{ number_format($dailySummary->sum('income'), 0, ',', '.') }}</td>
                <td class="text-end">Rp {{ number_format($dailySummary->sum('real_expense'), 0, ',', '.') }}</td>
                <td class="text-end">Rp {{ number_format($dailySummary->sum('handover'), 0, ',', '.') }}</td>
                <td class="text-end">Rp {{ number_format($dailySummary->sum('net'), 0, ',', '.') }}</td>
            </tr>
            @endif
        </tbody>
    </table>

    {{-- Section 6: Rincian Pengeluaran & Mutasi Non-Penjualan --}}
    <div class="section-title">6. Rincian Pengeluaran &amp; Mutasi Non-Penjualan</div>
    <div class="info-box">
        Periode ini memiliki total <strong>{{ number_format($totalFlowsCount, 0, ',', '.') }} mutasi kas</strong>.
        Agar PDF cepat diunduh dan ringkas dibaca, transaksi penjualan eceran &amp; pelunasan kasbon per nota dirangkum pada tabel Kategori &amp; Harian di atas.
        Untuk audit rincian seluruh {{ number_format($totalFlowsCount, 0, ',', '.') }} baris transaksi mentah, gunakan tombol <strong>Ekspor Excel (.xlsx)</strong>.
        @if ($nonSaleTotalCount > $nonSaleLimit)
            <br><em>Catatan: Menampilkan {{ number_format($nonSaleLimit, 0, ',', '.') }} mutasi non-penjualan terbaru dari total {{ number_format($nonSaleTotalCount, 0, ',', '.') }} baris.</em>
        @endif
    </div>

    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 13%;">Tanggal</th>
                <th style="width: 24%;">Jenis / Kategori</th>
                <th style="width: 13%;">Metode</th>
                <th style="width: 34%;">Deskripsi</th>
                <th style="width: 16%;" class="text-end">Nominal</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($nonSaleFlows as $flow)
            @php
                $isIncome = $flow->type === 'income';
                $flowLabel = \App\Support\CashFlowPresentation::flowTypeLabel($flow);
                $catName = $flow->category->name ?? 'Tanpa Kategori';
                $pmLabel = strtoupper(str_replace('-', ' ', (string) ($flow->payment_method ?: 'cash')));
            @endphp
            <tr>
                <td>{{ \Carbon\Carbon::parse($flow->date)->isoFormat('D MMM YYYY') }}</td>
                <td>
                    <strong>{{ $catName }}</strong><br>
                    <span class="small text-muted">{{ $flowLabel }}</span>
                </td>
                <td>{{ $pmLabel }}</td>
                <td>{{ $flow->description ?: '-' }}</td>
                <td class="text-end fw-bold {{ $isIncome ? 'text-success' : 'text-danger' }}">
                    {{ $isIncome ? '+' : '-' }} Rp {{ number_format($flow->amount ?? 0, 0, ',', '.') }}
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="5" class="text-center text-muted">Tidak ada mutasi pengeluaran / non-penjualan pada periode ini.</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
