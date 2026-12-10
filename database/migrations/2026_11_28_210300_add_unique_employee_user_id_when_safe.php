<?php

use App\Portal\EmployeeUserLinkCheck;
use Illuminate\Database\Migrations\Migration;

/**
 * Una cuenta puede tener una ficha por empresa: UNIQUE(company_id, user_id).
 * Aborta sin tocar filas si una cuenta tiene dos fichas en la misma empresa, también archivadas.
 * MySQL no compara NULL en un índice único: las fichas sin cuenta no chocan.
 */
return new class extends Migration
{
    public function up(): void
    {
        EmployeeUserLinkCheck::addUniqueIndex();
    }

    public function down(): void
    {
        EmployeeUserLinkCheck::dropUniqueIndex();
    }
};
