<?php

namespace App\Console\Commands;

use App\Portal\EmployeeUserLinkCheck;
use Illuminate\Console\Command;

class CheckEmployeeUserLinks extends Command
{
    protected $signature = 'portal:check-employee-links';

    protected $description = 'Lista cuentas con más de una ficha en la misma empresa, sin modificar ni fusionar vínculos';

    public function handle(): int
    {
        $groups = EmployeeUserLinkCheck::duplicateGroups();
        $crossCompany = EmployeeUserLinkCheck::crossCompanyGroups();
        $withoutCompany = EmployeeUserLinkCheck::linkedWithoutCompany();

        if ($crossCompany !== []) {
            $this->info('Cuentas con una ficha en varias empresas (permitido):');
            foreach ($crossCompany as $group) {
                $this->line('user_id '.$group['user_id']
                    .' → empresas '.implode(', ', $group['company_ids'])
                    .' · fichas '.implode(', ', $group['employee_ids']));
            }
        }

        if ($withoutCompany !== []) {
            $this->warn('Fichas con cuenta y sin empresa: '.implode(', ', $withoutCompany).'. El índice no las compara entre sí.');
        }

        if ($groups === []) {
            $this->info('No hay cuentas con dos fichas en la misma empresa.');

            return self::SUCCESS;
        }

        $this->error('Hay cuentas con más de una ficha en la misma empresa, incluidas archivadas. No se ha modificado ningún dato.');
        foreach ($groups as $group) {
            $this->line('user_id '.$group['user_id']
                .' · empresa '.($group['company_id'] ?? 'sin empresa')
                .' → fichas '.implode(', ', $group['employee_ids']));
        }

        return self::FAILURE;
    }
}
