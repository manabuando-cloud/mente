<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FollowUp extends Model
{
    public const PLANNED = 'planned';

    public const DONE = 'done';

    public const DISMISSED = 'dismissed';

    protected $fillable = ['trouble_case_id', 'status', 'due_on', 'note', 'updated_by'];

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d'];
    }

    public function troubleCase(): BelongsTo
    {
        return $this->belongsTo(TroubleCase::class);
    }
}
