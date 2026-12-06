@extends('admin.layouts.app')

@section('title', 'Manajemen Pelanggan')
@section('breadcrumb')
    <li class="breadcrumb-item active">Pelanggan</li>
@endsection

@section('content')
    {{-- 1. Statistik Status Pelanggan (BARU) --}}
    <div class="row mb-4">
        <div class="col-md-6">
            <x-card>
                <div class="d-flex align-items-center">
                    <div class="flex-grow-1">
                        <h6 class="text-muted mb-1">Pelanggan Aktif</h6>
                        <h2 class="mb-0 text-success">{{ $statusCounts['active'] }}</h2>
                    </div>
                    <div class="text-success opacity-25">
                        <i class="fas fa-user-check fa-3x"></i>
                    </div>
                </div>
            </x-card>
        </div>
        <div class="col-md-6">
            <x-card>
                <div class="d-flex align-items-center">
                    <div class="flex-grow-1">
                        <h6 class="text-muted mb-1">Pelanggan Non-Aktif</h6>
                        <h2 class="mb-0 text-secondary">{{ $statusCounts['inactive'] }}</h2>
                    </div>
                    <div class="text-secondary opacity-25">
                        <i class="fas fa-user-times fa-3x"></i>
                    </div>
                </div>
            </x-card>
        </div>
    </div>

    {{-- Statistik Grafik Pelanggan Bulanan (Tetap Ada) --}}
    <div class="row mb-4">
        <div class="col-12">
            <x-card title="Statistik Pelanggan Baru per Bulan">
                <div class="row">
                    <div class="col-md-9">
                        <canvas id="monthlyCustomersChart" style="max-height: 300px;"></canvas>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-primary text-white mb-3">
                            <div class="card-body">
                                <h6 class="card-title">Bulan Ini</h6>
                                <h2 class="mb-0">{{ $monthlyStats[count($monthlyStats)-1]['total'] ?? 0 }}</h2>
                                <small>pelanggan baru</small>
                            </div>
                        </div>
                        <div class="card bg-info text-white">
                            <div class="card-body">
                                <h6 class="card-title">Total 12 Bulan</h6>
                                <h2 class="mb-0">{{ collect($monthlyStats)->sum('total') }}</h2>
                                <small>pelanggan baru</small>
                            </div>
                        </div>
                    </div>
                </div>
            </x-card>
        </div>
    </div>

    {{-- Pelanggan Baru Mulai Rajin Beli vs Pelanggan Lama Mulai Menurun --}}
    @php
        $trendSummary = $lifecycleTrends['summary'] ?? [];
        $risingNewList = $lifecycleTrends['rising_new'] ?? [];
        $decliningOldList = $lifecycleTrends['declining_old'] ?? [];
        $monthlyTrends = $lifecycleTrends['monthly_trends'] ?? [];
    @endphp
    <div class="row mb-4">
        <div class="col-12">
            <x-card title="Tren Pelanggan: Baru Rajin Beli vs Lama Menurun (6 Bulan Terakhir)">
                <div class="row g-3 mb-4">
                    <div class="col-md-4">
                        <div class="p-3 rounded border border-success border-opacity-25 bg-success bg-opacity-10 mb-3">
                            <div class="text-success small fw-bold text-uppercase">Pelanggan Baru Mulai Rajin Beli</div>
                            <h2 class="mb-1 text-success">{{ $trendSummary['rising_new_count'] ?? 0 }}</h2>
                            <small class="text-muted">Pelanggan baru (&le; 90 hari) dengan &ge; 2 transaksi</small>
                        </div>
                        <div class="p-3 rounded border border-danger border-opacity-25 bg-danger bg-opacity-10">
                            <div class="text-danger small fw-bold text-uppercase">Pelanggan Lama Mulai Menurun</div>
                            <h2 class="mb-1 text-danger">{{ $trendSummary['declining_old_count'] ?? 0 }}</h2>
                            <small class="text-muted">Pelanggan lama (&gt; 90 hari) yang frekuensinya turun dalam 30 hari terakhir</small>
                        </div>
                    </div>
                    <div class="col-md-8">
                        <canvas id="customerLifecycleChart" style="max-height: 260px;"></canvas>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-lg-6">
                        <h6 class="fw-bold text-success mb-2">
                            <i class="fas fa-arrow-trend-up me-1"></i> Pelanggan Baru Mulai Rajin Beli (Top 5)
                        </h6>
                        @if(count($risingNewList) > 0)
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Pelanggan</th>
                                            <th>Cabang</th>
                                            <th class="text-center">Frekuensi</th>
                                            <th class="text-end">Total Belanja</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach(array_slice($risingNewList, 0, 5) as $item)
                                            <tr>
                                                <td>
                                                    <a href="{{ route('admin.customers.show', $item['customer_id']) }}" class="fw-semibold text-decoration-none">
                                                        {{ $item['name'] }}
                                                    </a>
                                                    <div class="small text-muted">Mulai {{ $item['first_tx_date'] }}</div>
                                                </td>
                                                <td class="small">{{ implode(', ', $item['branches']) }}</td>
                                                <td class="text-center">
                                                    <span class="badge bg-success">{{ $item['tx_count'] }}x</span>
                                                </td>
                                                <td class="text-end small">Rp {{ number_format((float) $item['total_spent'], 0, ',', '.') }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <div class="text-muted small fst-italic">Belum ada pelanggan baru dengan repeat order dalam 90 hari terakhir.</div>
                        @endif
                    </div>

                    <div class="col-lg-6">
                        <h6 class="fw-bold text-danger mb-2">
                            <i class="fas fa-arrow-trend-down me-1"></i> Pelanggan Lama Mulai Menurun (Top 5)
                        </h6>
                        @if(count($decliningOldList) > 0)
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Pelanggan</th>
                                            <th>Cabang</th>
                                            <th class="text-center">30 Hari Lalu &rarr; Kini</th>
                                            <th>Terakhir Beli</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach(array_slice($decliningOldList, 0, 5) as $item)
                                            <tr>
                                                <td>
                                                    <a href="{{ route('admin.customers.show', $item['customer_id']) }}" class="fw-semibold text-decoration-none">
                                                        {{ $item['name'] }}
                                                    </a>
                                                </td>
                                                <td class="small">{{ implode(', ', $item['branches']) }}</td>
                                                <td class="text-center">
                                                    <span class="badge bg-secondary">{{ $item['prev_30d_tx'] }}x</span>
                                                    &rarr;
                                                    <span class="badge bg-danger">{{ $item['recent_30d_tx'] }}x</span>
                                                </td>
                                                <td class="small">
                                                    {{ $item['last_tx_date'] }}
                                                    <span class="text-danger">({{ $item['days_since_last'] }} hr)</span>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <div class="text-muted small fst-italic">Belum ada pelanggan lama yang mengalami penurunan frekuensi transaksi.</div>
                        @endif
                    </div>
                </div>
            </x-card>
        </div>
    </div>

    {{-- Pelanggan Jarang Transaksi / Mulai Berhenti (Konsolidasi Semua Cabang) --}}
    @php
        $churnSummary = $churnAnalysis['summary'] ?? [];
        $churnCustomers = $churnAnalysis['customers'] ?? [];
    @endphp
    <div class="row mb-4">
        <div class="col-12">
            <x-card title="Pemantauan Pelanggan Berisiko Berhenti (Semua Cabang)">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <span class="badge bg-danger bg-opacity-10 text-danger border border-danger border-opacity-25 px-3 py-2">
                        <i class="fas fa-exclamation-triangle me-1"></i>
                        Mulai Berhenti: <strong>{{ $churnSummary['mulai_berhenti_count'] ?? 0 }}</strong>
                    </span>
                    <span class="badge bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25 px-3 py-2">
                        <i class="fas fa-clock me-1"></i>
                        Jarang Transaksi: <strong>{{ $churnSummary['jarang_transaksi_count'] ?? 0 }}</strong>
                    </span>
                    <span class="badge bg-light text-dark border px-3 py-2">
                        Laporan AI otomatis dikirim setiap Senin pukul 08:00 ke email Admin/Owner
                    </span>
                </div>

                @if(count($churnCustomers) > 0)
                    <x-table>
                        @slot('thead')
                            <tr>
                                <th>Pelanggan</th>
                                <th>Asal Cabang</th>
                                <th>Terakhir Transaksi</th>
                                <th>Siklus Biasa</th>
                                <th class="text-end">Total Belanja</th>
                                <th class="text-center">Status Risiko</th>
                                <th class="text-center">Aksi</th>
                            </tr>
                        @endslot
                        @foreach(array_slice($churnCustomers, 0, 15) as $churn)
                            <tr>
                                <td>
                                    <div class="fw-semibold">{{ $churn['name'] }}</div>
                                    <small class="text-muted">{{ $churn['phone'] ?: ($churn['email'] ?: '-') }}</small>
                                </td>
                                <td>{{ implode(', ', $churn['branches']) }}</td>
                                <td>
                                    <div>{{ $churn['last_tx_date'] }}</div>
                                    <small class="text-danger fw-semibold">{{ $churn['days_since_last'] }} hari lalu</small>
                                </td>
                                <td>
                                    {{ $churn['avg_interval_days'] !== null ? 'Tiap ~' . $churn['avg_interval_days'] . ' hari' : 'Baru 1x transaksi' }}
                                </td>
                                <td class="text-end">Rp {{ number_format((float) $churn['total_spent'], 0, ',', '.') }}</td>
                                <td class="text-center">
                                    @if($churn['risk_level'] === 'mulai_berhenti')
                                        <span class="badge bg-danger">Mulai Berhenti</span>
                                    @else
                                        <span class="badge bg-warning text-dark">Jarang Transaksi</span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    <a href="{{ route('admin.customers.show', $churn['customer_id']) }}" class="btn btn-sm btn-outline-primary">
                                        Detail
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @else
                    <div class="alert alert-success mb-0">
                        <i class="fas fa-check-circle me-1"></i>
                        Seluruh pelanggan aktif saat ini masih bertransaksi sesuai siklus normalnya.
                    </div>
                @endif
            </x-card>
        </div>
    </div>

    {{-- Tabel Daftar Pelanggan --}}
    <x-card title="Daftar Semua Pelanggan">
        @include('components.alert')
        <x-table>
            @slot('thead')
                <tr>
                    <th>ID</th>
                    <th>Nama</th>
                    <th>Kontak</th>
                    <th class="text-end">Saldo Deposit</th>
                    <th>Status</th> {{-- Kolom Status --}}
                    <th>Tanggal Bergabung</th>
                    <th class="text-center">Aksi</th>
                </tr>
            @endslot
            @forelse ($customers as $customer)
                <tr>
                    <td>{{ $customer->id }}</td>
                    <td>
                        {{ $customer->name }}
                        @if(($customer->customer_type ?? 'loyal') === 'butterfly')
                            <span class="badge bg-secondary bg-opacity-10 text-secondary border border-secondary border-opacity-25 ms-1">Butterfly</span>
                        @else
                            <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 ms-1">Loyal</span>
                        @endif
                    </td>
                    <td>{{ $customer->phone ?? $customer->email }}</td>
                    <td class="text-end">
                        @php $custDep = (float) ($customer->deposit_balance ?? 0); @endphp
                        @if($custDep > 0)
                            <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 px-2 py-1 fw-bold">
                                <i class="fas fa-wallet me-1"></i>Rp {{ number_format($custDep, 0, ',', '.') }}
                            </span>
                        @else
                            <span class="text-muted small">Rp 0</span>
                        @endif
                    </td>
                    
                    {{-- [BARU] Tombol Toggle Status --}}
                    <td>
                        <form action="{{ route('admin.customers.toggle-status', $customer->id) }}" method="POST" class="d-inline">
                            @csrf
                            @method('PATCH')
                            
                            @if($customer->status === 'active')
                                <button type="submit" 
                                        class="btn btn-sm btn-outline-success rounded-pill px-3"
                                        onclick="return confirm('Non-aktifkan pelanggan ini?')"
                                        title="Klik untuk menonaktifkan">
                                    <i class="fas fa-check-circle me-1"></i> Aktif
                                </button>
                            @else
                                <button type="submit" 
                                        class="btn btn-sm btn-outline-secondary rounded-pill px-3"
                                        onclick="return confirm('Aktifkan pelanggan ini?')"
                                        title="Klik untuk mengaktifkan">
                                    <i class="fas fa-ban me-1"></i> Non-Aktif
                                </button>
                            @endif
                        </form>
                    </td>

                    <td>{{ $customer->join_date->isoFormat('D MMMM YYYY') }}</td>
                    <td class="text-center">
                        <x-button href="{{ route('admin.customers.show', $customer->id) }}" variant="info" class="btn-sm">
                            <i class="fas fa-eye"></i> Detail
                        </x-button>

                        <x-button href="{{ route('admin.customers.edit', $customer->id) }}" variant="warning" class="btn-sm">
                            <i class="fas fa-edit"></i>
                        </x-button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center">Tidak ada data pelanggan.</td></tr>
            @endforelse
        </x-table>
        @if ($customers->hasPages())
            <div class="mt-3">{{ $customers->links('components.pagination') }}</div>
        @endif
    </x-card>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const ctx = document.getElementById('monthlyCustomersChart');
    const monthlyData = @json($monthlyStats);
    
    new Chart(ctx, {
        type: 'line',
        data: {
            labels: monthlyData.map(item => item.month_short + ' ' + item.year),
            datasets: [{
                label: 'Pelanggan Baru',
                data: monthlyData.map(item => item.total),
                borderColor: 'rgb(75, 192, 192)',
                backgroundColor: 'rgba(75, 192, 192, 0.2)',
                tension: 0.3,
                fill: true
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: true,
            plugins: {
                legend: { display: true, position: 'top' },
                tooltip: {
                    callbacks: {
                        label: function(context) {
                            return context.dataset.label + ': ' + context.parsed.y + ' pelanggan';
                        }
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: { stepSize: 1, precision: 0 }
                }
            }
        }
    });

    const lifecycleCtx = document.getElementById('customerLifecycleChart');
    const lifecycleData = @json($monthlyTrends);
    if (lifecycleCtx && Array.isArray(lifecycleData)) {
        new Chart(lifecycleCtx, {
            type: 'bar',
            data: {
                labels: lifecycleData.map(item => item.label),
                datasets: [
                    {
                        label: 'Pelanggan Baru Mulai Rajin Beli',
                        data: lifecycleData.map(item => item.rising_new),
                        backgroundColor: 'rgba(25, 135, 84, 0.75)',
                        borderColor: 'rgb(25, 135, 84)',
                        borderWidth: 1,
                        borderRadius: 4
                    },
                    {
                        label: 'Pelanggan Lama Mulai Menurun',
                        data: lifecycleData.map(item => item.declining_old),
                        backgroundColor: 'rgba(220, 53, 69, 0.75)',
                        borderColor: 'rgb(220, 53, 69)',
                        borderWidth: 1,
                        borderRadius: 4
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: true,
                plugins: {
                    legend: { display: true, position: 'top' },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                return context.dataset.label + ': ' + context.parsed.y + ' pelanggan';
                            }
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: { stepSize: 1, precision: 0 }
                    }
                }
            }
        });
    }
});
</script>
@endpush