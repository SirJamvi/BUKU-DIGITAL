@extends('admin.layouts.app')

@section('title', 'Business Intelligence')

@section('breadcrumb')
    <li class="breadcrumb-item active">Business Intelligence</li>
@endsection

@section('content')
    @php
        $opExpenses = $insights['operational_expenses'] ?? [];
        $expenseCategories = $opExpenses['categories'] ?? [];
        $topExpenseCategory = $opExpenses['top_category'] ?? null;

        $opnameBreak = $insights['opname_and_break_unit'] ?? [];
        $opnameStats = $opnameBreak['opname'] ?? [];
        $breakStats = $opnameBreak['break_unit'] ?? [];
    @endphp

    {{-- Header & Filter Periode --}}
    <div class="card border-0 shadow-sm mb-4" style="border-radius: 12px;">
        <div class="card-body p-4">
            <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3">
                <div>
                    <h2 class="fw-bold mb-1">Wawasan Bisnis &amp; Analitik Kaizen</h2>
                    <p class="text-muted mb-0 small">
                        Pemantauan efisiensi biaya operasional, akurasi stok opname, aktivitas pecah ball, dan performa penjualan
                        ({{ \Carbon\Carbon::parse($startDate)->format('d/m/Y') }} &ndash; {{ \Carbon\Carbon::parse($endDate)->format('d/m/Y') }}).
                    </p>
                </div>
                <div class="btn-group shadow-sm" role="group">
                    <a href="{{ route('admin.bi.index', ['period' => '7d']) }}"
                       class="btn btn-sm {{ $period === '7d' ? 'btn-primary fw-bold' : 'btn-outline-secondary' }}">
                        7 Hari
                    </a>
                    <a href="{{ route('admin.bi.index', ['period' => '30d']) }}"
                       class="btn btn-sm {{ $period === '30d' ? 'btn-primary fw-bold' : 'btn-outline-secondary' }}">
                        30 Hari
                    </a>
                    <a href="{{ route('admin.bi.index', ['period' => 'this_month']) }}"
                       class="btn btn-sm {{ $period === 'this_month' ? 'btn-primary fw-bold' : 'btn-outline-secondary' }}">
                        Bulan Ini
                    </a>
                </div>
            </div>

            <hr class="my-3 text-muted opacity-25">

            <form action="{{ route('admin.bi.index') }}" method="GET" class="row g-2 align-items-center">
                <input type="hidden" name="period" value="custom">
                <div class="col-auto">
                    <span class="small fw-bold text-muted"><i class="fas fa-calendar-alt me-1"></i>Rentang Custom:</span>
                </div>
                <div class="col-auto">
                    <input type="date" name="start_date" class="form-control form-control-sm" value="{{ $startDate }}" required>
                </div>
                <div class="col-auto text-muted">s/d</div>
                <div class="col-auto">
                    <input type="date" name="end_date" class="form-control form-control-sm" value="{{ $endDate }}" required>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-sm btn-dark">
                        <i class="fas fa-filter me-1"></i> Terapkan
                    </button>
                </div>
                @if($period === 'custom')
                    <div class="col-auto">
                        <a href="{{ route('admin.bi.index') }}" class="btn btn-sm btn-outline-secondary">Reset</a>
                    </div>
                @endif
            </form>
        </div>
    </div>

    {{-- GRAFIK 1: EXPENSES OPERASIONAL PALING TINGGI (PARETO KAIZEN) --}}
    <div class="card border-0 shadow-sm mb-4" style="border-radius: 12px;">
        <div class="card-header bg-white border-bottom py-3 px-4 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
            <div>
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="fas fa-chart-bar text-danger me-2"></i>Expenses Operasional Paling Tinggi (Pareto Efisiensi Biaya)
                </h5>
                <small class="text-muted">Mengecualikan pembelian stok (HPP), setor laci kasir, dan pengeluaran non-operasional.</small>
            </div>
            <div class="d-flex gap-3 align-items-center">
                <div class="text-end">
                    <div class="small text-muted">Total Beban Operasional</div>
                    <div class="fw-bold text-danger fs-5">Rp {{ number_format((float) ($opExpenses['total_amount'] ?? 0), 0, ',', '.') }}</div>
                </div>
                @if($topExpenseCategory)
                    <div class="border-start ps-3 text-end">
                        <div class="small text-muted">Pos Terbesar</div>
                        <div class="fw-bold text-dark">{{ $topExpenseCategory['category_name'] }} <span class="badge bg-danger ms-1">{{ $topExpenseCategory['share_pct'] }}%</span></div>
                    </div>
                @endif
            </div>
        </div>
        <div class="card-body p-4">
            @if(empty($expenseCategories))
                <div class="text-center py-4 text-muted">
                    <i class="fas fa-check-circle fa-2x mb-2 d-block text-success"></i>
                    Belum ada catatan pengeluaran operasional pada periode ini.
                </div>
            @else
                <div class="row g-4 align-items-start">
                    <div class="col-lg-7">
                        <div style="position: relative; height: {{ max(240, min(460, count($expenseCategories) * 38 + 60)) }}px;">
                            <canvas id="operationalExpenseChart"></canvas>
                        </div>
                    </div>
                    <div class="col-lg-5">
                        <div class="table-responsive border rounded">
                            <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.85rem;">
                                <thead class="table-light">
                                    <tr>
                                        <th>Kategori Beban</th>
                                        <th class="text-center">Trx</th>
                                        <th class="text-end">Total</th>
                                        <th class="text-end">Porsi</th>
                                        <th class="text-end">Kumulatif</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($expenseCategories as $cat)
                                        <tr>
                                            <td class="fw-semibold">{{ $cat['category_name'] }}</td>
                                            <td class="text-center text-muted">{{ $cat['tx_count'] }}</td>
                                            <td class="text-end fw-bold text-danger">Rp {{ number_format($cat['total_amount'], 0, ',', '.') }}</td>
                                            <td class="text-end">{{ $cat['share_pct'] }}%</td>
                                            <td class="text-end text-muted">{{ $cat['cumulative_pct'] }}%</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </div>

    {{-- GRAFIK 2: OPNAME MISMATCH & PECAH BALL --}}
    <div class="card border-0 shadow-sm mb-4" style="border-radius: 12px;">
        <div class="card-header bg-white border-bottom py-3 px-4">
            <h5 class="fw-bold mb-0 text-dark">
                <i class="fas fa-boxes text-primary me-2"></i>Akurasi Opname (Mismatch) &amp; Aktivitas Pecah Ball
            </h5>
            <small class="text-muted">Memantau seberapa sering stok fisik meleset dari sistem dan intensitas konversi ball ke eceran.</small>
        </div>
        <div class="card-body p-4">
            {{-- 4 KPI Ringkas --}}
            <div class="row g-3 mb-4">
                <div class="col-md-3 col-6">
                    <div class="p-3 rounded-3 border bg-danger bg-opacity-10 border-danger border-opacity-25 h-100">
                        <div class="small text-muted fw-bold text-uppercase">Kejadian Opname Mismatch</div>
                        <div class="fs-4 fw-bold text-danger mt-1">{{ $opnameStats['total_events'] ?? 0 }} kali</div>
                        <div class="small text-muted">
                            Selisih: <span class="text-danger">-{{ $opnameStats['total_minus_qty'] ?? 0 }}</span> /
                            <span class="text-success">+{{ $opnameStats['total_plus_qty'] ?? 0 }}</span> unit
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="p-3 rounded-3 border bg-warning bg-opacity-10 border-warning border-opacity-25 h-100">
                        <div class="small text-muted fw-bold text-uppercase">Estimasi Nilai Minus</div>
                        <div class="fs-4 fw-bold text-dark mt-1">Rp {{ number_format((float) ($opnameStats['estimated_loss'] ?? 0), 0, ',', '.') }}</div>
                        <div class="small text-muted">Dari {{ $opnameStats['total_minus_qty'] ?? 0 }} unit selisih kurang</div>
                    </div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="p-3 rounded-3 border bg-info bg-opacity-10 border-info border-opacity-25 h-100">
                        <div class="small text-muted fw-bold text-uppercase">Rasio Sesi Bermasalah</div>
                        <div class="fs-4 fw-bold text-primary mt-1">{{ $opnameStats['mismatch_rate_pct'] ?? 0 }}%</div>
                        <div class="small text-muted">{{ $opnameStats['sessions_with_mismatch'] ?? 0 }} dari {{ $opnameStats['total_sessions'] ?? 0 }} sesi opname</div>
                    </div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="p-3 rounded-3 border bg-success bg-opacity-10 border-success border-opacity-25 h-100">
                        <div class="small text-muted fw-bold text-uppercase">Aktivitas Pecah Ball</div>
                        <div class="fs-4 fw-bold text-success mt-1">{{ $breakStats['total_ball_broken'] ?? 0 }} ball</div>
                        <div class="small text-muted">{{ $breakStats['total_events'] ?? 0 }} kali proses pecah ball</div>
                    </div>
                </div>
            </div>

            {{-- Grafik Tren Harian --}}
            <div class="mb-4" style="position: relative; height: 290px;">
                <canvas id="opnameBreakChart"></canvas>
            </div>

            {{-- 2 Tabel Rincian Produk --}}
            <div class="row g-4">
                <div class="col-lg-6">
                    <h6 class="fw-bold text-dark mb-2">
                        <i class="fas fa-exclamation-triangle text-danger me-1"></i> Produk Paling Sering Opname Mismatch
                    </h6>
                    <div class="table-responsive border rounded">
                        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.85rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Produk</th>
                                    <th class="text-center">Kejadian</th>
                                    <th class="text-end">Total Selisih (Abs)</th>
                                    <th class="text-end">Net</th>
                                    <th class="text-end">Est. Rugi Minus</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse(($opnameStats['top_products'] ?? []) as $prod)
                                    <tr>
                                        <td class="fw-semibold">{{ $prod['product_name'] }}</td>
                                        <td class="text-center">{{ $prod['mismatch_count'] }}x</td>
                                        <td class="text-end fw-bold">{{ $prod['abs_qty'] }}</td>
                                        <td class="text-end {{ $prod['net_qty'] < 0 ? 'text-danger' : 'text-success' }}">
                                            {{ $prod['net_qty'] > 0 ? '+' : '' }}{{ $prod['net_qty'] }}
                                        </td>
                                        <td class="text-end text-danger">Rp {{ number_format($prod['estimated_loss'], 0, ',', '.') }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="text-center text-muted py-3">Tidak ada selisih opname pada periode ini.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="col-lg-6">
                    <h6 class="fw-bold text-dark mb-2">
                        <i class="fas fa-cubes text-primary me-1"></i> Produk Induk Paling Sering Pecah Ball
                    </h6>
                    <div class="table-responsive border rounded">
                        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.85rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Produk Induk</th>
                                    <th class="text-center">Frekuensi Pecah</th>
                                    <th class="text-end">Total Ball Dipecah</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse(($breakStats['top_products'] ?? []) as $prod)
                                    <tr>
                                        <td class="fw-semibold">{{ $prod['product_name'] }}</td>
                                        <td class="text-center">{{ $prod['break_count'] }}x</td>
                                        <td class="text-end fw-bold text-primary">{{ $prod['total_ball_broken'] }} ball</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="3" class="text-center text-muted py-3">Belum ada aktivitas pecah ball pada periode ini.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- 3 KARTU WAWASAN BISNIS EXISTING --}}
    <div class="row g-4">
        {{-- Produk Terlaris --}}
        <div class="col-lg-4 col-md-6">
            <x-card>
                @slot('title')
                    <i class="fas fa-trophy me-2" style="color: var(--admin-accent);"></i> Produk Terlaris
                @endslot
                
                @if($insights['top_selling_products']->isEmpty())
                    <p class="text-muted text-center">Belum ada data penjualan.</p>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach($insights['top_selling_products'] as $product)
                            <li class="list-group-item d-flex justify-content-between align-items-center" style="background-color: var(--admin-secondary);">
                                {{ $product->name }}
                                <span class="badge rounded-pill" style="background-color: var(--admin-accent); color: white;">{{ $product->total_sold }} terjual</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        </div>

        {{-- Pelanggan Teratas --}}
        <div class="col-lg-4 col-md-6">
            <x-card>
                @slot('title')
                    <i class="fas fa-users me-2" style="color: var(--admin-accent);"></i> Pelanggan Teratas
                @endslot

                @if($insights['top_customers']->isEmpty())
                     <p class="text-muted text-center">Belum ada data pelanggan.</p>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach($insights['top_customers'] as $customer)
                            <li class="list-group-item d-flex justify-content-between align-items-center" style="background-color: var(--admin-secondary);">
                                {{ $customer->name }}
                                <span class="badge bg-secondary rounded-pill">Rp {{ number_format($customer->total_purchases) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        </div>

        {{-- Margin Tertinggi --}}
        <div class="col-lg-4 col-md-6">
            <x-card>
                @slot('title')
                     <i class="fas fa-percentage me-2" style="color: var(--admin-accent);"></i> Margin Produk Tertinggi
                @endslot

                @if($insights['highest_margin_products']->isEmpty())
                    <p class="text-muted text-center">Belum ada data produk.</p>
                @else
                     <ul class="list-group list-group-flush">
                        @foreach($insights['highest_margin_products'] as $product)
                             <li class="list-group-item d-flex justify-content-between align-items-center" style="background-color: var(--admin-secondary);">
                                {{ $product->name }}
                                <span class="badge rounded-pill" style="background-color: var(--admin-dominant); color: white;">{{ round($product->margin, 2) }}%</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        </div>
    </div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof Chart === 'undefined') {
        return;
    }

    const expenseChartData = @json($opExpenses['chart'] ?? ['labels' => [], 'amounts' => [], 'shares' => []]);
    const expenseCanvas = document.getElementById('operationalExpenseChart');
    if (expenseCanvas && expenseChartData.labels && expenseChartData.labels.length > 0) {
        new Chart(expenseCanvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: expenseChartData.labels,
                datasets: [{
                    label: 'Beban Operasional (Rp)',
                    data: expenseChartData.amounts,
                    backgroundColor: expenseChartData.amounts.map((_, idx) => idx === 0 ? 'rgba(220, 38, 38, 0.85)' : 'rgba(239, 68, 68, 0.55)'),
                    borderColor: 'rgba(185, 28, 28, 1)',
                    borderWidth: 1,
                    borderRadius: 6
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                const val = Number(ctx.parsed.x || 0);
                                const share = (expenseChartData.shares && expenseChartData.shares[ctx.dataIndex]) || 0;
                                return 'Rp ' + val.toLocaleString('id-ID') + ' (' + share + '%)';
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        beginAtZero: true,
                        ticks: {
                            callback: function (value) {
                                return 'Rp ' + Number(value).toLocaleString('id-ID');
                            }
                        }
                    }
                }
            }
        });
    }

    const opnameBreakData = @json($opnameBreak['chart'] ?? ['labels' => [], 'opname_events' => [], 'break_qty' => []]);
    const opnameBreakCanvas = document.getElementById('opnameBreakChart');
    if (opnameBreakCanvas && opnameBreakData.labels && opnameBreakData.labels.length > 0) {
        new Chart(opnameBreakCanvas.getContext('2d'), {
            data: {
                labels: opnameBreakData.labels,
                datasets: [
                    {
                        type: 'bar',
                        label: 'Pecah Ball (Qty Ball)',
                        data: opnameBreakData.break_qty,
                        backgroundColor: 'rgba(37, 99, 235, 0.55)',
                        borderColor: 'rgba(29, 78, 216, 1)',
                        borderWidth: 1,
                        borderRadius: 4,
                        yAxisID: 'yBreak'
                    },
                    {
                        type: 'line',
                        label: 'Opname Mismatch (Kejadian)',
                        data: opnameBreakData.opname_events,
                        borderColor: 'rgba(220, 38, 38, 1)',
                        backgroundColor: 'rgba(220, 38, 38, 0.15)',
                        borderWidth: 2,
                        tension: 0.25,
                        fill: false,
                        yAxisID: 'yOpname'
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                scales: {
                    yBreak: {
                        type: 'linear',
                        position: 'left',
                        beginAtZero: true,
                        title: { display: true, text: 'Ball Dipecah (Qty)' },
                        ticks: { precision: 0 }
                    },
                    yOpname: {
                        type: 'linear',
                        position: 'right',
                        beginAtZero: true,
                        grid: { drawOnChartArea: false },
                        title: { display: true, text: 'Kejadian Mismatch' },
                        ticks: { precision: 0 }
                    }
                }
            }
        });
    }
});
</script>
@endpush
