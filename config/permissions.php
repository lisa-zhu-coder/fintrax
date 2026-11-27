<?php

/**
 * Definición de permisos Fintrax: modulo.submodulo.accion
 * Fuente única para UI de roles, seeders y validación en controladores.
 */

return [
    'action_labels' => [
        'view' => 'Ver',
        'create' => 'Crear',
        'edit' => 'Editar',
        'delete' => 'Eliminar',
        'export' => 'Exportar',
        'configure' => 'Configurar',
        'view_own' => 'Solo su ficha',
        'view_store' => 'Todas las fichas de la tienda',
        'view_salary_own' => 'Ver salario bruto y neto (solo el suyo)',
        'view_salary_store' => 'Ver salario bruto y neto (todos los empleados)',
        'edit_initial' => 'Editar inicial',
        'manage' => 'Gestionar',
        'send' => 'Enviar / guardar en fichas',
        'upload' => 'Subir',
        'download' => 'Descargar',
        'archived_restore' => 'Restaurar empleados archivados',
        'archived_permanent_delete' => 'Eliminar definitivamente archivados',
        'correct' => 'Corregir',
        'request' => 'Solicitar',
        'review' => 'Revisar',
        'authorize' => 'Autorizar',
        'credit' => 'Acreditar',
        'reserve' => 'Reservar',
        'consume' => 'Consumir',
        'adjust' => 'Rectificar',
        'settle' => 'Liquidar',
        'propose' => 'Proponer',
        'reconcile' => 'Conciliar',
        'reopen' => 'Reabrir',
    ],

    'modules' => [
        [
            'key' => 'dashboard',
            'label' => 'Dashboard',
            'items' => [
                ['key' => 'main', 'label' => 'Acceso al Dashboard', 'actions' => ['view']],
                ['key' => 'income', 'label' => 'Tarjeta / Gráfica de Ingresos', 'actions' => ['view']],
                ['key' => 'expenses', 'label' => 'Tarjeta / Gráfica de Gastos', 'actions' => ['view']],
                ['key' => 'profit', 'label' => 'Tarjeta de Beneficio', 'actions' => ['view']],
                ['key' => 'chart', 'label' => 'Gráfica evolución ventas y gastos', 'actions' => ['view']],
                ['key' => 'records', 'label' => 'Registros recientes', 'actions' => ['view']],
                ['key' => 'orders', 'label' => 'Gráfica Pedidos (Pagado vs Pendiente)', 'actions' => ['view']],
                ['key' => 'overtime', 'label' => 'Gráfica Horas extra y festivos', 'actions' => ['view']],
                ['key' => 'quick_actions', 'label' => 'Accesos rápidos', 'actions' => ['view']],
            ],
        ],
        [
            'key' => 'financial',
            'label' => 'Finanzas',
            'items' => [
                ['key' => 'registros', 'label' => 'Registros', 'actions' => ['view', 'create', 'edit', 'delete', 'export']],
                ['key' => 'income', 'label' => 'Ingresos', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'expenses', 'label' => 'Gastos', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'daily_closes', 'label' => 'Cierres diarios', 'actions' => ['view', 'create', 'edit', 'delete']],
            ],
        ],
        [
            'key' => 'treasury',
            'label' => 'Tesorería',
            'items' => [
                ['key' => 'cash_control', 'label' => 'Control de efectivo', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'cash_wallets', 'label' => 'Carteras / monederos', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'bank_control', 'label' => 'Control de banco', 'actions' => ['view', 'edit']],
                ['key' => 'bank_conciliation', 'label' => 'Conciliación bancaria', 'actions' => ['view', 'edit', 'delete']],
                ['key' => 'transfers', 'label' => 'Traspasos', 'actions' => ['view', 'create', 'edit', 'delete']],
            ],
        ],
        [
            'key' => 'loans',
            'label' => 'Préstamos',
            'items' => [
                ['key' => 'main', 'label' => 'Préstamos', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'payments', 'label' => 'Pagos de préstamos', 'actions' => ['create', 'edit', 'delete']],
            ],
        ],
        [
            'key' => 'objectives',
            'label' => 'Objetivos mensuales',
            'items' => [
                ['key' => 'main', 'label' => 'Objetivos', 'actions' => ['view', 'create', 'edit', 'delete', 'export']],
            ],
        ],
        [
            'key' => 'declared_sales',
            'label' => 'Ventas declaradas',
            'items' => [
                ['key' => 'main', 'label' => 'Ventas declaradas', 'actions' => ['view', 'create']],
            ],
        ],
        [
            'key' => 'invoices',
            'label' => 'Facturas',
            'items' => [
                ['key' => 'main', 'label' => 'Facturas', 'actions' => ['view', 'create', 'edit', 'delete', 'export']],
            ],
        ],
        [
            'key' => 'orders',
            'label' => 'Pedidos',
            'items' => [
                ['key' => 'main', 'label' => 'Pedidos', 'actions' => ['view', 'create', 'edit', 'delete']],
            ],
        ],
        [
            'key' => 'clients',
            'label' => 'Clientes',
            'items' => [
                ['key' => 'orders', 'label' => 'Pedidos clientes', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'repairs', 'label' => 'Reparaciones', 'actions' => ['view', 'create', 'edit', 'delete']],
            ],
        ],
        [
            'key' => 'inventory',
            'label' => 'Inventario',
            'items' => [
                ['key' => 'rings', 'label' => 'Inventario de anillos', 'actions' => ['view', 'create', 'edit', 'delete', 'edit_initial']],
                ['key' => 'generic', 'label' => 'Inventarios genéricos', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'products', 'label' => 'Inventario de productos', 'actions' => ['view', 'create', 'edit', 'delete']],
            ],
        ],
        [
            'key' => 'sales',
            'label' => 'Venta de productos',
            'items' => [
                ['key' => 'products', 'label' => 'Cantidad vendida por producto', 'actions' => ['view', 'create', 'edit']],
            ],
        ],
        [
            'key' => 'hr',
            'label' => 'RR.HH.',
            'items' => [
                ['key' => 'employees', 'label' => 'Empleados', 'actions' => [
                    'view_own', 'view_store', 'view_salary_own', 'view_salary_store',
                    'create', 'edit', 'delete', 'configure',
                    'archived_restore', 'archived_permanent_delete',
                ]],
                ['key' => 'documents', 'label' => 'Cuadro de documentos', 'actions' => ['view', 'upload', 'edit', 'delete']],
                ['key' => 'payroll', 'label' => 'Nóminas', 'actions' => ['view', 'upload', 'delete', 'send']],
                ['key' => 'overtime', 'label' => 'Horas extras', 'actions' => ['view_own', 'view_store', 'create', 'edit', 'delete']],
                ['key' => 'vacations', 'label' => 'Vacaciones', 'actions' => ['view', 'edit']],
                ['key' => 'workforce_schedules', 'label' => 'Workforce · Horarios', 'actions' => ['view', 'edit']],
                ['key' => 'workforce_punches', 'label' => 'Workforce · Fichajes', 'actions' => ['view', 'correct']],
                ['key' => 'workforce_validations', 'label' => 'Workforce · Validación jornadas', 'actions' => ['view', 'propose', 'reconcile', 'reopen']],
                ['key' => 'workforce_additional_hours', 'label' => 'Workforce · Horas adicionales', 'actions' => ['view', 'review', 'authorize']],
                ['key' => 'workforce_hour_bank', 'label' => 'Workforce · Bolsa de horas', 'actions' => ['view', 'credit', 'reserve', 'consume', 'adjust', 'settle']],
                ['key' => 'workforce_devices', 'label' => 'Workforce · Tablets', 'actions' => ['manage']],
                ['key' => 'workforce_pins', 'label' => 'Workforce · PIN empleados', 'actions' => ['manage']],
                ['key' => 'workforce_reports', 'label' => 'Workforce · Informes', 'actions' => ['export']],
                ['key' => 'workforce_portal', 'label' => 'Workforce · Portal empleado', 'actions' => ['view', 'request']],
            ],
        ],
        [
            'key' => 'settings',
            'label' => 'Ajustes',
            'items' => [
                ['key' => 'cash_reduction', 'label' => 'Reducción de efectivo', 'actions' => ['view', 'edit']],
                ['key' => 'objectives', 'label' => 'Objetivos de venta', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'overtime', 'label' => 'Ajustes horas extras', 'actions' => ['view', 'edit']],
                ['key' => 'workforce_time_control', 'label' => 'Ajustes · Control horario (reglas)', 'actions' => ['view', 'edit']],
                ['key' => 'workforce_labor_policies', 'label' => 'Ajustes · Políticas laborales', 'actions' => ['view', 'edit']],
                ['key' => 'workforce_contract_profiles', 'label' => 'Ajustes · Perfiles contractuales', 'actions' => ['view', 'edit']],
                ['key' => 'workforce_absence_types', 'label' => 'Ajustes · Tipos de ausencia', 'actions' => ['view', 'edit']],
                ['key' => 'workforce_schedule_roles', 'label' => 'Ajustes · Puestos de planificación', 'actions' => ['manage']],
                ['key' => 'workforce_devices', 'label' => 'Ajustes · Tablets Workforce', 'actions' => ['manage']],
                ['key' => 'inventories', 'label' => 'Inventario (toggle anillos)', 'actions' => ['view']],
                ['key' => 'products', 'label' => 'Productos', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'daily_close', 'label' => 'Cierre de caja', 'actions' => ['view', 'edit']],
                ['key' => 'expense_categories', 'label' => 'Categorías de gastos', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'loan_types', 'label' => 'Tipos de préstamo', 'actions' => ['manage']],
                ['key' => 'payroll_templates', 'label' => 'Plantillas de email RRHH', 'actions' => ['manage']],
                ['key' => 'job_positions', 'label' => 'Puestos de empleado', 'actions' => ['manage']],
            ],
        ],
        [
            'key' => 'trash',
            'label' => 'Papelera',
            'items' => [
                ['key' => 'main', 'label' => 'Papelera', 'actions' => ['view', 'edit', 'delete']],
            ],
        ],
        [
            'key' => 'admin',
            'label' => 'Administración',
            'items' => [
                ['key' => 'company', 'label' => 'Empresa', 'actions' => ['view', 'edit']],
                ['key' => 'suppliers', 'label' => 'Proveedores', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'users', 'label' => 'Usuarios', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'roles', 'label' => 'Roles', 'actions' => ['view', 'edit']],
            ],
        ],
    ],
];
