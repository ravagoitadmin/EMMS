<?php

namespace App\Models;

use App\Services\AppSheet\AppSheetClient;
use Database\Factories\InspectionChecklistItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One task of a checklist template (the AppSheet "checklist_items" tab); appsheet_id is its chki_id there.
 */
class InspectionChecklistItem extends Model
{
    /** @use HasFactory<InspectionChecklistItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'inspection_checklist_id',
        'appsheet_id',
        'name',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (InspectionChecklistItem $item): void {
            $item->appsheet_id ??= AppSheetClient::newId();
        });
    }

    public function checklist(): BelongsTo
    {
        return $this->belongsTo(InspectionChecklist::class, 'inspection_checklist_id');
    }
}
