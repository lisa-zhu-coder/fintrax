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
        'publish' => 'Publicar',
        'company' => 'Alcance de toda la empresa',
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
                [
                    'key' => 'employee_bank',
                    'label' => 'IBAN de empleados',
                    'actions' => ['view', 'edit', 'company'],
                    'action_labels' => [
                        'view' => 'Consultar el IBAN',
                        'edit' => 'Modificar el IBAN en la ficha',
                        'company' => 'Alcance de toda la empresa',
                    ],
                ],
                [
                    'key' => 'employee_changes_personal',
                    'label' => 'Solicitudes de datos personales',
                    'actions' => ['review', 'company'],
                    'action_labels' => [
                        'review' => 'Revisar solicitudes de datos personales',
                        'company' => 'Alcance de toda la empresa',
                    ],
                ],
                [
                    'key' => 'employee_changes_bank',
                    'label' => 'Solicitudes de IBAN',
                    'actions' => ['review', 'company'],
                    'action_labels' => [
                        'review' => 'Revisar solicitudes de IBAN',
                        'company' => 'Alcance de toda la empresa',
                    ],
                ],
                [
                    'key' => 'employee_changes_uniform',
                    'label' => 'Solicitudes de uniforme',
                    'actions' => ['review', 'company'],
                    'action_labels' => [
                        'review' => 'Revisar solicitudes de tallas',
                        'company' => 'Alcance de toda la empresa',
                    ],
                ],
                ['key' => 'documents', 'label' => 'Cuadro de documentos', 'actions' => ['view', 'upload', 'edit', 'delete']],
                ['key' => 'payroll', 'label' => 'Nóminas', 'actions' => ['view', 'upload', 'delete', 'send']],
                ['key' => 'overtime', 'label' => 'Horas extras', 'actions' => ['view_own', 'view_store', 'create', 'edit', 'delete']],
                ['key' => 'vacations', 'label' => 'Vacaciones', 'actions' => ['view', 'edit']],
                [
                    'key' => 'workforce_schedules',
                    'label' => 'Horarios y turnos',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Horarios y turnos',
                    'actions' => ['view', 'edit', 'delete', 'publish'],
                    'action_labels' => [
                        'view' => 'Consultar horarios',
                        'edit' => 'Crear y modificar horarios',
                        'delete' => 'Eliminar turnos y ausencias',
                        'publish' => 'Publicar horarios',
                    ],
                ],
                [
                    'key' => 'workforce_punches',
                    'label' => 'Fichajes',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Control horario',
                    'actions' => ['view', 'correct'],
                    'action_labels' => [
                        'view' => 'Consultar fichajes',
                        'correct' => 'Corregir incidencias',
                    ],
                ],
                [
                    'key' => 'workforce_validations',
                    'label' => 'Jornadas',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Control horario',
                    'actions' => ['view', 'propose', 'reconcile', 'reopen'],
                    'action_labels' => [
                        'view' => 'Consultar jornadas',
                        'propose' => 'Validar jornadas',
                        'reconcile' => 'Conciliar y cerrar el mes',
                        'reopen' => 'Reabrir períodos',
                    ],
                ],
                [
                    'key' => 'workforce_reports',
                    'label' => 'Informes',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Control horario',
                    'actions' => ['export'],
                    'action_labels' => [
                        'export' => 'Exportar registros horarios',
                    ],
                ],
                [
                    'key' => 'workforce_additional_hours',
                    'label' => 'Horas adicionales',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Bolsa de horas',
                    'actions' => ['view', 'review', 'authorize'],
                    'action_labels' => [
                        'view' => 'Consultar horas adicionales',
                        'review' => 'Revisar y detectar horas',
                        'authorize' => 'Reconocer o rechazar horas',
                    ],
                ],
                [
                    'key' => 'workforce_hour_bank',
                    'label' => 'Saldos y pagos',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Bolsa de horas',
                    'actions' => ['view', 'credit', 'adjust', 'reserve', 'consume', 'settle'],
                    'action_labels' => [
                        'view' => 'Consultar saldos',
                        'credit' => 'Acreditar horas',
                        'adjust' => 'Rectificar saldos',
                        'reserve' => 'Reservar compensaciones',
                        'consume' => 'Consumir compensaciones',
                        'settle' => 'Pagar horas adicionales',
                    ],
                ],
                [
                    'key' => 'workforce_devices',
                    'label' => 'Tablets',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Terminal de fichaje',
                    'actions' => ['manage'],
                    'action_labels' => [
                        'manage' => 'Consultar y administrar tablets',
                    ],
                ],
                [
                    'key' => 'workforce_pins',
                    'label' => 'PIN de fichaje',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Terminal de fichaje',
                    'actions' => ['manage'],
                    'action_labels' => [
                        'manage' => 'Asignar y cambiar el PIN',
                    ],
                ],
                [
                    'key' => 'workforce_portal',
                    'label' => 'Portal empleado',
                    'ui_hidden' => true,
                    'actions' => ['view', 'request'],
                ],
            ],
        ],
        [
            'key' => 'settings',
            'label' => 'Ajustes',
            'items' => [
                ['key' => 'cash_reduction', 'label' => 'Reducción de efectivo', 'actions' => ['view', 'edit']],
                ['key' => 'objectives', 'label' => 'Objetivos de venta', 'actions' => ['view', 'create', 'edit', 'delete']],
                ['key' => 'overtime', 'label' => 'Ajustes horas extras', 'actions' => ['view', 'edit']],
                [
                    'key' => 'workforce_time_control',
                    'label' => 'Reglas y horario del establecimiento',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Configuración laboral',
                    'actions' => ['view', 'edit'],
                    'action_labels' => [
                        'view' => 'Consultar reglas y horario del establecimiento',
                        'edit' => 'Modificar reglas y horario del establecimiento',
                    ],
                ],
                [
                    'key' => 'workforce_labor_policies',
                    'label' => 'Políticas laborales',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Configuración laboral',
                    'actions' => ['view', 'edit'],
                    'action_labels' => [
                        'view' => 'Consultar políticas laborales',
                        'edit' => 'Modificar políticas laborales',
                    ],
                ],
                [
                    'key' => 'workforce_contract_profiles',
                    'label' => 'Perfiles contractuales',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Configuración laboral',
                    'actions' => ['view', 'edit'],
                    'action_labels' => [
                        'view' => 'Consultar perfiles contractuales',
                        'edit' => 'Modificar perfiles contractuales',
                    ],
                ],
                [
                    'key' => 'workforce_absence_types',
                    'label' => 'Tipos de ausencia',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Configuración laboral',
                    'actions' => ['view', 'edit'],
                    'action_labels' => [
                        'view' => 'Consultar tipos de ausencia',
                        'edit' => 'Modificar tipos de ausencia',
                    ],
                ],
                [
                    'key' => 'workforce_schedule_roles',
                    'label' => 'Puestos de planificación',
                    'ui_module' => 'workforce',
                    'ui_group' => 'Configuración laboral',
                    'actions' => ['manage'],
                    'action_labels' => [
                        'manage' => 'Gestionar puestos de planificación',
                    ],
                ],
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
