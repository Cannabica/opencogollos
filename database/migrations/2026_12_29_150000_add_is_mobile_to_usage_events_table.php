<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Telemetría de uso desde el celular: un booleano derivado del User-Agent
     * (no se guarda el User-Agent). Las filas viejas quedan en null = «no sé».
     */
    public function up(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->boolean('is_mobile')->nullable()->after('action');
            $table->index(['is_mobile', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->dropIndex(['is_mobile', 'created_at']);
            $table->dropColumn('is_mobile');
        });
    }
};
