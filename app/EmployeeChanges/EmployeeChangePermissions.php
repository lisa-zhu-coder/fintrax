<?php

namespace App\EmployeeChanges;

/**
 * Claves de tres tramos, que es el formato del catálogo de roles.
 * No heredan el permiso genérico de ver o editar empleados.
 * El alcance de empresa es una clave distinta y hay que marcarla aparte.
 */
final class EmployeeChangePermissions
{
    public const PERSONAL_REVIEW = 'hr.employee_changes_personal.review';

    public const PERSONAL_COMPANY = 'hr.employee_changes_personal.company';

    public const BANK_REVIEW = 'hr.employee_changes_bank.review';

    public const BANK_COMPANY = 'hr.employee_changes_bank.company';

    public const UNIFORM_REVIEW = 'hr.employee_changes_uniform.review';

    public const UNIFORM_COMPANY = 'hr.employee_changes_uniform.company';

    public const BANK_VIEW = 'hr.employee_bank.view';

    public const BANK_EDIT = 'hr.employee_bank.edit';

    public const BANK_SCOPE = 'hr.employee_bank.company';
}
