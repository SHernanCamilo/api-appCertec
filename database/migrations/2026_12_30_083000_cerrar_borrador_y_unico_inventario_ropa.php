<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Confirmar deja el borrador en estado 3, ya no editable.
 * Un solo inventario cerrado por unidad y periodo, también ante dos cierres a la vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('inv_ropa_inventarios')) {
            return;
        }

        DB::table('inv_ropa_inventarios as b')
            ->join('inv_ropa_inventarios as c', 'c.id_borrador', '=', 'b.id')
            ->where('b.estado', 2)
            ->update(['b.estado' => 3]);

        $duplicados = DB::table('inv_ropa_inventarios')
            ->select('id_unidad_funcional', 'periodo', DB::raw('COUNT(*) as total'))
            ->where('estado', 1)
            ->whereNotNull('id_unidad_funcional')
            ->whereNotNull('periodo')
            ->groupBy('id_unidad_funcional', 'periodo')
            ->having('total', '>', 1)
            ->get();

        if ($duplicados->isNotEmpty()) {
            throw new RuntimeException(
                'Hay inventarios de ropa cerrados repetidos para la misma unidad y periodo. Corrija esos registros antes de aplicar el único.'
            );
        }

        if (!Schema::hasColumn('inv_ropa_inventarios', 'cierre_unico')) {
            DB::statement("
                ALTER TABLE inv_ropa_inventarios
                ADD COLUMN cierre_unico VARCHAR(32)
                GENERATED ALWAYS AS (
                    CASE
                        WHEN estado = 1
                            AND id_unidad_funcional IS NOT NULL
                            AND periodo IS NOT NULL
                        THEN CONCAT(id_unidad_funcional, '-', periodo)
                        ELSE NULL
                    END
                ) STORED
            ");
        }

        $indices = collect(DB::select('SHOW INDEX FROM inv_ropa_inventarios'))
            ->pluck('Key_name')
            ->unique();

        if (!$indices->contains('inv_ropa_inv_cierre_unico')) {
            Schema::table('inv_ropa_inventarios', function (Blueprint $table) {
                $table->unique('cierre_unico', 'inv_ropa_inv_cierre_unico');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('inv_ropa_inventarios')) {
            return;
        }

        $indices = collect(DB::select('SHOW INDEX FROM inv_ropa_inventarios'))
            ->pluck('Key_name')
            ->unique();

        if ($indices->contains('inv_ropa_inv_cierre_unico')) {
            Schema::table('inv_ropa_inventarios', function (Blueprint $table) {
                $table->dropUnique('inv_ropa_inv_cierre_unico');
            });
        }

        if (Schema::hasColumn('inv_ropa_inventarios', 'cierre_unico')) {
            Schema::table('inv_ropa_inventarios', function (Blueprint $table) {
                $table->dropColumn('cierre_unico');
            });
        }

        DB::table('inv_ropa_inventarios')->where('estado', 3)->update(['estado' => 2]);
    }
};
