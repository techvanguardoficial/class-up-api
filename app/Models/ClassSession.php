<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\BelongsToSchool;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClassSession extends Model
{
    use HasFactory, BelongsToSchool, SoftDeletes;

    protected $table = 'class_sessions';

    protected $fillable = [
        'school_id',
        'name',
        'instructor_id',
        'classroom_id',
        'subject_id',
        'start_time',
        'end_time',
        'days',
        'modality',
        'color',
    ];

    protected $casts = [
        'days' => 'array',
    ];

    /**
     * Dias da semana, em minusculas e em ingles.
     *
     * Esse e o formato canonico porque e o que a tela de aulas usa nos
     * botoes e o que o calendario compara. A tela gravava capitalizado
     * ("Tuesday") e o que foi semeado direto no banco ficou minusculo,
     * entao a mesma semana podia aparecer de dois jeitos. A normalizacao
     * fica aqui, e nao no controller, para valer para qualquer coisa que
     * grave uma aula.
     */
    public const DAYS = [
        'monday',
        'tuesday',
        'wednesday',
        'thursday',
        'friday',
        'saturday',
        'sunday',
    ];

    /** @param  mixed  $days */
    public static function normalizeDays($days): array
    {
        if (! is_array($days)) {
            return [];
        }

        return array_values(array_unique(array_map(
            fn ($day) => is_string($day) ? strtolower(trim($day)) : $day,
            $days
        )));
    }

    protected function setDaysAttribute($days): void
    {
        $this->attributes['days'] = json_encode(static::normalizeDays($days));
    }

    public function instructor()
    {
        return $this->belongsTo(Instructor::class);
    }

    public function classroom()
    {
        return $this->belongsTo(Classroom::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class);
    }
}
