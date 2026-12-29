<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class AllowedDomainController extends Controller
{
    /**
     * Dominios permitidos (lectura). La fuente es la base de control y se administran en
     * Administrador › Empresas › Dominios; esta ruta queda para las pantallas que solo los consultan.
     */
    public function index()
    {
        $domains = collect(app(\App\Services\Control\Dominios\DominiosPermitidos::class)->activos('login'))
            ->map(fn ($d) => $d->toArray())->values();

        return response()->json([
            'domains' => $domains,
            'total' => $domains->count(),
            'administrar_en' => 'Administrador › Empresas › Dominios',
        ]);
    }

    /** Dominios que pueden actualizar desde Excel (enlaces OData). Solo lectura, sin datos de tenant. */
    public function odata()
    {
        $domains = collect(app(\App\Services\Control\Dominios\DominiosPermitidos::class)->activos('odata'))
            ->map(fn ($d) => [
                'id' => $d->id, 'domain' => $d->domain, 'activo' => true,
                'tenant_name' => $d->empresa->nombre ?? $d->tenant_name, 'descripcion' => $d->descripcion,
            ])->values();

        return response()->json([
            'domains' => $domains,
            'total' => $domains->count(),
            'administrar_en' => 'Administrador › Empresas › Dominios',
        ]);
    }

    /** Crear, editar, borrar o activar se hace en el Administrador (con doble factor y auditoría). */
    private function soloDesdeAdministrador()
    {
        return response()->json([
            'message' => 'Los dominios permitidos se administran en Administrador › Empresas › Dominios.',
            'codigo' => 'DOMINIOS_EN_ADMINISTRADOR',
        ], 410);
    }

    public function store(Request $request)
    {
        return $this->soloDesdeAdministrador();
    }

    public function update(Request $request, $id)
    {
        return $this->soloDesdeAdministrador();
    }

    public function destroy($id)
    {
        return $this->soloDesdeAdministrador();
    }
    /**
     * Verificar si un email está permitido
     */
    public function checkEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email'
        ]);

        $email = $request->email;
        $domain = '@' . substr(strrchr($email, "@"), 1);
        
        $allowedDomain = app(\App\Services\Control\Dominios\DominiosPermitidos::class)->porCorreo((string) $email, 'login');
        $isAllowed = $allowedDomain !== null;

        return response()->json([
            'email' => $email,
            'domain' => $domain,
            'is_allowed' => $isAllowed,
            'domain_info' => $allowedDomain ? [
                'id' => $allowedDomain->id,
                'tenant_name' => $allowedDomain->tenant_name,
                'tenant_id' => $allowedDomain->tenant_id,
                'empresa' => $allowedDomain->empresa ? $allowedDomain->empresa->nombre : null,
                'descripcion' => $allowedDomain->descripcion
            ] : null,
            'message' => $isAllowed 
                ? "✅ El dominio {$domain} está permitido" 
                : "❌ El dominio {$domain} NO está permitido"
        ], $isAllowed ? 200 : 403);
    }

    public function toggleStatus($id)
    {
        return $this->soloDesdeAdministrador();
    }
}
