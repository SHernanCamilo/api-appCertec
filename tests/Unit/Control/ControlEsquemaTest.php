<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ControlEsquemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Conexión 'control' sobre SQLite en memoria: no toca MySQL
        config(['database.connections.control' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge('control');

        $this->artisan('migrate', [
            '--database' => 'control',
            '--path' => 'database/migrations/control',
        ])->run();
    }

    private function crearEmpresa(): int
    {
        return (int) DB::connection('control')->table('empresas')->insertGetId([
            'nombre' => 'Empresa Prueba',
            'prefijo' => 'EP',
        ]);
    }

    private function insertarConexion(int $empresaId): void
    {
        DB::connection('control')->table('empresa_conexiones')->insert([
            'empresa_id' => $empresaId,
            'host' => 'localhost',
            'base_datos' => 'bd',
            'usuario' => 'u',
        ]);
    }

    public function test_existen_las_cinco_tablas(): void
    {
        foreach (['empresas', 'empresa_conexiones', 'empresa_azure_apps', 'empresa_configuraciones', 'control_auditoria'] as $tabla) {
            $this->assertTrue(Schema::connection('control')->hasTable($tabla), $tabla);
        }
    }

    public function test_no_permite_dos_conexiones_para_la_misma_empresa(): void
    {
        $id = $this->crearEmpresa();
        $this->insertarConexion($id);

        $this->expectException(QueryException::class);
        $this->insertarConexion($id);
    }

    public function test_no_permite_dos_apps_con_mismo_empresa_y_proposito(): void
    {
        $id = $this->crearEmpresa();
        $fila = ['empresa_id' => $id, 'proposito' => 'login'];
        DB::connection('control')->table('empresa_azure_apps')->insert($fila);

        $this->expectException(QueryException::class);
        DB::connection('control')->table('empresa_azure_apps')->insert($fila);
    }

    public function test_no_permite_borrar_empresa_con_conexion(): void
    {
        $id = $this->crearEmpresa();
        $this->insertarConexion($id);

        $this->expectException(QueryException::class);
        DB::connection('control')->table('empresas')->where('id', $id)->delete();
    }

    public function test_auditoria_acepta_detalle_json(): void
    {
        $detalle = ['campo' => 'valor', 'anidado' => ['n' => 5, 'lista' => ['a', 'b'], 'ok' => true]];
        DB::connection('control')->table('control_auditoria')->insert([
            'accion' => 'crear',
            'entidad' => 'empresa',
            'detalle' => json_encode($detalle),
        ]);
        $fila = DB::connection('control')->table('control_auditoria')->first();
        $leido = json_decode($fila->detalle, true);
        $this->assertSame($detalle, $leido);
        $this->assertSame('b', $leido['anidado']['lista'][1]);
        $this->assertSame(5, $leido['anidado']['n']);
    }

    public function test_unicidad_configuracion_con_empresa_no_nula(): void
    {
        $id = $this->crearEmpresa();
        $fila = ['empresa_id' => $id, 'grupo' => 'g', 'clave' => 'k'];
        DB::connection('control')->table('empresa_configuraciones')->insert($fila);
        $this->expectException(QueryException::class);
        DB::connection('control')->table('empresa_configuraciones')->insert($fila);
    }

    public function test_down_elimina_las_cinco_tablas(): void
    {
        $this->artisan('migrate:rollback', [
            '--database' => 'control',
            '--path' => 'database/migrations/control',
        ])->run();
        foreach (['empresas', 'empresa_conexiones', 'empresa_azure_apps', 'empresa_configuraciones', 'control_auditoria'] as $tabla) {
            $this->assertFalse(Schema::connection('control')->hasTable($tabla), $tabla);
        }
    }
}
