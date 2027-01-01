<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 日常点検の項目 */
class CheckItem extends Model
{
    public const TYPE_OK = 'ok';

    public const TYPE_NUMBER = 'number';

    protected $fillable = ['machine_id', 'label', 'hint', 'type', 'unit', 'min', 'max', 'position', 'active'];

    protected function casts(): array
    {
        return ['min' => 'float', 'max' => 'float', 'active' => 'boolean'];
    }

    public function inRange(float $value): bool
    {
        return ($this->min === null || $value >= $this->min) && ($this->max === null || $value <= $this->max);
    }

    /** 正常範囲の表示（例: 0.5〜0.7 MPa）。範囲が無ければ null */
    public function rangeLabel(): ?string
    {
        return match (true) {
            $this->min !== null && $this->max !== null => "{$this->min}〜{$this->max}{$this->unit}",
            $this->min !== null => "{$this->min}{$this->unit}以上",
            $this->max !== null => "{$this->max}{$this->unit}以下",
            default => null,
        };
    }
}
