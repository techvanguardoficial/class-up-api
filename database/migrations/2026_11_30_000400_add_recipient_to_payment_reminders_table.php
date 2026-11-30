<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Distingue o aviso enviado ao responsavel do aviso interno enviado ao
     * telefone da escola, quando nenhum responsavel tem telefone.
     */
    public function up(): void
    {
        Schema::table('payment_reminders', function (Blueprint $table) {
            $table->string('recipient')->default('guardian')->after('channel');
            $table->index(['school_id', 'recipient']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_reminders', function (Blueprint $table) {
            $table->dropIndex(['school_id', 'recipient']);
            $table->dropColumn('recipient');
        });
    }
};
