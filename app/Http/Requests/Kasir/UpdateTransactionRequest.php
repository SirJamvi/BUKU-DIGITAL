<?php

namespace App\Http\Requests\Kasir;

class UpdateTransactionRequest extends StoreTransactionRequest
{
    /**
     * Aturan validasi pembaruan transaksi oleh Kasir (wajib menyertakan alasan edit).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['edit_reason'] = ['required', 'string', 'min:3', 'max:500'];

        return $rules;
    }

    /**
     * Pesan validasi kustom dalam Bahasa Indonesia.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'edit_reason.required' => 'Alasan edit transaksi wajib diisi.',
            'edit_reason.min'      => 'Alasan edit transaksi minimal 3 karakter.',
            'edit_reason.max'      => 'Alasan edit transaksi maksimal 500 karakter.',
            'items.required'       => 'Minimal harus ada 1 produk dalam transaksi.',
            'items.min'            => 'Minimal harus ada 1 produk dalam transaksi.',
        ];
    }
}
