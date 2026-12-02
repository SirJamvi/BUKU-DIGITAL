@extends('kasir.layouts.app')

@section('title', 'Edit Transaksi #' . $transaction->id)
@section('breadcrumb')
<li class="breadcrumb-item"><a href="{{ route('kasir.transactions.index') }}">Riwayat Transaksi</a></li>
<li class="breadcrumb-item active">Edit</li>
@endsection

@push('styles')
<style>
    .pos-product-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
        gap: 1rem;
        max-height: 75vh;
        overflow-y: auto;
        padding: 5px;
    }

    .product-card {
        cursor: pointer;
        border: 1px solid #eee;
        transition: all 0.2s ease;
    }

    .product-card:hover {
        transform: translateY(-5px);
        box-shadow: 0 8px 15px rgba(0, 0, 0, 0.1);
        border-color: var(--kasir-accent);
    }

    .pos-cart {
        background-color: var(--kasir-bg-dominant);
        height: 100%;
        display: flex;
        flex-direction: column;
    }

    .cart-items {
        flex-grow: 1;
        overflow-y: auto;
        min-height: 200px;
    }

    .btn-checkout {
        background-color: var(--kasir-accent);
        color: white;
        font-weight: bold;
        padding: 15px;
    }

    .btn-checkout:hover {
        background-color: #d64a6a;
        color: white;
    }
</style>
@endpush

@section('content')
@php
    $isAdminEdit = !empty($is_admin_edit) || (isset($update_route) && str_contains($update_route, '/admin/'));
    $remainingSeconds = $isAdminEdit ? null : $transaction->kasirEditRemainingSeconds();
@endphp

@if($errors->any())
<div class="alert alert-danger alert-dismissible fade show mb-3" role="alert">
    <strong><i class="fas fa-exclamation-triangle me-1"></i> Gagal menyimpan perubahan:</strong>
    <ul class="mb-0 mt-1 small">
        @foreach($errors->all() as $err)
            <li>{{ $err }}</li>
        @endforeach
    </ul>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
@endif

@if(!$isAdminEdit)
<div id="kasir-edit-countdown-banner"
     class="alert alert-warning d-flex align-items-center justify-content-between flex-wrap gap-2 shadow-sm mb-3"
     data-remaining-seconds="{{ $remainingSeconds }}">
    <div>
        <i class="fas fa-hourglass-half me-2"></i>
        <strong>Batas Waktu Edit Kasir ({{ \App\Models\Transaction::KASIR_EDIT_WINDOW_MINUTES }} Menit dari Input Pertama):</strong>
        <span class="small d-block d-md-inline ms-md-1">
            Nota diinput pada {{ $transaction->created_at ? $transaction->created_at->format('d/m/Y H:i:s') : '-' }} WIB. Anda dapat mengedit ulang selama sisa waktu masih tersedia.
        </span>
    </div>
    <div class="d-flex align-items-center gap-2">
        <span class="badge bg-dark fs-6 font-monospace px-3 py-2" id="kasir-edit-timer-badge">
            <i class="fas fa-clock me-1"></i>
            <span id="kasir-edit-timer-text">{{ sprintf('%02d:%02d', intdiv((int) $remainingSeconds, 60), ((int) $remainingSeconds) % 60) }}</span>
        </span>
    </div>
</div>
@endif

<form action="{{ $update_route ?? route('kasir.transactions.update', $transaction->id) }}" method="POST" id="pos-form">
    @csrf
    @method('PUT')
    <div class="row g-4">
        {{-- Kolom Kiri: Daftar Produk --}}
        <div class="col-lg-7">
            <x-card>
                <div class="input-group mb-3">
                    <span class="input-group-text"><i class="fas fa-search"></i></span>
                    <input type="text" id="product-search" class="form-control" placeholder="Cari produk untuk ditambahkan...">
                </div>
                <div class="pos-product-grid">
                    @forelse ($products as $product)
                    <div class="card product-card kasir-card-interactive" data-id="{{ $product->id }}" data-name="{{ $product->name }}" data-price="{{ $product->base_price }}">
                        <div class="card-body text-center p-2">
                            <h6 class="card-title small fw-bold mb-1">{{ $product->name }}</h6>
                            <p class="card-text small fw-bold" style="color: var(--kasir-accent);">Rp {{ number_format($product->base_price, 0, ',', '.') }}</p>
                        </div>
                    </div>
                    @empty
                    <p class="text-muted">Tidak ada produk yang tersedia.</p>
                    @endforelse
                </div>
            </x-card>
        </div>

        {{-- Kolom Kanan: Keranjang & Pembayaran --}}
        <div class="col-lg-5">
            <x-card class="pos-cart">
                <h5 class="card-title">Edit Keranjang</h5>
                <hr>
                <div class="mb-3">
                    <label for="customer_id" class="form-label">Pelanggan</label>
                    <select name="customer_id" id="customer_id" class="form-select">
                        <option value="">-- Pelanggan Umum --</option>
                        @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}" {{ $transaction->customer_id == $customer->id ? 'selected' : '' }}>{{ $customer->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="cart-items mb-3 table-responsive">
                    <table class="table table-sm">
                        <tbody id="cart-items-body"></tbody>
                    </table>
                </div>

                <div class="mt-auto">
                    <hr>
                    <div>
                        <div class="d-flex justify-content-between">
                            <h6 class="text-muted">Subtotal</h6>
                            <h6 id="cart-subtotal">Rp 0</h6>
                        </div>
                        <div class="d-flex justify-content-between">
                            <h5 class="fw-bold">Total</h5>
                            <h5 class="fw-bold" id="cart-total" style="color: var(--kasir-accent);">Rp 0</h5>
                        </div>
                    </div>
                    <div id="hidden-items"></div>
                    <input type="hidden" name="total_amount" id="total_amount_hidden" value="0">
                    <hr>

                    {{-- [UPDATE] Dropdown Metode Pembayaran Dinamis dari Database --}}
                    <div class="mb-3">
                        <label for="payment_method" class="form-label">Metode Pembayaran</label>
                        <select name="payment_method" id="payment_method" class="form-select" required>
                            <option value="" disabled>-- Pilih Metode --</option>

                            @foreach ($paymentMethods as $method)
                            <option value="{{ $method->slug }}"
                                {{ (old('payment_method', $transaction->payment_method) == $method->slug) ? 'selected' : '' }}>
                                {{ $method->name }}
                            </option>
                            @endforeach

                            {{-- Fallback: jika payment_method lama tidak ditemukan di master terbaru --}}
                            @if (! $paymentMethods->contains('slug', $transaction->payment_method))
                            <option value="{{ $transaction->payment_method }}" selected>
                                {{ ucfirst($transaction->payment_method) }} (Arsip)
                            </option>
                            @endif
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="notes" class="form-label">Catatan Transaksi <small class="text-muted">(Opsional)</small></label>
                        <input type="text" name="notes" id="notes" class="form-control form-control-sm" value="{{ old('notes', $transaction->notes) }}" placeholder="Catatan tambahan pada nota...">
                    </div>

                    <div class="mb-3">
                        <label for="edit_reason" class="form-label fw-bold">
                            Alasan Edit Transaksi
                            @if(!$isAdminEdit)
                                <span class="text-danger">*</span>
                            @else
                                <small class="text-muted fw-normal">(Opsional untuk Admin)</small>
                            @endif
                        </label>
                        <textarea name="edit_reason"
                                  id="edit_reason"
                                  rows="2"
                                  class="form-control @error('edit_reason') is-invalid @enderror"
                                  placeholder="Contoh: Pelanggan ubah jumlah pesanan dari 20 kg menjadi 10 kg"
                                  @if(!$isAdminEdit) required minlength="3" maxlength="500" @endif>{{ old('edit_reason') }}</textarea>
                        @error('edit_reason')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <small class="text-muted">Setiap perubahan akan dicatat ke Log Audit Admin (Before → After).</small>
                    </div>

                    <div class="d-grid">
                        <button type="submit" class="btn btn-checkout" id="btn-submit-edit"><i class="fas fa-save me-2"></i> SIMPAN PERUBAHAN</button>
                    </div>
                </div>
            </x-card>
        </div>
    </div>
</form>

{{-- Data awal transaksi untuk diload ke keranjang via JavaScript --}}
<div id="initial-transaction-data" data-items="{{ json_encode($transaction->details) }}" class="d-none"></div>
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function() {
        let cart = {};

        function addToCart(productId, name, price) {
            if (cart[productId]) {
                cart[productId].quantity = parseInt(cart[productId].quantity) + 1;
            } else {
                cart[productId] = {
                    name: name,
                    price: parseFloat(price),
                    quantity: 1
                };
            }
            renderCart();
        }

        function renderCart() {
            const cartBody = document.getElementById('cart-items-body');
            const hiddenItemsDiv = document.getElementById('hidden-items');
            cartBody.innerHTML = '';
            hiddenItemsDiv.innerHTML = '';
            let subtotal = 0;
            let itemIndex = 0;

            if (Object.keys(cart).length === 0) {
                cartBody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4">Keranjang kosong</td></tr>';
            }

            for (const productId in cart) {
                const item = cart[productId];
                const totalPrice = item.price * item.quantity;
                subtotal += totalPrice;

                const row = document.createElement('tr');
                row.innerHTML = `
                    <td>
                        <span class="fw-bold small">${item.name}</span><br>
                        <small class="text-muted">Rp ${formatRupiah(item.price)}</small>
                    </td>
                    <td class="align-middle" style="width: 165px;">
                        <div class="d-flex align-items-center justify-content-center">
                            <button type="button" class="btn btn-sm btn-outline-secondary px-2" onclick="updateQuantity(${productId}, -1)">-</button>
                            <input type="number" min="1" class="form-control form-control-sm text-center fw-bold mx-1" style="width: 58px;" value="${item.quantity}" onchange="setQuantity(${productId}, this.value)">
                            <button type="button" class="btn btn-sm btn-outline-secondary px-2" onclick="updateQuantity(${productId}, 1)">+</button>
                        </div>
                    </td>
                    <td class="text-end align-middle fw-bold small">Rp ${formatRupiah(totalPrice)}</td>
                `;
                cartBody.appendChild(row);

                hiddenItemsDiv.innerHTML += `
                    <input type="hidden" name="items[${itemIndex}][product_id]" value="${productId}">
                    <input type="hidden" name="items[${itemIndex}][quantity]" value="${item.quantity}">
                    <input type="hidden" name="items[${itemIndex}][unit_price]" value="${item.price}">
                    <input type="hidden" name="items[${itemIndex}][total_price]" value="${totalPrice}">
                `;
                itemIndex++;
            }
            document.getElementById('cart-subtotal').innerText = `Rp ${formatRupiah(subtotal)}`;
            document.getElementById('cart-total').innerText = `Rp ${formatRupiah(subtotal)}`;
            document.getElementById('total_amount_hidden').value = subtotal;
        }

        window.updateQuantity = function(productId, change) {
            if (cart[productId]) {
                // [PERBAIKAN LOGIKA] Pastikan quantity dibaca sebagai Integer sebelum ditambah/dikurang
                cart[productId].quantity = parseInt(cart[productId].quantity) + parseInt(change);

                if (cart[productId].quantity <= 0) {
                    delete cart[productId];
                }
                renderCart();
            }
        }

        window.setQuantity = function(productId, rawValue) {
            if (!cart[productId]) return;
            const parsed = parseInt(rawValue, 10);
            if (isNaN(parsed) || parsed <= 0) {
                delete cart[productId];
            } else {
                cart[productId].quantity = parsed;
            }
            renderCart();
        }

        function formatRupiah(angka) {
            // Mengatasi NaN, pastikan selalu berupa angka yang valid
            if (isNaN(angka)) return "0";
            return new Intl.NumberFormat('id-ID').format(angka);
        }

        document.querySelectorAll('.product-card').forEach(card => {
            card.addEventListener('click', function() {
                const id = this.dataset.id;
                const name = this.dataset.name;
                const price = this.dataset.price;
                addToCart(id, name, price);
            });
        });

        document.getElementById('product-search').addEventListener('keyup', function() {
            const filter = this.value.toLowerCase();
            document.querySelectorAll('.product-card').forEach(card => {
                const productName = card.dataset.name.toLowerCase();
                productName.includes(filter) ? card.style.display = '' : card.style.display = 'none';
            });
        });

        // Memuat data awal dari elemen HTML ke keranjang
        const initialDataEl = document.getElementById('initial-transaction-data');
        if (initialDataEl && initialDataEl.dataset.items) {
            const initialItems = JSON.parse(initialDataEl.dataset.items);
            initialItems.forEach(item => {
                cart[item.product_id] = {
                    name: item.product.name,
                    price: parseFloat(item.unit_price),
                    // [PERBAIKAN LOGIKA] Pastikan data dari database dikonversi ke Integer (bukan String)
                    quantity: parseInt(item.quantity)
                };
            });
        }

        renderCart(); // Render keranjang dengan data awal

        // Countdown 6 Menit untuk halaman Edit Kasir (berbasis sisa detik dari server)
        const countdownBanner = document.getElementById('kasir-edit-countdown-banner');
        const timerText = document.getElementById('kasir-edit-timer-text');
        const timerBadge = document.getElementById('kasir-edit-timer-badge');
        const submitBtn = document.getElementById('btn-submit-edit');

        if (countdownBanner && timerText) {
            let remaining = parseInt(countdownBanner.dataset.remainingSeconds || '0', 10);

            function renderCountdown() {
                if (remaining <= 0) {
                    timerText.textContent = '00:00';
                    countdownBanner.classList.remove('alert-warning');
                    countdownBanner.classList.add('alert-danger');
                    if (timerBadge) {
                        timerBadge.classList.remove('bg-dark');
                        timerBadge.classList.add('bg-danger');
                    }
                    if (submitBtn) {
                        submitBtn.disabled = true;
                        submitBtn.innerHTML = '<i class="fas fa-lock me-2"></i> WAKTU EDIT 6 MENIT HABIS';
                    }
                    return false;
                }

                const mins = String(Math.floor(remaining / 60)).padStart(2, '0');
                const secs = String(remaining % 60).padStart(2, '0');
                timerText.textContent = mins + ':' + secs;
                return true;
            }

            if (renderCountdown()) {
                const intervalId = setInterval(function() {
                    remaining -= 1;
                    if (!renderCountdown()) {
                        clearInterval(intervalId);
                    }
                }, 1000);
            }
        }
    });
</script>
@endpush