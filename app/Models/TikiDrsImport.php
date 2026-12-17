<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TikiDrsImport extends Model
{
    protected $fillable = [
        'drs_number',
        'sta_code',
        'drs_date',
        'tiki_courier_code',
        'tiki_courier_name',
        'user_id',
        'total_resi',
        'pod_count',
        'dex_count',
        'other_status_count',
        'success_rate',
        'total_actual_weight',
        'total_chargeable_weight',
        'total_cod_value',
        'total_dfod_value',
        'first_update_at',
        'last_update_at',
        'imported_by',
        'original_filename',
    ];

    protected function casts(): array
    {
        return [
            'drs_date' => 'date',
            'total_resi' => 'integer',
            'pod_count' => 'integer',
            'dex_count' => 'integer',
            'other_status_count' => 'integer',
            'success_rate' => 'float',
            'total_actual_weight' => 'float',
            'total_chargeable_weight' => 'float',
            'total_cod_value' => 'float',
            'total_dfod_value' => 'float',
            'first_update_at' => 'datetime',
            'last_update_at' => 'datetime',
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
        return $this->hasMany(TikiDrsItem::class, 'tiki_drs_import_id');
    }

    public function gradeLabel(): string
    {
        return match (true) {
            $this->success_rate >= 95 => 'A',
            $this->success_rate >= 85 => 'B',
            $this->success_rate >= 70 => 'C',
            default => 'D',
        };
    }

    public function gradeBadge(): string
    {
        return match ($this->gradeLabel()) {
            'A' => 'badge-success',
            'B' => 'badge-info',
            'C' => 'badge-warning',
            default => 'badge-danger',
        };
    }
}
