{{-- resources/views/admin/reports/financial.blade.php --}}
@extends('admin.layouts.app')

@section('title', 'Laporan Keuangan')

@section('breadcrumb')
<li class="breadcrumb-item"><a href="{{ route('admin.reports.index') }}">Laporan</a></li>
<li class="breadcrumb-item active" aria-current="page">Keuangan</li>
@endsection

@section('content')
{{-- Form Filter --}}
<x-card class="mb-2">
    @slot('title')
    Filter Laporan Keuangan
    @endslot
    <form method="GET" action="{{ route('admin.reports.financial') }}">
        <div class="row g-3 align-items-end">
            <div class="col-md-5">
                <x-input
                    type="date"
                    name="start_date"
                    label="Tanggal Mulai"
                    :value="$reportData['filters']['start_date'] ?? now()->startOfMonth()->toDateString()" />
            </div>
            <div class="col-md-5">
                <x-input
                    type="date"
                    name="end_date"
                    label="Tanggal Akhir"
                    :value="$reportData['filters']['end_date'] ?? now()->toDateString()" />
            </div>
            <div class="col-md-2">
                <x-button type="submit" variant="primary" class="w-100">
                    <i class="fas fa-filter me-1"></i>Terapkan
                </x-button>
            </div>
        </div>
    </form>
</x-card>

{{-- Hasil Laporan --}}
<x-card>
    @slot('title')
    Hasil Laporan Keuangan
    @endslot

    @slot('headerActions')
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('admin.reports.financial.export.pdf', request()->query()) }}"
            class="btn btn-danger btn-sm">
            <i class="fas fa-file-pdf me-1"></i>Ekspor PDF
        </a>
        <a href="{{ route('admin.reports.financial.export.excel', request()->query()) }}"
            class="btn btn-success btn-sm">
            <i class="fas fa-file-excel me-1"></i>Ekspor Excel
        </a>
    </div>
    @endslot

    @if(!empty($reportData['missing_cogs_count']) && $reportData['missing_cogs_count'] > 0)
    <div class="alert alert-warning border-0 shadow-sm d-flex align-items-center mb-4" role="alert">
        <i class="fas fa-exclamation-triangle fa-2x me-3 text-warning"></i>
        <div>
            <h6 class="alert-heading fw-bold mb-1">Perhatian: Ditemukan Baris Penjualan Tanpa Snapshot HPP</h6>
            <p class="mb-0 small">
                Terdapat <strong>{{ number_format($reportData['missing_cogs_count']) }} baris detail transaksi</strong> dengan total nilai omset <strong>Rp {{ number_format($reportData['missing_cogs_revenue'], 0, ',', '.') }}</strong> yang belum memiliki snapshot HPP tersimpan. 
                Sistem saat ini menggunakan fallback HPP master produk untuk menghitung estimasi keuntungan kotor. Silakan lakukan audit atau backfill data historis.
            </p>
        </div>
    </div>
    @endif

    {{-- ========================================== --}}
    {{-- SECTION 1: Ringkasan Profitabilitas --}}
    {{-- ========================================== --}}
    <div class="row text-center mb-4 g-3">
        <div class="col-md-3 col-sm-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <p class="text-muted mb-2 small">Total Pemasukan</p>
                    <h4 class="text-success mb-0 fw-bold">
                        Rp {{ number_format($reportData['total_income'] ?? 0, 0, ',', '.') }}
                    </h4>
                </div>
            </div>
        </div>

        <div class="col-md-3 col-sm-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <p class="text-muted mb-2 small">Keuntungan Kotor</p>
                    <h4 class="text-info mb-0 fw-bold">
                        Rp {{ number_format($reportData['total_gross_profit'] ?? 0, 0, ',', '.') }}
                    </h4>
                </div>
            </div>
        </div>

        <div class="col-md-3 col-sm-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <p class="text-muted mb-2 small">Total HPP (COGS)</p>
                    <h4 class="text-warning mb-0 fw-bold">
                        Rp {{ number_format($reportData['total_cogs'] ?? 0, 0, ',', '.') }}
                    </h4>
                    <small class="text-muted">Harga Pokok Penjualan</small>
                </div>
            </div>
        </div>

        <div class="col-md-3 col-sm-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <p class="text-muted mb-2 small">Pengeluaran Operasional</p>
                    <h4 class="text-danger mb-0 fw-bold">
                        Rp {{ number_format($reportData['total_expense'] ?? 0, 0, ',', '.') }}
                    </h4>
                    <small class="text-muted">Beban Usaha</small>
                </div>
            </div>
        </div>

        {{-- Laba Bersih Operasional vs Holding --}}
        <div class="col-12 mt-3">
            <div class="card border-0 shadow-sm bg-light border">
                <div class="card-body p-3">
                    <div class="row g-3 align-items-center text-center">
                        <div class="col-md-{{ (!empty($reportData['owner_expenses_total']) && $reportData['owner_expenses_total'] > 0) ? '4' : '12' }}">
                            <div class="p-3 bg-white rounded border">
                                <span class="text-muted small fw-semibold d-block mb-1">Laba Bersih Operasional Cabang</span>
                                <h3 class="mb-0 fw-bold {{ ($reportData['net_profit'] ?? 0) >= 0 ? 'text-success' : 'text-danger' }}">
                                    Rp {{ number_format($reportData['net_profit'] ?? 0, 0, ',', '.') }}
                                </h3>
                                <small class="text-muted">Laba Kotor - Beban Operasional Cabang</small>
                            </div>
                        </div>

                        @if(!empty($reportData['owner_expenses_total']) && $reportData['owner_expenses_total'] > 0)
                        <div class="col-md-4">
                            <div class="p-3 bg-white rounded border">
                                <span class="text-muted small fw-semibold d-block mb-1">Beban Holding / Owner (Non-Cabang)</span>
                                <h3 class="mb-0 fw-bold text-danger">
                                    - Rp {{ number_format($reportData['owner_expenses_total'] ?? 0, 0, ',', '.') }}
                                </h3>
                                <small class="text-muted">Pengeluaran langsung kas holding/owner</small>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="p-3 rounded border text-white" style="background: linear-gradient(135deg, #1e3a8a 0%, #1e293b 100%);">
                                <span class="opacity-75 small fw-semibold d-block mb-1">Laba Bersih Konsolidasi Holding</span>
                                <h3 class="mb-0 fw-bold text-white">
                                    Rp {{ number_format($reportData['holding_net_profit'] ?? ($reportData['net_profit'] ?? 0), 0, ',', '.') }}
                                </h3>
                                <small class="opacity-75">Hasil Rekonsiliasi Tutup Buku</small>
                            </div>
                        </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ========================================== --}}
    {{-- SECTION 2: UANG ES BERSIH PER METODE (SESUAI FILTER) --}}
    {{-- ========================================== --}}
    @php
        $recon = $reportData['reconciliation'] ?? null;
        $hasDateFilter = !empty($reportData['filters']['start_date']) || !empty($reportData['filters']['end_date']);
        $periodBadgeText = $hasDateFilter
            ? (($reportData['filters']['start_date'] ?? 'Awal') . ' s/d ' . ($reportData['filters']['end_date'] ?? 'Sekarang'))
            : 'Semua Waktu';
        $totalMoneyBalance = $recon['total_payment_balances'] ?? collect($reportData['balances'] ?? [])->sum('balance');
    @endphp

    <div class="mt-5 mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center border-bottom pb-2 mb-3 gap-2">
            <div>
                <h5 class="mb-0">
                    <i class="fas fa-wallet me-2 text-primary"></i>Uang Es Bersih per Metode Pembayaran
                </h5>
                <small class="text-muted">
                    Selisih uang masuk dikurangi pengeluaran riil pada periode filter ({{ $periodBadgeText }})
                </small>
            </div>
            <div class="bg-light border rounded px-3 py-2 text-end">
                <span class="text-muted small d-block">Total Gabungan Uang Es (Cash + Dana + Bank)</span>
                <span class="fw-bold fs-5 {{ $totalMoneyBalance >= 0 ? 'text-dark' : 'text-danger' }}">
                    Rp {{ number_format($totalMoneyBalance, 0, ',', '.') }}
                </span>
            </div>
        </div>

        <div class="row g-3">
            @if(isset($reportData['balances']) && count($reportData['balances']) > 0)
            @foreach($reportData['balances'] as $balance)
            <div class="col-md-4">
                <div class="card h-100 border-start border-4 
                                {{ $balance['slug'] == 'cash' ? 'border-success' : ($balance['slug'] == 'dana' ? 'border-primary' : 'border-info') }} shadow-sm">
                    <div class="card-body">
                        <div class="d-flex align-items-start justify-content-between">
                            <div>
                                <h6 class="text-muted mb-1">{{ $balance['name'] }}</h6>
                                <h4 class="fw-bold mb-1 {{ ($balance['balance'] ?? 0) < 0 ? 'text-danger' : '' }}">
                                    Rp {{ number_format($balance['balance'], 0, ',', '.') }}
                                </h4>
                            </div>
                            <div class="fs-2 opacity-25">
                                @if($balance['slug'] == 'cash')
                                <i class="fas fa-money-bill-wave text-success"></i>
                                @elseif($balance['slug'] == 'dana')
                                <i class="fas fa-wallet text-primary"></i>
                                @else
                                <i class="fas fa-university text-info"></i>
                                @endif
                            </div>
                        </div>

                        @if(isset($balance['income']) && isset($balance['expense']))
                        <div class="d-flex justify-content-between small text-muted border-top pt-2 mt-2">
                            <span>Masuk: <strong class="text-success">+Rp {{ number_format($balance['income'], 0, ',', '.') }}</strong></span>
                            <span>Keluar: <strong class="text-danger">-Rp {{ number_format($balance['expense'], 0, ',', '.') }}</strong></span>
                        </div>
                        @endif

                        @if($balance['slug'] === 'cash' && isset($balance['drawer_balance']) && isset($balance['owner_held_balance']))
                        <div class="bg-light rounded p-2 mt-2 small border">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted"><i class="fas fa-cash-register me-1"></i>Mutasi di Laci Kasir:</span>
                                <span class="fw-semibold">Rp {{ number_format($balance['drawer_balance'], 0, ',', '.') }}</span>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span class="text-muted"><i class="fas fa-user-shield me-1"></i>Disimpan Owner (Pra-Tutup Buku):</span>
                                <span class="fw-semibold text-success">Rp {{ number_format($balance['owner_held_balance'], 0, ',', '.') }}</span>
                            </div>
                            @if(($balance['handover_to_owner'] ?? 0) > 0)
                            <div class="text-muted mt-1 pt-1 border-top" style="font-size: 0.72rem;">
                                <i class="fas fa-exchange-alt me-1"></i>Setoran akhir shift diterima Owner: Rp {{ number_format($balance['handover_to_owner'], 0, ',', '.') }}
                            </div>
                            @endif
                        </div>
                        @endif
                    </div>
                </div>
            </div>
            @endforeach
            @else
            <div class="col-12">
                <div class="alert alert-light border">Belum ada data metode pembayaran.</div>
            </div>
            @endif
        </div>
    </div>

    {{-- ========================================== --}}
    {{-- SECTION 2B: JEMBATAN REKONSILIASI LABA VS KAS --}}
    {{-- ========================================== --}}
    @if($recon)
    <div class="card border shadow-sm mb-4">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h6 class="fw-bold mb-1">
                        <i class="fas fa-balance-scale text-primary me-2"></i>Penjelasan Selisih: Laba Bersih Operasional vs Total Uang Es
                    </h6>
                    <small class="text-muted">
                        Menjabarkan kenapa angka <strong>Laba Bersih Operasional Cabang</strong> berbeda dengan jumlah <strong>Cash + Dana + Transfer Bank</strong>
                    </small>
                </div>
                @if($recon['is_balanced'])
                <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 px-3 py-2">
                    <i class="fas fa-check-circle me-1"></i>Rekonsiliasi Klop 100%
                </span>
                @endif
            </div>

            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <tbody>
                        <tr class="table-light">
                            <td>
                                <strong>Laba Bersih Operasional Cabang</strong>
                                <small class="text-muted d-block">Keuntungan ekonomi dari seluruh nota selesai dikurangi HPP barang terjual & beban operasional</small>
                            </td>
                            <td class="text-end fw-bold fs-6" style="width: 220px;">
                                Rp {{ number_format($recon['net_profit'], 0, ',', '.') }}
                            </td>
                        </tr>

                        @if(($recon['uncollected_period_sales'] ?? 0) >= 1)
                        <tr>
                            <td>
                                <span class="text-danger fw-semibold">(-) Nota Kasbon / Pengiriman Periode Ini yang Belum Cair</span>
                                <small class="text-muted d-block">Sudah dihitung di Laba Bersih, tetapi uangnya belum masuk ke Cash/Dana/Bank pada periode ini</small>
                            </td>
                            <td class="text-end fw-semibold text-danger">
                                - Rp {{ number_format($recon['uncollected_period_sales'], 0, ',', '.') }}
                            </td>
                        </tr>
                        @endif

                        @if(($recon['overcollected_period_sales'] ?? 0) >= 1)
                        <tr>
                            <td>
                                <span class="text-warning fw-semibold">(+) Kelebihan / Duplikasi Pencatatan Kas Masuk Nota Periode Ini</span>
                                <small class="text-muted d-block">Kas masuk tercatat lebih besar daripada nilai tagihan nota (perlu audit duplikasi pelunasan / edit nota)</small>
                            </td>
                            <td class="text-end fw-semibold text-warning">
                                + Rp {{ number_format($recon['overcollected_period_sales'], 0, ',', '.') }}
                            </td>
                        </tr>
                        @endif

                        @if($recon['deposit_used_on_sales'] >= 1)
                        <tr>
                            <td>
                                <span class="text-danger fw-semibold">(-) Penjualan yang Memotong Saldo Deposit Pelanggan</span>
                                <small class="text-muted d-block">Masuk ke Omset & Laba periode ini, tetapi uangnya sudah diterima saat pelanggan top-up deposit</small>
                            </td>
                            <td class="text-end fw-semibold text-danger">
                                - Rp {{ number_format($recon['deposit_used_on_sales'], 0, ',', '.') }}
                            </td>
                        </tr>
                        @endif

                        @if($recon['prior_or_cross_branch_settlement'] >= 1)
                        <tr>
                            <td>
                                <span class="text-success fw-semibold">(+) Pelunasan Kasbon dari Nota Periode Sebelumnya / Lintas Cabang</span>
                                <small class="text-muted d-block">Uangnya baru masuk ke Cash/Dana/Bank pada periode ini (labanya sudah dihitung saat nota dibuat)</small>
                            </td>
                            <td class="text-end fw-semibold text-success">
                                + Rp {{ number_format($recon['prior_or_cross_branch_settlement'], 0, ',', '.') }}
                            </td>
                        </tr>
                        @endif

                        @if(abs($recon['customer_deposit_net']) >= 1)
                        <tr>
                            <td>
                                <span class="{{ $recon['customer_deposit_net'] >= 0 ? 'text-success' : 'text-danger' }} fw-semibold">
                                    {{ $recon['customer_deposit_net'] >= 0 ? '(+) Penerimaan Bersih Titipan Deposit Pelanggan' : '(-) Pengembalian Bersih Deposit Pelanggan' }}
                                </span>
                                <small class="text-muted d-block">Mutasi uang titipan pelanggan (menambah/mengurangi kas tetapi bukan Laba/Rugi)</small>
                            </td>
                            <td class="text-end fw-semibold {{ $recon['customer_deposit_net'] >= 0 ? 'text-success' : 'text-danger' }}">
                                {{ $recon['customer_deposit_net'] >= 0 ? '+' : '-' }} Rp {{ number_format(abs($recon['customer_deposit_net']), 0, ',', '.') }}
                            </td>
                        </tr>
                        @endif

                        @if(abs($recon['net_inventory_cash_impact']) >= 1)
                        @if($recon['accrual_cogs_added_back'] >= 1)
                        <tr>
                            <td>
                                <span class="text-success fw-semibold">(+) HPP Barang Terjual (Dari Stok Gudang / Non-Kas)</span>
                                <small class="text-muted d-block">Modal barang yang terjual mengurangi Laba Kotor, namun bukan pengeluaran kas langsung saat transaksi</small>
                            </td>
                            <td class="text-end fw-semibold text-success">
                                + Rp {{ number_format($recon['accrual_cogs_added_back'], 0, ',', '.') }}
                            </td>
                        </tr>
                        @endif
                        @if($recon['stock_purchase_cash_out'] >= 1)
                        <tr>
                            <td>
                                <span class="text-danger fw-semibold">(-) Pengeluaran Kas untuk Belanja / Refill Stok (HPP)</span>
                                <small class="text-muted d-block">Uang riil yang keluar dari Cash/Dana/Bank untuk membeli/menambah stok pada periode ini</small>
                            </td>
                            <td class="text-end fw-semibold text-danger">
                                - Rp {{ number_format($recon['stock_purchase_cash_out'], 0, ',', '.') }}
                            </td>
                        </tr>
                        @endif
                        @endif

                        @if(abs($recon['non_operating_expense_out']) >= 1)
                        <tr>
                            <td>
                                <span class="text-danger fw-semibold">(-) Pengeluaran Non-Operasional (Kasbon Karyawan / Non-Usaha)</span>
                                <small class="text-muted d-block">Uang keluar dari kas/rekening yang tidak dikategorikan sebagai beban operasional</small>
                            </td>
                            <td class="text-end fw-semibold text-danger">
                                - Rp {{ number_format(abs($recon['non_operating_expense_out']), 0, ',', '.') }}
                            </td>
                        </tr>
                        @endif

                        @if(abs($recon['net_void_and_other_adjustment']) >= 1)
                        <tr>
                            <td>
                                <span class="{{ $recon['net_void_and_other_adjustment'] >= 0 ? 'text-success' : 'text-danger' }} fw-semibold">
                                    {{ $recon['net_void_and_other_adjustment'] >= 0 ? '(+) Penerimaan Kas Lainnya / Penyesuaian Void' : '(-) Refund / Pembatalan Nota Lintas Periode' }}
                                </span>
                                <small class="text-muted d-block">Penyesuaian kas atas pembatalan nota lintas tanggal atau penerimaan non-penjualan</small>
                            </td>
                            <td class="text-end fw-semibold {{ $recon['net_void_and_other_adjustment'] >= 0 ? 'text-success' : 'text-danger' }}">
                                {{ $recon['net_void_and_other_adjustment'] >= 0 ? '+' : '-' }} Rp {{ number_format(abs($recon['net_void_and_other_adjustment']), 0, ',', '.') }}
                            </td>
                        </tr>
                        @endif

                        <tr class="table-primary fw-bold">
                            <td>
                                (=) Total Uang Es Bersih Periode Ini (Cash + Dana + Transfer Bank)
                            </td>
                            <td class="text-end fs-6">
                                Rp {{ number_format($recon['reconciled_cash_total'], 0, ',', '.') }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            @if($recon['cash_handover_to_owner'] > 0 || $recon['salary_expense_total'] > 0)
            <div class="bg-light rounded p-2 mt-3 small text-muted border">
                @if($recon['cash_handover_to_owner'] > 0)
                <div class="{{ $recon['salary_expense_total'] > 0 ? 'mb-1' : '' }}">
                    <i class="fas fa-hand-holding-usd text-success me-1"></i>
                    <strong>Setoran Akhir Shift Kasir:</strong> Sebesar <strong>Rp {{ number_format($recon['cash_handover_to_owner'], 0, ',', '.') }}</strong> telah diserahkan kasir ke Owner dan tetap dihitung di dalam kartu <strong>Cash</strong> (sebagai simpanan Cash Owner sebelum tutup buku).
                </div>
                @endif
                @if($recon['salary_expense_total'] > 0)
                <div>
                    <i class="fas fa-users-cog text-primary me-1"></i>
                    <strong>Gaji Karyawan (Payroll):</strong> Sebesar <strong>Rp {{ number_format($recon['salary_expense_total'], 0, ',', '.') }}</strong> telah mengurangi Laba Bersih sekaligus memotong saldo metode pembayaran sesuai pilihan pada sistem Payroll.
                </div>
                @endif
            </div>
            @endif
        </div>
    </div>
    @endif

    <hr class="my-4">

    {{-- Info Pemisahan COGS dan Opex --}}
    <div class="alert alert-info" role="alert">
        <i class="fas fa-info-circle me-2"></i>
        <strong>Catatan:</strong> Sistem memisahkan <strong>HPP (COGS)</strong> dari <strong>Beban Operasional</strong>.
        HPP dihitung otomatis dari jumlah unit terjual dikali harga modal produk, sedangkan Beban Operasional adalah pengeluaran usaha seperti gaji, listrik, bensin, dan biaya operasional lainnya.
    </div>

    {{-- Tabel Rincian Arus Kas --}}
    <div class="d-flex justify-content-between align-items-center mt-4 mb-3">
        <h5 class="mb-0">
            <i class="fas fa-stream me-2"></i>Rincian Arus Kas (Periode Ini)
        </h5>
        @if($reportData['cash_flows']->total() > 0)
        <small class="text-muted">
            Menampilkan {{ $reportData['cash_flows']->firstItem() }}–{{ $reportData['cash_flows']->lastItem() }}
            dari {{ $reportData['cash_flows']->total() }} transaksi
        </small>
        @endif
    </div>

    <div class="table-responsive">
        <x-table class="table-hover">
            @slot('thead')
            <tr>
                <th style="width: 12%;">Tanggal</th>
                <th style="width: 23%;">Deskripsi</th>
                <th style="width: 18%;" class="text-center">Metode & Sumber</th>
                <th style="width: 18%;" class="text-center">Kategori & Aliran</th>
                <th style="width: 14%;" class="text-center">Dampak P&L</th>
                <th style="width: 15%;" class="text-end">Jumlah</th>
            </tr>
            @endslot

            @forelse ($reportData['cash_flows'] as $flow)
            <tr>
                <td>{{ \Carbon\Carbon::parse($flow->date)->format('d/m/Y') }}</td>
                <td>
                    <small class="text-muted d-block font-monospace">#{{ $flow->id }}</small>
                    {{ Str::limit($flow->description, 50) }}
                </td>
                <td class="text-center">
                    <div class="d-flex flex-column align-items-center gap-1">
                        <span class="badge bg-secondary font-monospace" style="font-size: 0.72rem;">
                            {{ ucfirst(str_replace('-', ' ', $flow->payment_method ?? 'Cash')) }}
                        </span>
                        <span class="badge {{ $flow->funding_source_badge_class }}" style="font-size: 0.7rem;">
                            {{ $flow->funding_source_label }}
                        </span>
                    </div>
                </td>
                <td class="text-center">
                    <div class="d-flex flex-column align-items-center gap-1">
                        <span class="badge {{ $flow->flow_type_badge_class }}" style="font-size: 0.72rem;">
                            {{ $flow->flow_type_label }}
                        </span>
                        @if($flow->category)
                        <small class="text-muted" style="font-size: 0.72rem;">{{ $flow->category->name }} ({{ $flow->category->category_type ?? $flow->category->type ?? 'Operasional' }})</small>
                        @endif
                    </div>
                </td>
                <td class="text-center">
                    {!! $flow->profit_loss_indicator_badge !!}
                </td>
                <td class="text-end">
                    <span class="{{ $flow->type == 'income' ? 'text-success' : 'text-danger' }} fw-bold">
                        {{ $flow->type == 'expense' ? '-' : '+' }} Rp {{ number_format($flow->amount, 0, ',', '.') }}
                    </span>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="6" class="text-center py-4">
                    <i class="fas fa-inbox fa-3x text-muted mb-3 d-block"></i>
                    <p class="text-muted mb-0">Tidak ada data arus kas untuk rentang tanggal yang dipilih.</p>
                </td>
            </tr>
            @endforelse
        </x-table>
    </div>

    {{-- ========================================== --}}
    {{-- PAGINATION LINKS (Bootstrap 5) --}}
    {{-- ========================================== --}}
    @if($reportData['cash_flows']->hasPages())
    <div class="d-flex justify-content-center mt-2">
        {{ $reportData['cash_flows']->onEachSide(1)->links('pagination::bootstrap-5') }}
    </div>
    @endif

    {{-- Summary Footer --}}
    <div class="row mt-4">
        <div class="col-md-6">
            <div class="card bg-light">
                <div class="card-body">
                    <h6 class="mb-3">Formula Perhitungan:</h6>
                    <ul class="list-unstyled mb-0 small">
                        <li class="mb-2">
                            <strong>Laba Kotor</strong> = Total Pemasukan - HPP Barang Terjual
                        </li>
                        <li class="mb-2">
                            <strong>Laba Bersih</strong> = Laba Kotor - Beban Operasional Cabang
                        </li>
                        <li>
                            <strong>Uang Es Bersih</strong> = Uang Masuk Riil - Pengeluaran Riil (Setoran shift kasir ke Owner tidak memotong total Cash)
                        </li>
                    </ul>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card bg-light">
                <div class="card-body">
                    <h6 class="mb-3">Ringkasan Periode:</h6>
                    <ul class="list-unstyled mb-0 small">
                        <li class="mb-2">
                            <strong>Tanggal:</strong>
                            {{ $periodBadgeText }}
                        </li>
                        <li class="mb-2">
                            <strong>Total Mutasi Kas:</strong> {{ $reportData['cash_flows']->total() }} item
                        </li>
                        <li>
                            <strong>Total Nota Penjualan:</strong> {{ $reportData['transactions']->count() }} transaksi
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</x-card>
@endsection

@push('styles')
<style>
    /* Perkecil padding card body */
    .card-body {
        padding: 1rem !important;
    }

    /* Kurangi margin bawah breadcrumb */
    .breadcrumb {
        margin-bottom: 0.5rem;
    }

    /* Kurangi jarak antar card */
    .card {
        margin-bottom: 0.75rem;
    }

    /* Perkecil pagination dan hilangkan margin bawah */
    .pagination {
        margin-bottom: 0 !important;
        font-size: 0.875rem;
    }
    .pagination .page-link {
        padding: 0.25rem 0.5rem;
    }
</style>
@endpush

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const dateInputs = document.querySelectorAll('input[type="date"]');
        dateInputs.forEach(input => {
            input.addEventListener('change', function() {
                // this.form.submit();
            });
        });
    });
</script>
@endpush