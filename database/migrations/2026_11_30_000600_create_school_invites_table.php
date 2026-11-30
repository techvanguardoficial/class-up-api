<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Schema\Blueprint as B;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Convites de uma escola.
     *
     * O registro publico deixa de criar escola com papel de admin: admin
     * passa a nascer de convite de outro admin (ou do comando
     * school:create), e o convite diz qual papel o novo usuario recebe.
     */
    public function up(): void
    {
        Schema::create('school_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('code')->unique();
            $table->string('role')->default('user');
            $table->string('email')->nullable();
            $table->unsignedSmallInteger('max_uses')->default(1);
            $table->unsignedSmallInteger('uses')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'role']);
        });

        // Usuarios existentes nao podem ser bloqueados pela verificacao de
        // e-mail que passa a valer agora.
        DB::table('users')->whereNull('email_verified_at')->update([
            'email_verified_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('school_invites');
    }
};
