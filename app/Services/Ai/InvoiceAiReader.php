<?php

namespace App\Services\Ai;

use App\Models\AiConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InvoiceAiReader
{
    /**
     * Lee una factura con el proveedor configurado para la empresa de la sesión.
     *
     * @return array{
     *     date: ?string,
     *     invoice_number: ?string,
     *     supplier_name: ?string,
     *     supplier_cif: ?string,
     *     total_amount: ?float,
     *     payment_method: ?string,
     *     status: string,
     *     details: ?string
     * }
     */
    public function read(string $absolutePath, string $mimeType): array
    {
        $companyId = session('company_id');
        if ($companyId === null) {
            throw new InvoiceAiUnavailable('La conexión de IA de esta empresa no está activa.');
        }

        $connection = AiConnection::query()
            ->where('company_id', $companyId)
            ->first();

        if ($connection === null || ! $connection->is_enabled) {
            throw new InvoiceAiUnavailable('La conexión de IA de esta empresa no está activa.');
        }

        $providers = config('ai.providers');
        $models = $providers[$connection->provider]['models'] ?? null;
        if (! is_array($models) || ! array_key_exists($connection->model, $models)) {
            throw new InvoiceAiUnavailable('El modelo configurado ya no está disponible.');
        }

        try {
            $apiKey = $connection->api_key;
        } catch (\Throwable) {
            throw new InvoiceAiUnavailable('No se ha podido leer la clave API guardada.');
        }

        if (! is_string($apiKey) || $apiKey === '') {
            throw new InvoiceAiUnavailable('Falta la clave API de la conexión de IA.');
        }

        $bytes = @file_get_contents($absolutePath);
        if (! is_string($bytes) || $bytes === '') {
            throw new InvoiceAiUnavailable('No se ha podido leer el archivo de la factura.');
        }

        $mime = $this->mime($mimeType, $absolutePath);
        $text = $connection->provider === 'anthropic'
            ? $this->askAnthropic($connection, $apiKey, $bytes, $mime, (int) $companyId)
            : $this->askOpenAi($connection, $apiKey, $bytes, $mime, (int) $companyId);

        return InvoiceAiFields::fromModel($this->decodeJson($text));
    }

    private function askOpenAi(AiConnection $connection, string $apiKey, string $bytes, string $mime, int $companyId): string
    {
        $document = $mime === 'application/pdf'
            ? [
                'type' => 'input_file',
                'filename' => 'factura.pdf',
                'file_data' => 'data:application/pdf;base64,'.base64_encode($bytes),
                'detail' => 'high',
            ]
            : [
                'type' => 'input_image',
                'image_url' => 'data:'.$mime.';base64,'.base64_encode($bytes),
            ];

        $response = $this->post(
            'https://api.openai.com/v1/responses',
            [
                'Authorization' => 'Bearer '.$apiKey,
                'Accept' => 'application/json',
            ],
            [
                'model' => $connection->model,
                'max_output_tokens' => 4096,
                'input' => [[
                    'role' => 'user',
                    'content' => [
                        $document,
                        ['type' => 'input_text', 'text' => $this->prompt()],
                    ],
                ]],
                'text' => [
                    'format' => ['type' => 'json_object'],
                ],
            ],
            $connection->provider,
            $companyId
        );

        return $this->openAiText($response);
    }

    private function askAnthropic(AiConnection $connection, string $apiKey, string $bytes, string $mime, int $companyId): string
    {
        $document = $mime === 'application/pdf'
            ? [
                'type' => 'document',
                'source' => [
                    'type' => 'base64',
                    'media_type' => 'application/pdf',
                    'data' => base64_encode($bytes),
                ],
            ]
            : [
                'type' => 'image',
                'source' => [
                    'type' => 'base64',
                    'media_type' => $mime,
                    'data' => base64_encode($bytes),
                ],
            ];

        $response = $this->post(
            'https://api.anthropic.com/v1/messages',
            [
                'x-api-key' => $apiKey,
                'anthropic-version' => (string) config('ai.anthropic_version'),
                'Accept' => 'application/json',
            ],
            [
                'model' => $connection->model,
                'max_tokens' => 4096,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        $document,
                        ['type' => 'text', 'text' => $this->prompt()],
                    ],
                ]],
            ],
            $connection->provider,
            $companyId
        );

        $chunks = [];
        foreach ($response['content'] ?? [] as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'text' && isset($part['text']) && is_string($part['text'])) {
                $chunks[] = $part['text'];
            }
        }

        $text = trim(implode("\n", $chunks));
        if ($text === '') {
            throw new InvoiceAiUnavailable('La respuesta de la IA no se ha podido interpretar.');
        }

        return $text;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $url, array $headers, array $body, string $provider, int $companyId): array
    {
        try {
            $response = Http::withHeaders($headers)
                ->withOptions(['allow_redirects' => false])
                ->timeout((int) config('ai.timeout'))
                ->post($url, $body);
        } catch (\Throwable $e) {
            Log::warning('Error de red al leer una factura con IA.', [
                'company_id' => $companyId,
                'provider' => $provider,
                'exception' => $e::class,
            ]);
            throw new InvoiceAiUnavailable('El proveedor de IA no ha respondido.');
        }

        if (! $response->successful()) {
            Log::warning('El proveedor de IA ha rechazado la lectura de una factura.', [
                'company_id' => $companyId,
                'provider' => $provider,
                'status' => $response->status(),
            ]);
            throw new InvoiceAiUnavailable('El proveedor de IA no ha respondido.');
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new InvoiceAiUnavailable('La respuesta de la IA no se ha podido interpretar.');
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function openAiText(array $payload): string
    {
        if (isset($payload['output_text']) && is_string($payload['output_text']) && trim($payload['output_text']) !== '') {
            return trim($payload['output_text']);
        }

        $chunks = [];
        foreach ($payload['output'] ?? [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            foreach ($item['content'] ?? [] as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'output_text' && isset($part['text']) && is_string($part['text'])) {
                    $chunks[] = $part['text'];
                }
            }
        }

        $text = trim(implode("\n", $chunks));
        if ($text === '') {
            throw new InvoiceAiUnavailable('La respuesta de la IA no se ha podido interpretar.');
        }

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $text): array
    {
        $candidate = trim($text);
        if (preg_match('/```(?:json)?\s*(.*?)```/s', $candidate, $matches) === 1) {
            $candidate = trim($matches[1]);
        }

        $decoded = json_decode($candidate, true);
        if (! is_array($decoded)) {
            $start = strpos($candidate, '{');
            $end = strrpos($candidate, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $decoded = json_decode(substr($candidate, $start, $end - $start + 1), true);
            }
        }

        if (! is_array($decoded)) {
            throw new InvoiceAiUnavailable('La respuesta de la IA no se ha podido interpretar.');
        }

        return $decoded;
    }

    private function mime(string $mimeType, string $absolutePath): string
    {
        $mime = strtolower(trim($mimeType));
        if ($mime === 'image/jpg') {
            $mime = 'image/jpeg';
        }

        if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            $extension = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
            $mime = match ($extension) {
                'pdf' => 'application/pdf',
                'jpg', 'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                default => $mime,
            };
        }

        if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            throw new InvoiceAiUnavailable('El archivo no es un PDF ni una imagen compatible.');
        }

        return $mime;
    }

    private function prompt(): string
    {
        return <<<'PROMPT'
Extrae los datos de esta factura de proveedor. Quien emite la factura y cobra es el proveedor; no uses los datos del cliente.
Responde únicamente con un objeto JSON, sin markdown, con estas claves:
- date: fecha de emisión en formato YYYY-MM-DD, o null
- invoice_number: número de factura, o null
- supplier_name: nombre del proveedor emisor, o null
- supplier_cif: CIF, NIF o NIE del proveedor emisor, o null
- total_amount: importe total a pagar como número JSON con punto decimal. No uses la base imponible si el total está indicado. null si no aparece
- payment_method: "cash" si es efectivo, metálico o contado; "card" si es tarjeta; null si es transferencia, domiciliación u otro método
- status: "pagada" solo si el documento dice de forma explícita que ya está pagada; en cualquier otro caso "pendiente"
- details: resumen breve en español de los conceptos, en una o dos frases, o null
No inventes ningún dato que no esté en el documento. Si un dato no se lee con claridad, usa null.
PROMPT;
    }
}
