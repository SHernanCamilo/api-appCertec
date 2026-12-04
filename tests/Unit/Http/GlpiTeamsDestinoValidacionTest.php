<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Controllers\MesaServicio\GlpiTeamsDestinoController;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

class GlpiTeamsDestinoValidacionTest extends TestCase
{
    public function test_todos_los_dias_a_una_hora_no_exige_dias(): void
    {
        $datos = $this->validar($this->payload('hora', []));

        $this->assertSame('hora', $datos['programacion']);
        $this->assertSame('08:00', $datos['hora']);
        $this->assertArrayNotHasKey('dias', $datos);
    }

    public function test_dias_sueltos_sigue_exigiendo_al_menos_un_dia(): void
    {
        $this->expectException(ValidationException::class);

        $this->validar($this->payload('dias', []));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validar(array $payload): array
    {
        $metodo = new ReflectionMethod(GlpiTeamsDestinoController::class, 'validar');
        $metodo->setAccessible(true);

        return $metodo->invoke(
            app(GlpiTeamsDestinoController::class),
            Request::create('/api/v1/mesa-servicio/glpi/teams-destinos', 'POST', $payload)
        );
    }

    /**
     * @param  list<int>  $dias
     * @return array<string, mixed>
     */
    private function payload(string $programacion, array $dias): array
    {
        return [
            'nombre' => 'Nivel 2 Norte',
            'activo' => true,
            'modo' => 'resumen',
            'grupos' => [],
            'intervalo_minutos' => 30,
            'programacion' => $programacion,
            'hora' => '08:00',
            'dias' => $dias,
            'omitir_si_vacio' => true,
            'webhook_url' => 'https://ejemplo.webhook.office.com/webhookb2/aviso',
        ];
    }
}
