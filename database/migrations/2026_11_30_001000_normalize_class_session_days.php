<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deixa os dias da semana num unico formato: minusculas, em ingles.
 *
 * A tela de aulas gravava capitalizado ("Tuesday") e o que entrou direto
 * no banco ficou minusculo. Como a comparacao no calendario e por igualdade
 * de string, a mesma aula aparecia ou nao dependendo de quem a criou.
 *
 * Nao tem down: voltar significaria escolher a esmo quais linhas
 * recapitalizar, e o formato antigo era justamente o defeito.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('class_sessions')
            ->select('id', 'days')
            ->orderBy('id')
            ->chunk(200, function ($sessions) {
                foreach ($sessions as $session) {
                    $days = json_decode($session->days ?? '[]', true);

                    if (! is_array($days)) {
                        continue;
                    }

                    $normalized = array_values(array_unique(array_map(
                        fn ($day) => is_string($day) ? strtolower(trim($day)) : $day,
                        $days
                    )));

                    if ($normalized === $days) {
                        continue;
                    }

                    DB::table('class_sessions')
                        ->where('id', $session->id)
                        ->update(['days' => json_encode($normalized)]);
                }
            });
    }

    public function down(): void
    {
        // Sem volta: ver o comentario acima.
    }
};
