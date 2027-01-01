<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaintenancePlan extends Model
{
    /** 定期点検。対応履歴に点検の記録が入ると実施日が自動で進む */
    public const KIND_INSPECTION = 'inspection';

    /** それ以外の定期作業（清掃・給油・部品交換など） */
    public const KIND_CUSTOM = 'custom';

    /** 手配の方法: 保守契約 / 都度依頼 / 社内で実施 */
    public const ARRANGEMENTS = ['contract', 'spot', 'self'];

    protected $fillable = ['machine_id', 'title', 'kind', 'interval_months', 'last_done_on', 'active', 'note', 'updated_by', 'arrangement', 'contract_until', 'booked_on'];

    protected $attributes = ['active' => true, 'kind' => self::KIND_CUSTOM];

    protected function casts(): array
    {
        return ['last_done_on' => 'date:Y-m-d', 'contract_until' => 'date:Y-m-d', 'booked_on' => 'date:Y-m-d', 'active' => 'boolean', 'interval_months' => 'integer'];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}
