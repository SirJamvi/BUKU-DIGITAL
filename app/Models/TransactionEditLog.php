<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use App\Traits\BelongsToBusiness;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionEditLog extends Model
{
    use HasFactory, BelongsToBusiness, BelongsToBranch;

    protected $table = 'transaction_edit_logs';

    protected $fillable = [
        'business_id',
        'branch_id',
        'transaction_id',
        'edited_by',
        'editor_role',
        'edit_reason',
        'minutes_since_created',
        'seconds_since_created',
        'before_total',
        'after_total',
        'amount_diff',
        'before_payment_method',
        'after_payment_method',
        'before_payment_status',
        'after_payment_status',
        'before_customer_name',
        'after_customer_name',
        'before_items',
        'after_items',
        'changes_summary',
        'ip_address',
    ];

    protected $casts = [
        'minutes_since_created' => 'integer',
        'seconds_since_created' => 'integer',
        'before_total'          => 'float',
        'after_total'           => 'float',
        'amount_diff'           => 'float',
        'before_items'          => 'array',
        'after_items'           => 'array',
        'changes_summary'       => 'array',
    ];

    /**
     * Transaksi terkait (lintas cabang dalam 1 bisnis).
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transaction_id')->withoutGlobalScope('branch');
    }

    /**
     * Pengguna yang melakukan edit.
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    /**
     * Cabang transaksi.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Bisnis pemilik log.
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    /**
     * Label waktu jeda antara input pertama transaksi dengan waktu edit.
     */
    public function getElapsedLabelAttribute(): string
    {
        $seconds = $this->seconds_since_created;
        if ($seconds === null) {
            return '-';
        }

        if ($seconds < 60) {
            return $seconds . ' dtk setelah input';
        }

        $totalMinutes = intdiv($seconds, 60);
        $remSeconds = $seconds % 60;

        if ($totalMinutes < 60) {
            return $remSeconds > 0
                ? "{$totalMinutes} mnt {$remSeconds} dtk setelah input"
                : "{$totalMinutes} mnt setelah input";
        }

        $hours = intdiv($totalMinutes, 60);
        $remMinutes = $totalMinutes % 60;

        return $remMinutes > 0
            ? "{$hours} jam {$remMinutes} mnt setelah input"
            : "{$hours} jam setelah input";
    }
}
