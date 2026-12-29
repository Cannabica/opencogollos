<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un indoor pasa a poder ser un espacio de cultivo al aire libre: balcón, terraza o exterior.
 *
 * - `type` queda en 'indoor' por default: los registros que ya existen no se tocan.
 * - `postal_code` y `sun_exposure` son opcionales y sólo aplican a los espacios al aire libre.
 * - Las medidas dejan de ser obligatorias: un balcón o un patio pueden no tenerlas cargadas.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('indoors', function (Blueprint $table) {
            if (! Schema::hasColumn('indoors', 'type')) {
                $table->string('type')->default('indoor')->after('name');
            }
            if (! Schema::hasColumn('indoors', 'postal_code')) {
                $table->string('postal_code')->nullable()->after('type');
            }
            if (! Schema::hasColumn('indoors', 'sun_exposure')) {
                $table->string('sun_exposure')->nullable()->after('postal_code');
            }

            $table->decimal('large', 8, 2)->nullable()->change();
            $table->decimal('width', 8, 2)->nullable()->change();
            $table->decimal('height', 8, 2)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hayMedidasVacias = DB::table('indoors')
            ->whereNull('large')
            ->orWhereNull('width')
            ->orWhereNull('height')
            ->exists();

        Schema::table('indoors', function (Blueprint $table) use ($hayMedidasVacias) {
            if (! $hayMedidasVacias) {
                $table->decimal('large', 8, 2)->nullable(false)->change();
                $table->decimal('width', 8, 2)->nullable(false)->change();
                $table->decimal('height', 8, 2)->nullable(false)->change();
            }

            foreach (['sun_exposure', 'postal_code', 'type'] as $column) {
                if (Schema::hasColumn('indoors', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
