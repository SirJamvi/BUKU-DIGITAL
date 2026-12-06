<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverTripConfirmation extends Model
{
    use HasFactory;

    protected $table = 'driver_trip_confirmations';

    protected $fillable = [
        'business_id',
        'branch_id',
        'driver_id',
        'delivery_trip_code',
        'trip_date',
        'pos_created_at',
        'confirmed_at',
        'prep_duration_minutes',
        'sla_status',
        'is_tarpaulin_required',
        'tarpaulin_checked',
        'photo_url',
        'order_count',
        'total_balls',
        'notes',
    ];

    protected $casts = [
        'business_id'           => 'integer',
        'branch_id'             => 'integer',
        'driver_id'             => 'integer',
        'trip_date'             => 'date',
        'pos_created_at'        => 'datetime',
        'confirmed_at'          => 'datetime',
        'prep_duration_minutes' => 'integer',
        'is_tarpaulin_required' => 'boolean',
        'tarpaulin_checked'     => 'boolean',
        'order_count'           => 'integer',
        'total_balls'           => 'integer',
    ];
}
