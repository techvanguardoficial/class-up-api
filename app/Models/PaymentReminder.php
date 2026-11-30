<?php

namespace App\Models;

use App\Traits\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * Aviso de cobranca enviado (ou tentado) para um responsavel.
 */
class PaymentReminder extends Model
{
    use BelongsToSchool;

    public const RECIPIENT_GUARDIAN = 'guardian';
    public const RECIPIENT_SCHOOL = 'school';

    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'school_id',
        'payment_id',
        'guardian_id',
        'channel',
        'recipient',
        'status',
        'phone',
        'chat_id',
        'days_overdue',
        'message',
        'external_id',
        'error',
        'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'days_overdue' => 'integer',
    ];

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function guardian()
    {
        return $this->belongsTo(Guardian::class);
    }
}
