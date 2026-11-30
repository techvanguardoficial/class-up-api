<?php

namespace App\Models;

use App\Services\WahaService;
use App\Traits\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * Sessao de WhatsApp de uma escola na WAHA.
 */
class WhatsAppInstance extends Model
{
    use BelongsToSchool;

    protected $table = 'whatsapp_instances';

    protected $fillable = [
        'school_id',
        'session_name',
        'me_id',
        'me_push_name',
        'engine',
        'status',
        'last_status_at',
        'server_url',
        'webhook_url',
    ];

    protected $casts = [
        'last_status_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Sessao autenticada e pronta para enviar mensagens.
     */
    public function isWorking(): bool
    {
        return $this->status === WahaService::STATUS_WORKING;
    }

    /**
     * Aguardando leitura do QR code.
     */
    public function isWaitingQrCode(): bool
    {
        return $this->status === WahaService::STATUS_SCAN_QR_CODE;
    }

    /**
     * Guarda o status (e a conta logada) devolvido pela WAHA.
     */
    public function applyWahaState(array $session): self
    {
        $this->update([
            'status' => $session['status'] ?? $this->status,
            'engine' => $session['engine']['engine'] ?? $this->engine,
            'me_id' => $session['me']['id'] ?? null,
            'me_push_name' => $session['me']['pushName'] ?? null,
            'last_status_at' => now(),
        ]);

        return $this;
    }
}
