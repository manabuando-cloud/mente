<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** 日常点検1回分 */
class Check extends Model
{
    protected $fillable = ['machine_id', 'user_id', 'inspector', 'seconds', 'via_qr', 'photo_item_id', 'photo_path', 'checked_at'];

    protected function casts(): array
    {
        return ['via_qr' => 'boolean', 'checked_at' => 'datetime', 'seconds' => 'integer'];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(CheckResult::class);
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? Storage::disk(config('navi.photos_disk'))->url($this->photo_path) : null;
    }
}
