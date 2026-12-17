<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TikiDrsBatch extends Model
{
    protected $fillable = [
        'drs_number',
        'sta_code',
        'drs_date',
        'tiki_courier_code',
        'tiki_courier_name',
        'user_id',
        'imported_by',
        'source_filename',
        'total_awb',
        'pod_count',
        'dex_count',
        'pending_count',
        'pod_rate',
        'total_actual_weight',
        'total_chargeable_weight',
        'total_cod_value',
        'total_dfod_value',
        'first_update_at',
        'last_update_at',
        'delivery_span_minutes',
        'avg_awb_per_hour',
        'product_breakdown',
        'status_breakdown',
        'performance_grade',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'drs_date' => 'date',
            'first_update_at' => 'datetime',
            'last_update_at' => 'datetime',
            'total_awb' => 'integer',
            'pod_count' => 'integer',
            'dex_count' => 'integer',
            'pending_count' => 'integer',
            'pod_rate' => 'float',
            'total_actual_weight' => 'float',
            'total_chargeable_weight' => 'float',
            'total_cod_value' => 'float',
            'total_dfod_value' => 'float',
            'delivery_span_minutes' => 'integer',
            'avg_awb_per_hour' => 'float',
            'product_breakdown' => 'array',
            'status_breakdown' => 'array',
        ];
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TikiDrsItem::class, 'tiki_drs_batch_id')->orderBy('line_no');
    }

    public static function gradeForPodRate(float $podRate): string
    {
        return match (true) {
            $podRate >= 95.0 => 'A',
            $podRate >= 88.0 => 'B',
            $podRate >= 78.0 => 'C',
            $podRate >= 65.0 => 'D',
            default => 'E',
        };
    }

    public static function badgeForGrade(string $grade): string
    {
        return match ($grade) {
            'A' => 'badge-success',
            'B' => 'badge-info',
            'C' => 'badge-warning',
            'D', 'E' => 'badge-danger',
            default => 'badge-muted',
        };
    }

    public function spanFormatted(): string
    {
        $mins = (int) $this->delivery_span_minutes;
        if ($mins <= 0) {
            return '-';
        }
        $h = intdiv($mins, 60);
        $m = $mins % 60;

        return $h > 0 ? ($m > 0 ? "{$h}j {$m}m" : "{$h}j") : "{$m}m";
    }
}
