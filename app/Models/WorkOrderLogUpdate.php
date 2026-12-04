<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkOrderLogUpdate extends Model
{
    /** Longest update note, in characters, whether typed in EMS or sent by email. */
    public const MAX_NOTE_LENGTH = 5000;

    protected $table = 'work_order_log_updates';

    protected $primaryKey = 'wolu_id';

    public $timestamps = false;

    protected $fillable = [
        'wolu_wo_id',
        'wolu_update_note',
        'wolu_attachments',
        'wolu_by',
        'wolu_dt',
        'wolu_source',
        'wolu_gmail_message_id',
        'wolu_gmail_thread_id',
        'wolu_sender_email',
        'wolu_reply_subject',
        'wolu_reply_token',
    ];

    protected function casts(): array
    {
        return [
            'wolu_attachments' => 'array',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'wolu_wo_id', 'wo_id');
    }

    public function by(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'wolu_by', 'user_id');
    }
}
