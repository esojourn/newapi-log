<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChannelCostBill extends Model
{
    protected $connection = 'alerts';

    protected $fillable = ['supplier_id', 'window_start_at', 'window_end_at', 'file_name', 'unassigned'];

    protected $casts = [
        'window_start_at' => 'datetime',
        'window_end_at' => 'datetime',
        'unassigned' => 'array',
    ];

    public function records()
    {
        return $this->hasMany(ChannelCostRecord::class, 'supplier_bill_id');
    }
}
