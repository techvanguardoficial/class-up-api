<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nenhuma das tabelas academicas tinha chave unica, so a chave
     * primaria: dava para matricular o mesmo aluno duas vezes na mesma
     * turma, lancar a mesma presenca varias vezes (o que distorce
     * qualquer relatorio de frequencia), repetir a nota do mesmo periodo
     * e vincular o mesmo responsavel ao mesmo aluno N vezes.
     *
     * deleted_at entra no indice nas tabelas com exclusao logica: no
     * MySQL cada NULL e distinto, de modo que o indice admite uma linha
     * viva e quantas apagadas houver por chave de negocio.
     *
     * As duplicatas existentes sao resolvidas antes do indice: a mais
     * antiga de cada grupo fica viva e as outras sao apagadas
     * logicamente com carimbos distintos (o pivo de responsaveis, que
     * nao tem exclusao logica nem registros filhos, perde as extras).
     */
    private array $keys = [
        'enrollments' => ['student_id', 'classroom_id', 'year'],
        'attendances' => ['class_session_id', 'student_id', 'date'],
        'grades' => ['enrollment_id', 'subject_id', 'period'],
    ];

    public function up(): void
    {
        foreach ($this->keys as $table => $columns) {
            $this->softDeleteDuplicates($table, $columns);

            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns) {
                $blueprint->unique([...$columns, 'deleted_at'], $this->indexName($table));
            });
        }

        $this->deleteGuardianStudentDuplicates();

        Schema::table('guardian_student', function (Blueprint $table) {
            $table->unique(['guardian_id', 'student_id'], 'guardian_student_unique');
        });
    }

    public function down(): void
    {
        foreach ($this->keys as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropUnique($this->indexName($table));
            });
        }

        Schema::table('guardian_student', function (Blueprint $table) {
            $table->dropUnique('guardian_student_unique');
        });
    }

    private function indexName(string $table): string
    {
        return $table . '_unique';
    }

    /**
     * Mantem a linha viva mais antiga de cada chave e apaga logicamente
     * as demais, com deleted_at distinto para nao colidir no indice.
     */
    private function softDeleteDuplicates(string $table, array $columns): void
    {
        $duplicates = DB::table($table)
            ->select($columns)
            ->whereNull('deleted_at')
            ->groupBy($columns)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $offset = 0;

        foreach ($duplicates as $duplicate) {
            $ids = DB::table($table)
                ->whereNull('deleted_at')
                ->where((array) $duplicate)
                ->orderBy('id')
                ->pluck('id')
                ->slice(1);

            foreach ($ids as $id) {
                DB::table($table)
                    ->where('id', $id)
                    ->update(['deleted_at' => now()->subSeconds(++$offset)]);
            }
        }
    }

    private function deleteGuardianStudentDuplicates(): void
    {
        $duplicates = DB::table('guardian_student')
            ->select('guardian_id', 'student_id')
            ->groupBy('guardian_id', 'student_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $ids = DB::table('guardian_student')
                ->where('guardian_id', $duplicate->guardian_id)
                ->where('student_id', $duplicate->student_id)
                ->orderBy('id')
                ->pluck('id')
                ->slice(1);

            DB::table('guardian_student')->whereIn('id', $ids)->delete();
        }
    }
};
