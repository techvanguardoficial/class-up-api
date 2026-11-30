<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\BelongsToSchool;

class Classroom extends Model
{
    use SoftDeletes, BelongsToSchool;

    protected $fillable = ['school_id', 'instructor_id', 'name', 'capacity', 'enrolled', 'year', 'shift', 'level'];

    protected $casts = [
        'capacity' => 'integer',
        'enrolled' => 'integer',
    ];

    public function instructor()
    {
        return $this->belongsTo(Instructor::class);
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function students()
    {
        return $this->hasManyThrough(Student::class, Enrollment::class, 'classroom_id', 'id', 'id', 'student_id');
    }

    public function classSessions()
    {
        return $this->hasMany(ClassSession::class);
    }

    /**
     * Vagas ocupadas: matriculas ativas e nao apagadas.
     *
     * Contado na hora, sem passar pela coluna enrolled, porque e esta
     * contagem que decide se ainda cabe aluno na turma.
     */
    public function activeEnrollmentsCount(): int
    {
        // Tira so o escopo de escola: withoutGlobalScopes() levaria
        // embora tambem o de exclusao logica, e matricula apagada
        // voltaria a contar como vaga ocupada.
        return Enrollment::withoutGlobalScope('school')
            ->where('classroom_id', $this->id)
            ->where('status', 'active')
            ->count();
    }

    public function hasVacancy(): bool
    {
        return $this->capacity === null || $this->activeEnrollmentsCount() < $this->capacity;
    }

    /**
     * Regrava a coluna enrolled a partir da contagem real.
     *
     * Antes ela era mantida por increment/decrement nos eventos da
     * matricula, o que nao sobrevive a delete em massa nem a
     * forceDelete: divergir era questao de tempo.
     */
    public function syncEnrolledCount(): void
    {
        static::withoutGlobalScope('school')
            ->whereKey($this->id)
            ->update(['enrolled' => $this->activeEnrollmentsCount()]);
    }
}
