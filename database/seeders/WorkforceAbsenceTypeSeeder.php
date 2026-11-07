<?php

namespace Database\Seeders;

use App\Models\WorkforceAbsenceType;
use Illuminate\Database\Seeder;

/**
 * Catálogo inicial prudente (sistema, company_id null).
 * No codifica importes ni duraciones legales; ver docs/workforce/phase43-absence-catalog.md.
 */
class WorkforceAbsenceTypeSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            // Ausencias grises
            ['code' => 'sick_leave', 'name' => 'Baja por enfermedad / IT', 'legal_category' => 'temporary_disability', 'icon' => 'medical', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => false, 'requires_documentation' => true, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'work_accident', 'name' => 'Accidente laboral', 'legal_category' => 'temporary_disability', 'icon' => 'medical', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_documentation' => true, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'occupational_disease', 'name' => 'Enfermedad profesional', 'legal_category' => 'temporary_disability', 'icon' => 'medical', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_documentation' => true, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'unjustified_absence', 'name' => 'Ausencia injustificada', 'legal_category' => 'unjustified_absence', 'icon' => 'alert', 'is_justified' => false, 'covers_scheduled_obligation' => false, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'authorized_unpaid', 'name' => 'Ausencia autorizada no remunerada', 'legal_category' => 'unpaid_leave', 'icon' => 'calendar', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => false, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'authorized_paid', 'name' => 'Ausencia autorizada remunerada', 'legal_category' => 'paid_leave', 'icon' => 'calendar', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => true, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'personal_affairs', 'name' => 'Asuntos propios', 'legal_category' => 'paid_leave', 'icon' => 'calendar', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => true, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'bereavement', 'name' => 'Licencia por duelo / fallecimiento', 'legal_category' => 'paid_leave', 'icon' => 'heart', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => true, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'marriage', 'name' => 'Matrimonio / pareja de hecho', 'legal_category' => 'paid_leave', 'icon' => 'heart', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => true, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'force_majeure', 'name' => 'Licencia por fuerza mayor', 'legal_category' => 'paid_leave', 'icon' => 'alert', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => true, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'public_duty', 'name' => 'Deber público inexcusable', 'legal_category' => 'paid_leave', 'icon' => 'scale', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => true, 'copy_allowed' => false],
            ['code' => 'birth_care', 'name' => 'Nacimiento y cuidado de menor', 'legal_category' => 'birth_care', 'icon' => 'family', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_labor_review' => true, 'requires_documentation' => true, 'copy_allowed' => false],
            ['code' => 'adoption', 'name' => 'Adopción / acogimiento', 'legal_category' => 'birth_care', 'icon' => 'family', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'caregiver', 'name' => 'Permiso de cuidadores', 'legal_category' => 'paid_leave', 'icon' => 'family', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'family_hospital', 'name' => 'Hospitalización / asuntos familiares', 'legal_category' => 'paid_leave', 'icon' => 'medical', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'moving', 'name' => 'Mudanza', 'legal_category' => 'paid_leave', 'icon' => 'home', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'medical_tests', 'name' => 'Pruebas médicas', 'legal_category' => 'paid_leave', 'icon' => 'medical', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'unpaid_leave', 'name' => 'Permiso sin sueldo', 'legal_category' => 'unpaid_leave', 'icon' => 'calendar', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => false, 'requires_approval' => true, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'vacation', 'name' => 'Vacaciones', 'legal_category' => 'vacation', 'icon' => 'sun', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => true, 'requires_approval' => true, 'copy_allowed' => false],
            ['code' => 'weekly_rest', 'name' => 'Descanso semanal', 'legal_category' => 'rest', 'icon' => 'moon', 'is_justified' => true, 'covers_scheduled_obligation' => false, 'affects_contractual_obligation' => false, 'copy_allowed' => true],
            ['code' => 'compensatory_rest', 'name' => 'Descanso compensatorio', 'legal_category' => 'rest', 'icon' => 'moon', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'copy_allowed' => true],
            ['code' => 'holiday', 'name' => 'Festivo', 'legal_category' => 'holiday', 'icon' => 'flag', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => true, 'copy_allowed' => true],
            ['code' => 'holiday_recovery', 'name' => 'Recuperación de festivo', 'legal_category' => 'rest', 'icon' => 'flag', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'copy_allowed' => true],
            ['code' => 'reduced_hours', 'name' => 'Reducción de jornada', 'legal_category' => 'reduced_hours', 'icon' => 'clock', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_labor_review' => true, 'requires_documentation' => true, 'copy_allowed' => false],
            ['code' => 'strike', 'name' => 'Huelga', 'legal_category' => 'strike', 'icon' => 'users', 'is_justified' => true, 'covers_scheduled_obligation' => false, 'is_paid_by_employer' => false, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'voluntary_leave', 'name' => 'Excedencia voluntaria', 'legal_category' => 'suspension', 'icon' => 'pause', 'is_justified' => true, 'covers_scheduled_obligation' => false, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'employment_suspension', 'name' => 'Suspensión de empleo y sueldo', 'legal_category' => 'suspension', 'icon' => 'pause', 'is_justified' => true, 'covers_scheduled_obligation' => false, 'is_paid_by_employer' => false, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'union_duties', 'name' => 'Funciones sindicales', 'legal_category' => 'paid_leave', 'icon' => 'users', 'is_justified' => true, 'covers_scheduled_obligation' => true, 'is_paid_by_employer' => true, 'copy_allowed' => false],
            // Actividades laborales (NO bloque gris de ausencia)
            ['code' => 'training', 'name' => 'Formación', 'legal_category' => 'work_activity', 'icon' => 'book', 'is_absence_block' => false, 'counts_as_effective_work' => true, 'covers_scheduled_obligation' => true, 'is_justified' => true, 'is_paid_by_employer' => true, 'copy_allowed' => true],
            ['code' => 'meeting', 'name' => 'Reunión', 'legal_category' => 'work_activity', 'icon' => 'users', 'is_absence_block' => false, 'counts_as_effective_work' => true, 'covers_scheduled_obligation' => true, 'is_justified' => true, 'copy_allowed' => true],
            ['code' => 'remote_work', 'name' => 'Teletrabajo', 'legal_category' => 'work_activity', 'icon' => 'home', 'is_absence_block' => false, 'counts_as_effective_work' => true, 'covers_scheduled_obligation' => true, 'is_justified' => true, 'copy_allowed' => true],
            ['code' => 'on_call', 'name' => 'Guardia', 'legal_category' => 'work_activity', 'icon' => 'bell', 'is_absence_block' => false, 'counts_as_effective_work' => true, 'covers_scheduled_obligation' => true, 'requires_labor_review' => true, 'copy_allowed' => true],
            // Situaciones administrativas (revisión laboral)
            ['code' => 'disciplinary_dismissal', 'name' => 'Despido disciplinario', 'legal_category' => 'administrative', 'icon' => 'x', 'is_absence_block' => true, 'covers_scheduled_obligation' => false, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'settlement', 'name' => 'Finiquito / fin de contrato', 'legal_category' => 'administrative', 'icon' => 'file', 'is_absence_block' => true, 'covers_scheduled_obligation' => false, 'requires_labor_review' => true, 'copy_allowed' => false],
            ['code' => 'permanent_disability', 'name' => 'Incapacidad permanente', 'legal_category' => 'administrative', 'icon' => 'medical', 'is_absence_block' => true, 'covers_scheduled_obligation' => false, 'requires_labor_review' => true, 'requires_documentation' => true, 'copy_allowed' => false],
            ['code' => 'temp_closure', 'name' => 'Horas de cierre temporal', 'legal_category' => 'administrative', 'icon' => 'lock', 'is_absence_block' => true, 'is_justified' => true, 'covers_scheduled_obligation' => true, 'requires_labor_review' => true, 'copy_allowed' => false],
        ];

        foreach ($types as $i => $type) {
            WorkforceAbsenceType::query()->updateOrCreate(
                ['company_id' => null, 'code' => $type['code']],
                array_merge([
                    'is_justified' => false,
                    'counts_as_effective_work' => false,
                    'covers_scheduled_obligation' => false,
                    'is_paid_by_employer' => false,
                    'affects_contractual_obligation' => true,
                    'requires_approval' => false,
                    'requires_documentation' => false,
                    'requires_labor_review' => false,
                    'is_absence_block' => true,
                    'copy_allowed' => false,
                    'default_coverage_mode' => 'day',
                    'is_active' => true,
                    'sort_order' => $i + 1,
                ], $type)
            );
        }
    }
}
