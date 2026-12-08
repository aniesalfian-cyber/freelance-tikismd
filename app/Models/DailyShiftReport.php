<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyShiftReport extends Model
{
    protected $fillable = [
        'user_id',
        'report_date',
        'auto_office_checkout_at',
        'total_tasks',
        'berhasil_count',
        'gagal_count',
        'transfer_count',
        'pickup_kosong_count',
        'discrepancy_count',
        'total_travel_distance_km',
        'total_travel_duration_minutes',
        'total_visits_count',
        'is_late_submission',
        'courier_notes',
        'submitted_at',
        'submitted_latitude',
        'submitted_longitude',
    ];

    protected function casts(): array
    {
        return [
            'report_date' => 'date',
            'auto_office_checkout_at' => 'datetime',
            'submitted_at' => 'datetime',
            'is_late_submission' => 'boolean',
            'submitted_latitude' => 'float',
            'submitted_longitude' => 'float',
            'total_travel_distance_km' => 'float',
            'total_travel_duration_minutes' => 'integer',
            'total_visits_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
