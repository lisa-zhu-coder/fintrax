<?php

namespace App\Console\Commands;

use App\EmployeeChanges\EmployeeChangeException;
use App\EmployeeChanges\EmployeeChangeService;
use Illuminate\Console\Command;

class RekeyEmployeeChangeRequests extends Command
{
    protected $signature = 'employee-changes:rekey';

    protected $description = 'Vuelve a cifrar las solicitudes de ficha con la clave vigente, sin mostrarlas.';

    public function handle(EmployeeChangeService $changes): int
    {
        try {
            $result = $changes->rekey();
        } catch (EmployeeChangeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Solicitudes revisadas: '.$result['seen'].'. Actualizadas: '.$result['updated'].'. Ilegibles: '.$result['unreadable'].'.');

        return self::SUCCESS;
    }
}
