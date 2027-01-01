<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckResult extends Model
{
    public $timestamps = false;

    protected $fillable = ['check_id', 'check_item_id', 'value', 'ok', 'comment', 'resolved_at', 'resolved_by', 'resolution'];

    protected function casts(): array
    {
        return ['value' => 'float', 'ok' => 'boolean', 'resolved_at' => 'datetime'];
    }

    public function check(): BelongsTo
    {
        return $this->belongsTo(Check::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CheckItem::class, 'check_item_id');
    }

    /** まだ処理していない異常 */
    public function scopeOpen(Builder $q): void
    {
        $q->where('ok', false)->whereNull('resolved_at');
    }
}
