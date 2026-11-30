<?php

namespace App\Models;

use App\Traits\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Convite para entrar em uma escola, com o papel que o convidado recebe.
 */
class SchoolInvite extends Model
{
    use BelongsToSchool;

    protected $fillable = [
        'school_id',
        'created_by',
        'code',
        'role',
        'email',
        'max_uses',
        'uses',
        'expires_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'max_uses' => 'integer',
        'uses' => 'integer',
    ];

    public static function generateCode(): string
    {
        do {
            $code = Str::upper(Str::random(10));
        } while (static::withoutGlobalScopes()->where('code', $code)->exists());

        return $code;
    }

    public function school()
    {
        return $this->belongsTo(School::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Convites que ainda podem ser usados.
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->whereColumn('uses', '<', 'max_uses')
            ->where(function (Builder $q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    public function isUsable(): bool
    {
        if ($this->uses >= $this->max_uses) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    /**
     * O convite pode ter sido emitido para um e-mail especifico.
     */
    public function matchesEmail(?string $email): bool
    {
        if (blank($this->email)) {
            return true;
        }

        return Str::lower((string) $email) === Str::lower($this->email);
    }

    public function markUsed(): void
    {
        $this->increment('uses');
    }
}
