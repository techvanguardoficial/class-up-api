<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A tabela foi desenhada para a Evolution API (instanceId, apikey,
     * integration WHATSAPP-BAILEYS). A WAHA trabalha com sessoes nomeadas,
     * um engine e um status proprio, entao as colunas passam a refletir isso.
     */
    public function up(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->renameColumn('instance_name', 'session_name');
            $table->renameColumn('profile_name', 'me_push_name');
        });

        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->dropColumn([
                'instance_id',
                'api_key',
                'owner',
                'profile_picture_url',
                'profile_status',
                'integration',
            ]);
        });

        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->string('me_id')->nullable()->after('session_name');
            $table->string('engine')->nullable()->after('me_push_name');
            $table->timestamp('last_status_at')->nullable()->after('status');
        });

        // Os status da WAHA (STOPPED, STARTING, SCAN_QR_CODE, WORKING,
        // FAILED, ...) nao cabem no enum anterior.
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->string('status')->default('STOPPED')->change();
        });

        // Valores da Evolution convertidos para o vocabulario da WAHA.
        \Illuminate\Support\Facades\DB::table('whatsapp_instances')
            ->where('status', 'connected')->update(['status' => 'WORKING']);
        \Illuminate\Support\Facades\DB::table('whatsapp_instances')
            ->whereIn('status', ['connecting', 'pending'])->update(['status' => 'STARTING']);
        \Illuminate\Support\Facades\DB::table('whatsapp_instances')
            ->where('status', 'disconnected')->update(['status' => 'STOPPED']);
    }

    public function down(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->dropColumn(['me_id', 'engine', 'last_status_at']);
        });

        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->renameColumn('session_name', 'instance_name');
            $table->renameColumn('me_push_name', 'profile_name');
            $table->string('instance_id')->nullable();
            $table->string('api_key')->nullable();
            $table->string('owner')->nullable();
            $table->string('profile_picture_url')->nullable();
            $table->text('profile_status')->nullable();
            $table->string('integration')->default('WHATSAPP-BAILEYS');
        });

        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->enum('status', ['pending', 'connecting', 'connected', 'disconnected'])
                ->default('pending')
                ->change();
        });
    }
};
