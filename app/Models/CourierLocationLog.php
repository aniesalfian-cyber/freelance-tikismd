<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourierLocationLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'work_date',
        'recorded_at',
        'latitude',
        'longitude',
        'accuracy_meters',
        'distance_from_office_meters',
        'is_outside_office',
        'source',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'recorded_at' => 'datetime',
            'created_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_meters' => 'float',
            'distance_from_office_meters' => 'integer',
            'is_outside_office' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
