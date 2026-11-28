<?php

namespace App\Console\Commands;

use App\Portal\EmployeeUserLinkCheck;
use Illuminate\Console\Command;

class CheckEmployeeUserLinks extends Command
{
    protected $signature = 'portal:check-employee-links';

    protected $description = 'Lista fichas que comparten user_id, sin modificar ni fusionar vínculos';

    public function handle(): int
    {
        $groups = EmployeeUserLinkCheck::duplicateGroups();
        if ($groups === []) {
            $this->info('No hay user_id duplicados en employees.');

            return self::SUCCESS;
        }

        $this->error('Hay vínculos duplicados. No se ha modificado ningún dato.');
        foreach ($groups as $group) {
            $this->line('user_id '.$group['user_id'].' → fichas '.implode(', ', $group['employee_ids']));
        }

        return self::FAILURE;
    }
}
