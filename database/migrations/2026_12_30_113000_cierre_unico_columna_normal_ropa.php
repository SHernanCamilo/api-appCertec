<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * En bases que ya aplicaron cierre_unico como columna generada, la convierte
 * en columna normal para que MariaDB y el guardado de la aplicación coincidan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('inv_ropa_inventarios')) {
            return;
        }

        if ($this->esGenerada()) {
            $indices = collect(DB::select('SHOW INDEX FROM inv_ropa_inventarios'))
                ->pluck('Key_name')
                ->unique();

            if ($indices->contains('inv_ropa_inv_cierre_unico')) {
                Schema::table('inv_ropa_inventarios', function (Blueprint $table) {
                    $table->dropUnique('inv_ropa_inv_cierre_unico');
                });
            }

            Schema::table('inv_ropa_inventarios', function (Blueprint $table) {
                $table->dropColumn('cierre_unico');
            });
        }

        if (! Schema::hasColumn('inv_ropa_inventarios', 'cierre_unico')) {
            Schema::table('inv_ropa_inventarios', function (Blueprint $table) {
                $table->string('cierre_unico', 32)->nullable()->after('periodo');
            });
        }

        DB::table('inv_ropa_inventarios')
            ->where('estado', 1)
            ->whereNotNull('id_unidad_funcional')
            ->whereNotNull('periodo')
            ->update([
                'cierre_unico' => DB::raw("CONCAT(id_unidad_funcional, '-', periodo)"),
            ]);

        DB::table('inv_ropa_inventarios')
            ->where(function ($query) {
                $query->where('estado', '!=', 1)
                    ->orWhereNull('id_unidad_funcional')
                    ->orWhereNull('periodo');
            })
            ->update(['cierre_unico' => null]);

        $indices = collect(DB::select('SHOW INDEX FROM inv_ropa_inventarios'))
            ->pluck('Key_name')
            ->unique();

        if (! $indices->contains('inv_ropa_inv_cierre_unico')) {
            Schema::table('inv_ropa_inventarios', function (Blueprint $table) {
                $table->unique('cierre_unico', 'inv_ropa_inv_cierre_unico');
            });
        }
    }

    public function down(): void
    {
        // La columna normal se conserva: el único de cierre sigue vigente.
    }

    private function esGenerada(): bool
    {
        if (! Schema::hasColumn('inv_ropa_inventarios', 'cierre_unico')) {
            return false;
        }

        $columna = DB::selectOne("
            SELECT EXTRA, GENERATION_EXPRESSION
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'inv_ropa_inventarios'
              AND COLUMN_NAME = 'cierre_unico'
        ");

        $extra = strtolower((string) ($columna->EXTRA ?? ''));
        $expresion = (string) ($columna->GENERATION_EXPRESSION ?? '');

        return str_contains($extra, 'generated') || $expresion !== '';
    }
};
