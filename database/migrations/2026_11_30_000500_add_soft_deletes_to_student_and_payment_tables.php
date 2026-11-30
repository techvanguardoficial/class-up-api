<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aluno, pagamento e plano do aluno nao tinham exclusao logica, ao
     * contrario dos outros cadastros: apagar um aluno levava em cascata
     * matriculas, notas, frequencia e historico de pagamentos.
     */
    public function up(): void
    {
        foreach (['students', 'payments', 'student_payment_plans'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->softDeletes();
            });
        }
    }

    public function down(): void
    {
        foreach (['students', 'payments', 'student_payment_plans'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropSoftDeletes();
            });
        }
    }
};
