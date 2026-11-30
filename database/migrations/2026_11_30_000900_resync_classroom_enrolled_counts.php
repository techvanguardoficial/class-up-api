<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A coluna classrooms.enrolled era mantida por increment/decrement
     * nos eventos da matricula, o que nao sobrevive a delete em massa,
     * a forceDelete nem a troca de turma. Agora ela e regravada a partir
     * da contagem real; esta migration acerta o que ja divergiu.
     */
    public function up(): void
    {
        DB::statement('
            UPDATE classrooms
            SET enrolled = (
                SELECT COUNT(*) FROM enrollments
                WHERE enrollments.classroom_id = classrooms.id
                  AND enrollments.deleted_at IS NULL
                  AND enrollments.status = "active"
            )
        ');
    }

    public function down(): void
    {
        // Nada a desfazer: o valor anterior era justamente o incorreto.
    }
};
