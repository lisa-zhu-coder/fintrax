<?php

namespace App\Console\Commands;

use App\Services\Ai\AiProviderProbe;
use Illuminate\Console\Command;

/**
 * Comprueba la conectividad con OpenAI y Anthropic sin usar una clave API.
 */
class ProbeAiProviders extends Command
{
    protected $signature = 'ai:probe';

    protected $description = 'Comprueba que OpenAI y Anthropic responden, sin enviar una clave API';

    public function handle(AiProviderProbe $probe): int
    {
        $results = $probe->probeAll();
        $failed = false;

        foreach ($results as $result) {
            $line = $result['label'].' · '.$result['model'].' · HTTP '.($result['status'] ?? '—').' · '.$result['detail'];
            if ($result['reachable'] && $result['outcome'] === 'auth_required') {
                $this->info($line);
                continue;
            }

            $failed = true;
            $this->error($line);
        }

        if ($failed) {
            $this->newLine();
            $this->error('La prueba previa a la clave API no ha quedado limpia.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Los dos proveedores responden. El siguiente paso es guardar la clave en Ajustes → Conexión IA.');

        return self::SUCCESS;
    }
}
