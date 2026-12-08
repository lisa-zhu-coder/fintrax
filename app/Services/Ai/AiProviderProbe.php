<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;

/**
 * Comprueba que cada proveedor responde, sin enviar una clave API.
 * Una respuesta 401 o 403 cuenta como conectividad correcta: el servidor
 * ha recibido la petición y exige autenticación.
 */
class AiProviderProbe
{
    /**
     * @return list<array{
     *     provider: string,
     *     label: string,
     *     model: string,
     *     reachable: bool,
     *     status: ?int,
     *     outcome: string,
     *     detail: string
     * }>
     */
    public function probeAll(): array
    {
        $results = [];
        foreach (config('ai.providers') as $provider => $meta) {
            $results[] = $this->probe((string) $provider, $meta);
        }

        return $results;
    }

    /**
     * @param  array{label?: string, default_model?: string}  $meta
     * @return array{
     *     provider: string,
     *     label: string,
     *     model: string,
     *     reachable: bool,
     *     status: ?int,
     *     outcome: string,
     *     detail: string
     * }
     */
    public function probe(string $provider, array $meta): array
    {
        $label = (string) ($meta['label'] ?? $provider);
        $model = (string) ($meta['default_model'] ?? '');
        $base = [
            'provider' => $provider,
            'label' => $label,
            'model' => $model,
            'reachable' => false,
            'status' => null,
        ];

        try {
            $response = Http::withHeaders($this->headers($provider))
                ->withOptions(['allow_redirects' => false])
                ->timeout(20)
                ->post($this->url($provider), $this->body($provider, $model));
        } catch (\Throwable $e) {
            return array_merge($base, [
                'outcome' => 'unavailable',
                'detail' => 'No se ha podido contactar con '.$label.' ('.$e::class.').',
            ]);
        }

        $status = $response->status();
        $code = $this->errorCode($response->json());
        $base['status'] = $status;

        if (in_array($status, [401, 403], true) || $this->isAuthCode($code)) {
            return array_merge($base, [
                'reachable' => true,
                'outcome' => 'auth_required',
                'detail' => $label.' responde y pide una clave API antes de leer facturas.',
            ]);
        }

        if ($response->successful()) {
            return array_merge($base, [
                'reachable' => true,
                'outcome' => 'open',
                'detail' => $label.' ha respondido sin clave. Revisa la configuración antes de usarlo.',
            ]);
        }

        if ($status >= 500) {
            return array_merge($base, [
                'outcome' => 'unavailable',
                'detail' => $label.' está accesible, pero ha devuelto un error '.$status.'.',
            ]);
        }

        return array_merge($base, [
            'reachable' => true,
            'outcome' => 'rejected',
            'detail' => $label.' responde, pero ha rechazado la petición de prueba'
                .($code !== null ? ' ('.$code.')' : '')
                .'.',
        ]);
    }

    /**
     * Comprueba la clave guardada contra el modelo elegido.
     *
     * @return array{
     *     provider: string,
     *     label: string,
     *     model: string,
     *     reachable: bool,
     *     established: bool,
     *     status: ?int,
     *     outcome: string,
     *     detail: string
     * }
     */
    public function authenticate(string $provider, string $model, string $apiKey): array
    {
        $label = (string) (config('ai.providers.'.$provider.'.label') ?? $provider);
        $base = [
            'provider' => $provider,
            'label' => $label,
            'model' => $model,
            'reachable' => false,
            'established' => false,
            'status' => null,
        ];

        $headers = $this->headers($provider);
        if ($provider === 'anthropic') {
            $headers['x-api-key'] = $apiKey;
        } else {
            $headers['Authorization'] = 'Bearer '.$apiKey;
        }

        try {
            $response = Http::withHeaders($headers)
                ->withOptions(['allow_redirects' => false])
                ->timeout(20)
                ->get($this->modelUrl($provider, $model));
        } catch (\Throwable $e) {
            return array_merge($base, [
                'outcome' => 'unavailable',
                'detail' => 'No se ha podido confirmar la conexión con '.$label.'.',
            ]);
        }

        $status = $response->status();
        $code = $this->errorCode($response->json());
        $base['status'] = $status;
        $base['reachable'] = true;

        if (in_array($status, [401, 403], true) || $this->isAuthCode($code)) {
            return array_merge($base, [
                'outcome' => 'rejected_key',
                'detail' => $label.' ha respondido, pero no ha aceptado la clave API.',
            ]);
        }

        if ($status === 404) {
            return array_merge($base, [
                'outcome' => 'model_missing',
                'detail' => 'La clave es válida, pero el modelo '.$model.' no está disponible en esa cuenta.',
            ]);
        }

        if ($response->successful()) {
            return array_merge($base, [
                'established' => true,
                'outcome' => 'connected',
                'detail' => 'Conexión establecida con '.$label.'. El modelo '.$model.' está disponible.',
            ]);
        }

        return array_merge($base, [
            'outcome' => 'rejected',
            'detail' => 'No se ha podido confirmar la conexión con '.$label.' (HTTP '.$status.').',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $provider): array
    {
        if ($provider === 'anthropic') {
            return [
                'anthropic-version' => (string) config('ai.anthropic_version'),
                'Accept' => 'application/json',
            ];
        }

        return ['Accept' => 'application/json'];
    }

    private function modelUrl(string $provider, string $model): string
    {
        $id = rawurlencode($model);

        return $provider === 'anthropic'
            ? 'https://api.anthropic.com/v1/models/'.$id
            : 'https://api.openai.com/v1/models/'.$id;
    }

    private function url(string $provider): string
    {
        return $provider === 'anthropic'
            ? 'https://api.anthropic.com/v1/messages'
            : 'https://api.openai.com/v1/responses';
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $provider, string $model): array
    {
        $prompt = 'Responde únicamente con un objeto JSON: {"ok":true}';

        if ($provider === 'anthropic') {
            return [
                'model' => $model,
                'max_tokens' => 16,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $prompt],
                    ],
                ]],
            ];
        }

        return [
            'model' => $model,
            'max_output_tokens' => 16,
            'input' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'input_text', 'text' => $prompt],
                ],
            ]],
            'text' => [
                'format' => ['type' => 'json_object'],
            ],
        ];
    }

    private function errorCode(mixed $json): ?string
    {
        if (! is_array($json)) {
            return null;
        }

        $error = $json['error'] ?? null;
        $code = is_array($error)
            ? ($error['code'] ?? $error['type'] ?? null)
            : ($json['type'] ?? null);

        if (! is_string($code)) {
            return null;
        }

        $code = preg_replace('/[^a-z0-9._-]/i', '', $code) ?? '';

        return $code === '' ? null : substr($code, 0, 80);
    }

    private function isAuthCode(?string $code): bool
    {
        if ($code === null) {
            return false;
        }

        return in_array($code, [
            'authentication_error',
            'invalid_api_key',
            'permission_error',
        ], true);
    }
}
