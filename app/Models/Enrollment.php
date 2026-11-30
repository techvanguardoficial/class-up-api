<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\BelongsToSchool;

class Enrollment extends Model
{
    use SoftDeletes, BelongsToSchool;

    protected $fillable = ['school_id', 'student_id', 'classroom_id', 'status', 'year'];

    protected static function boot()
    {
        parent::boot();

        // A ocupacao da turma e recalculada a partir da contagem real, em
        // vez de somada e subtraida: a troca de turma e a mudanca de
        // status tambem mexem na ocupacao, e increment/decrement nao
        // davam conta disso.
        $sync = function (Enrollment $enrollment) {
            // Busca a turma pelo id atual em vez de usar a relacao: numa
            // troca de turma a relacao ainda esta carregada com a antiga.
            $ids = array_unique(array_filter([
                $enrollment->classroom_id,
                $enrollment->getOriginal('classroom_id'),
            ]));

            foreach ($ids as $id) {
                Classroom::withoutGlobalScopes()->find($id)?->syncEnrolledCount();
            }
        };

        static::saved($sync);
        static::deleted($sync);
        static::restored($sync);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function classroom()
    {
        return $this->belongsTo(Classroom::class);
    }

    public function grades()
    {
        return $this->hasMany(Grade::class);
    }
}
