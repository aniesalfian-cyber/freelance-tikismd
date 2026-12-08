<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeofenceEvent extends Model
{
    public const TYPE_OFFICE_CHECKOUT = 'AUTO_CHECKOUT_OFFICE';
    public const TYPE_LOCATION_CHECKIN = 'AUTO_CHECKIN_LOCATION';
    public const TYPE_LOCATION_CHECKOUT = 'AUTO_CHECKOUT_LOCATION';

    public const TYPE_LABELS = [
        self::TYPE_OFFICE_CHECKOUT => 'Keluar Kantor (Berangkat)',
        self::TYPE_LOCATION_CHECKIN => 'Masuk Radius Lokasi',
        self::TYPE_LOCATION_CHECKOUT => 'Keluar Radius Lokasi',
    ];

    protected $fillable = [
        'client_event_uuid',
        'user_id',
        'outlet_id',
        'origin_outlet_id',
        'task_assignment_id',
        'work_date',
        'event_type',
        'recorded_at',
        'synced_at',
        'latitude',
        'longitude',
        'accuracy_meters',
        'distance_meters',
        'radius_meters_snapshot',
        'related_checkin_event_id',
        'dwell_seconds',
        'travel_distance_km',
        'travel_duration_minutes',
        'is_offline_queued',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'recorded_at' => 'datetime',
            'synced_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_meters' => 'float',
            'distance_meters' => 'integer',
            'radius_meters_snapshot' => 'integer',
            'dwell_seconds' => 'integer',
            'travel_distance_km' => 'float',
            'travel_duration_minutes' => 'integer',
            'is_offline_queued' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function originOutlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class, 'origin_outlet_id');
    }

    public function taskAssignment(): BelongsTo
    {
        return $this->belongsTo(TaskAssignment::class);
    }

    public function relatedCheckin(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_checkin_event_id');
    }

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->event_type] ?? $this->event_type;
    }

    public function dwellMinutesFormatted(): ?string
    {
        if ($this->dwell_seconds === null) {
            return null;
        }
        $mins = (int) floor($this->dwell_seconds / 60);
        $secs = $this->dwell_seconds % 60;

        return $mins > 0 ? "{$mins}m {$secs}d" : "{$secs} detik";
    }
}
