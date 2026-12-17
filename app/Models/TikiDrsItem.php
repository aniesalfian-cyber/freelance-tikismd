<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TikiDrsItem extends Model
{
    public const CAT_POD = 'pod';

    public const CAT_DEX = 'dex';

    public const CAT_OTHER = 'other';

    protected $fillable = [
        'tiki_drs_batch_id',
        'line_no',
        'sign_rec_no',
        'track_no',
        'product',
        'origin',
        'destination',
        'actual_weight',
        'chargeable_weight',
        'cod_value',
        'dfod_value',
        'status_code',
        'status_category',
        'updated_on',
        'last_update_from',
        'receive_by',
    ];

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'actual_weight' => 'float',
            'chargeable_weight' => 'float',
            'cod_value' => 'float',
            'dfod_value' => 'float',
            'updated_on' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(TikiDrsBatch::class, 'tiki_drs_batch_id');
    }

    public static function categorizeStatus(?string $status): string
    {
        $norm = strtoupper(trim((string) $status));
        if ($norm === '') {
            return self::CAT_OTHER;
        }
        if (str_starts_with($norm, 'POD')) {
            return self::CAT_POD;
        }
        if (str_starts_with($norm, 'DEX')) {
            return self::CAT_DEX;
        }

        return self::CAT_OTHER;
    }

    public function statusBadge(): string
    {
        return match ($this->status_category) {
            self::CAT_POD => 'badge-success',
            self::CAT_DEX => 'badge-danger',
            default => 'badge-warning',
        };
    }
}
