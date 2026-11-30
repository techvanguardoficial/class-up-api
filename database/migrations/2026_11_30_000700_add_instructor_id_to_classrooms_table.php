<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O model Classroom sempre declarou instructor_id em $fillable e a
     * relacao instructor(), mas a coluna nunca existiu: associar um
     * professor a turma era descartado em silencio e qualquer leitura de
     * $classroom->instructor estourava com coluna desconhecida.
     *
     * nullOnDelete porque apagar o professor nao pode levar a turma.
     */
    public function up(): void
    {
        Schema::table('classrooms', function (Blueprint $table) {
            $table->foreignId('instructor_id')
                ->nullable()
                ->after('school_id')
                ->constrained('instructors')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('classrooms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('instructor_id');
        });
    }
};
