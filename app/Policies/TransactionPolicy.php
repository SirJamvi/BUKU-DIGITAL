<?php

namespace App\Policies;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class TransactionPolicy
{
    /**
     * Tentukan apakah pengguna dapat memperbarui model.
     */
    public function update(User $user, Transaction $transaction): bool
    {
        if ($user->hasRole('admin')) {
            return (int) $user->business_id === (int) $transaction->business_id
                && $transaction->status !== 'cancelled'
                && empty($transaction->voided_at);
        }

        return $transaction->isEditableByKasir($user);
    }
}