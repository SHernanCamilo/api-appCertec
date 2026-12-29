<?php

declare(strict_types=1);

namespace App\Services\Control\Dominios;

/**
 * Dominio de correo permitido, con la misma forma que usaba App\Models\AllowedDomain
 * (domain con "@", tenant_id, tenant_name, id_empresa, empresa->nombre), para no cambiar a quien lo usa.
 */
final class DominioPermitido
{
    public readonly ?object $empresa;

    public function __construct(
        public readonly ?int $id,
        public readonly string $domain,
        public readonly ?int $id_empresa,
        public readonly ?string $tenant_id,
        public readonly ?string $tenant_name,
        public readonly bool $activo,
        public readonly bool $permite_login,
        public readonly bool $permite_odata,
        public readonly ?string $descripcion,
        ?string $empresaNombre,
        public readonly string $origen,
    ) {
        $this->empresa = $empresaNombre === null ? null : (object) ['id' => $id_empresa, 'nombre' => $empresaNombre];
    }

    /** "@medilaser.com.co" → "medilaser.com.co" */
    public function sinArroba(): string
    {
        return ltrim($this->domain, '@');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'domain' => $this->domain, 'id_empresa' => $this->id_empresa,
            'tenant_id' => $this->tenant_id, 'tenant_name' => $this->tenant_name, 'activo' => $this->activo,
            'permite_login' => $this->permite_login, 'permite_odata' => $this->permite_odata,
            'descripcion' => $this->descripcion, 'empresa' => $this->empresa,
        ];
    }
}
