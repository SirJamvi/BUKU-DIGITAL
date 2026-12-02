@extends('admin.layouts.app')

@section('title', 'Detail Transaksi')
@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('admin.transactions.index') }}">Transaksi</a></li>
    <li class="breadcrumb-item active">Detail #{{ $transaction->id }}</li>
@endsection

@section('content')
    <x-card title="Detail Transaksi #{{ $transaction->id }}">
         @slot('headerActions')
            <a href="#" class="btn btn-secondary" onclick="window.print(); return false;"><i class="fas fa-print me-2"></i>Cetak</a>
        @endslot
        @include('kasir.transactions.show', ['transaction' => $transaction])
    </x-card>

    @if($transaction->relationLoaded('editLogs') && $transaction->editLogs->isNotEmpty())
    <x-card title="Riwayat Edit Transaksi (Audit Before → After)" class="mt-4">
        <div class="table-responsive">
            <x-table>
                @slot('thead')
                    <tr>
                        <th>Waktu Edit &amp; Jeda</th>
                        <th>Pengedit</th>
                        <th>Perubahan (Before → After)</th>
                        <th class="text-end">Total Sebelum → Sesudah</th>
                        <th>Alasan Edit</th>
                    </tr>
                @endslot
                @foreach($transaction->editLogs as $log)
                <tr>
                    <td>
                        <span class="fw-semibold">{{ $log->created_at ? $log->created_at->format('d/m/Y H:i:s') : '-' }}</span>
                        <br><small class="text-muted">{{ $log->elapsed_label }}</small>
                    </td>
                    <td>
                        <strong>{{ $log->editor->name ?? '-' }}</strong>
                        <br>
                        <span class="badge {{ strtolower($log->editor_role ?? 'kasir') === 'kasir' ? 'badge-soft-warning' : 'badge-soft-primary' }}" style="font-size: 0.7rem;">
                            {{ strtoupper($log->editor_role ?? 'kasir') }}
                        </span>
                    </td>
                    <td>
                        @foreach(($log->changes_summary ?? []) as $chg)
                            <div class="small mb-1">
                                <span class="fw-semibold">{{ $chg['label'] ?? 'Perubahan' }}:</span>
                                <span class="badge badge-soft-danger font-monospace">{{ $chg['before'] ?? '-' }}</span>
                                <i class="fas fa-arrow-right mx-1 text-muted"></i>
                                <span class="badge badge-soft-success font-monospace">{{ $chg['after'] ?? '-' }}</span>
                            </div>
                        @endforeach
                    </td>
                    <td class="text-end">
                        <div class="small text-muted text-decoration-line-through">Rp {{ number_format($log->before_total, 0, ',', '.') }}</div>
                        <div class="fw-bold">Rp {{ number_format($log->after_total, 0, ',', '.') }}</div>
                    </td>
                    <td>{{ $log->edit_reason ?: '-' }}</td>
                </tr>
                @endforeach
            </x-table>
        </div>
    </x-card>
    @endif
@endsection