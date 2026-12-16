<?php
return [
    'enabled' => env('ASAAS_ENABLED', false),
    'environment' => env('ASAAS_ENV', 'sandbox'),
    'key' => env('ASAAS_API_KEY'),
    'webhook_token' => env('ASAAS_WEBHOOK_TOKEN'),
    // Alterar somente após homologação, revisão e autorização explícita para produção.
    'production_authorized' => false,
];
