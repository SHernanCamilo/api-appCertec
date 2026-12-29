<?php

declare(strict_types=1);

/*
 * Configuración de la base de control. Estas variables (junto con las
 * CONTROL_DB_*) son las únicas de arranque que deben quedar en el entorno;
 * el resto de la configuración por empresa vive en la base de control.
 */
return [
    'conexion' => 'control',
    'enc_key' => env('CONTROL_ENC_KEY'),
    'enc_key_previous' => env('CONTROL_ENC_KEY_PREVIOUS'),
    'cipher' => 'aes-256-gcm',
    'fallback_env' => (bool) env('CONTROL_FALLBACK_ENV', true),
    // Interruptor de la multiempresa: apagado, el sistema se comporta como siempre (una sola base).
    'multiempresa' => (bool) env('MULTIEMPRESA', false),
    // Copia al control los accesos que se asignen desde Organización > Usuarios (seg_empresa_user)
    'incorporar_accesos' => (bool) env('CONTROL_INCORPORAR_ACCESOS', true),
    // Leer de la base de control la configuración de Microsoft, correo y Fabric (con el .env de respaldo)
    'config_desde_control' => (bool) env('CONTROL_CONFIG_DESDE_CONTROL', false),
    'empresa_principal' => (int) env('CONTROL_EMPRESA_PRINCIPAL', 1),
    'empresa_jersalud' => (int) env('CONTROL_EMPRESA_JERSALUD', 2),

    // Verificación en dos pasos (TOTP) del panel Administrador
    'mfa' => [
        'requerido' => (bool) env('CONTROL_MFA_REQUERIDO', true),
        // Minutos que dura la verificación antes de volver a pedir el código
        'vigencia_minutos' => (int) env('CONTROL_MFA_VIGENCIA_MIN', 60),
        // Nombre que aparece en la aplicación de autenticación
        'emisor' => env('CONTROL_MFA_EMISOR', 'Jade One'),
        'max_intentos' => (int) env('CONTROL_MFA_MAX_INTENTOS', 5),
        'bloqueo_minutos' => (int) env('CONTROL_MFA_BLOQUEO_MIN', 15),
    ],

    // Identidad única por persona en el control: asigna el id de los usuarios nuevos y mantiene
    // iguales correo, contraseña y cuenta Microsoft. Por defecto se enciende con la multiempresa.
    'identidad_central' => (bool) env('CONTROL_IDENTIDAD_CENTRAL', env('MULTIEMPRESA', false)),

    // Preparar la base de una empresa desde el Administrador: en la cola (necesita un trabajador activo)
    // o dentro de la petición (false: útil si el servidor no tiene trabajador de colas)
    'estructura_en_cola' => (bool) env('CONTROL_ESTRUCTURA_EN_COLA', true),

    // Protección general de la API
    'seguridad' => [
        // Inicio de sesión: intentos por minuto para una misma cuenta desde una IP, y por IP en total
        // (toda la organización puede salir por la misma IP pública: el límite por IP es holgado)
        'login_por_cuenta' => max(1, (int) env('SEGURIDAD_LOGIN_POR_CUENTA', 8)),
        'login_por_ip' => max(1, (int) env('SEGURIDAD_LOGIN_POR_IP', 100)),
        // Intercambio del código de Microsoft por token, por minuto y por IP
        'microsoft_token_por_ip' => max(1, (int) env('SEGURIDAD_MICROSOFT_TOKEN_POR_IP', 30)),
        // Correos que pueden abrir /horizon (separados por coma). Vacío: nadie.
        'horizon_correos' => array_values(array_filter(array_map(
            static fn (string $c): string => mb_strtolower(trim($c)),
            explode(',', (string) env('HORIZON_CORREOS', ''))
        ))),
    ],
];
