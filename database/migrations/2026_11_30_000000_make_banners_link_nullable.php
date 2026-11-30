<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A validação do BannerController trata "link" como opcional, mas a coluna
     * era NOT NULL sem default, o que fazia o insert falhar (MySQL 1364).
     */
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->string('link')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->string('link')->nullable(false)->change();
        });
    }
};
