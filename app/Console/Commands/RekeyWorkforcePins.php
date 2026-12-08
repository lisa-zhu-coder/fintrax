<?php

namespace App\Console\Commands;

use App\Services\Workforce\PinCryptoException;
use App\Services\Workforce\PinService;
use Illuminate\Console\Command;

class RekeyWorkforcePins extends Command
{
    protected $signature = 'workforce:rekey-pins';

    protected $description = 'Vuelve a cifrar los PIN consultables con la clave vigente, sin mostrarlos.';

    public function handle(PinService $pins): int
    {
        try {
            $result = $pins->rekeyStoredPins();
        } catch (PinCryptoException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Filas revisadas: '.$result['seen'].'. Actualizadas: '.$result['updated'].'. Ilegibles: '.$result['unreadable'].'.');

        return self::SUCCESS;
    }
}
