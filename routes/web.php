<?php

use App\Http\Controllers\AccountPasswordController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CashWalletController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CompanySelectController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeclaredSalesController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\FinancialController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\LoanPaymentController;
use App\Http\Controllers\LoanTypeController;
use App\Http\Controllers\ModuleSettingsController;
use App\Http\Controllers\MonthlyObjectiveController;
use App\Http\Controllers\MonthlyObjectiveSettingController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OvertimeController;
use App\Http\Controllers\OvertimeSettingController;
use App\Http\Controllers\RingInventoryController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\Settings\AiConnectionSettingsController;
use App\Http\Controllers\StoreCashReductionController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\TrashController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VacationController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
Route::post('/login', [AuthController::class, 'login']);

// Terminal PWA (sin sesión de usuario; auth por device token en API)
Route::get('/workforce/terminal', \App\Http\Controllers\Workforce\TerminalPageController::class)->name('workforce.terminal');

// Rutas de autenticación sin middleware de empresa (para super_admin)
Route::middleware(['auth', 'active.user'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::middleware('deny.portal')->group(function () {
        Route::get('/cuenta/contrasena', [AccountPasswordController::class, 'edit'])->name('account.password.edit');
        Route::post('/cuenta/contrasena', [AccountPasswordController::class, 'update'])->name('account.password.update');

        // Selección de empresa (solo super_admin)
        Route::get('/company/select', [CompanySelectController::class, 'index'])->name('company.select');
        Route::post('/company/switch', [CompanySelectController::class, 'switch'])->name('company.switch');
        Route::post('/company/store', [CompanySelectController::class, 'store'])->name('company.store');
        Route::post('/company/exit', [CompanySelectController::class, 'exit'])->name('company.exit');
        Route::post('/company/archive/{company}', [CompanySelectController::class, 'archive'])->name('company.archive');
        Route::post('/company/restore/{company}', [CompanySelectController::class, 'restore'])->name('company.restore');
        Route::delete('/company/force-delete/{company}', [CompanySelectController::class, 'forceDelete'])->name('company.force-delete');
    });
});

// Rutas que requieren empresa seleccionada
Route::middleware(['auth', 'active.user', 'company', 'deny.portal'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/widgets', [DashboardController::class, 'getWidgetLayout'])->name('dashboard.widgets.index');
    Route::post('/dashboard/widgets', [DashboardController::class, 'storeWidgetLayout'])->name('dashboard.widgets.store');
    Route::post('/dashboard/widgets/reset', [DashboardController::class, 'resetWidgetLayout'])->name('dashboard.widgets.reset');

    // Usuarios
    Route::resource('users', UserController::class);

    // Empleados (quick-user antes del resource para que no coincida con {employee})
    Route::post('employees/quick-user', [EmployeeController::class, 'storeQuickUser'])->name('employees.quick-user');
    Route::post('employees/{employee}/portal-access', [\App\Http\Controllers\Portal\PortalAccessAdminController::class, 'store'])->name('employees.portal-access.store');
    Route::post('employees/reorder', [EmployeeController::class, 'reorder'])->name('employees.reorder');
    // Archivados: usar {id} para no aplicar route model binding (los eliminados con SoftDeletes darían 404 con {employee})
    Route::get('employees/changes/uncovered', [\App\Http\Controllers\EmployeeChangeInboxController::class, 'uncovered'])->name('employees.changes.uncovered');
    Route::get('employees/changes', [\App\Http\Controllers\EmployeeChangeInboxController::class, 'index'])->name('employees.changes.index');
    Route::get('employees/changes/{change}', [\App\Http\Controllers\EmployeeChangeInboxController::class, 'show'])->whereNumber('change')->name('employees.changes.show');
    Route::get('employees/changes/{change}/aprobar', [\App\Http\Controllers\EmployeeChangeInboxController::class, 'confirm'])->whereNumber('change')->name('employees.changes.confirm');
    Route::post('employees/changes/{change}/aprobar', [\App\Http\Controllers\EmployeeChangeInboxController::class, 'approve'])->whereNumber('change')->name('employees.changes.approve');
    Route::post('employees/changes/{change}/rechazar', [\App\Http\Controllers\EmployeeChangeInboxController::class, 'reject'])->whereNumber('change')->name('employees.changes.reject');
    Route::post('employees/changes/{change}/valores', [\App\Http\Controllers\EmployeeChangeInboxController::class, 'reveal'])->whereNumber('change')->name('employees.changes.reveal');
    Route::post('employees/{employee}/iban', [EmployeeController::class, 'revealIban'])->whereNumber('employee')->name('employees.iban.reveal');
    Route::post('employees/{employee}/iban/guardar', [EmployeeController::class, 'updateIban'])->whereNumber('employee')->name('employees.iban.update');
    Route::post('employees/{employee}/iban/eliminar', [EmployeeController::class, 'destroyIban'])->whereNumber('employee')->name('employees.iban.destroy');
    Route::post('employees/{id}/restore', [EmployeeController::class, 'restore'])->whereNumber('id')->name('employees.restore');
    Route::delete('employees/{id}/force', [EmployeeController::class, 'forceDestroy'])->whereNumber('id')->name('employees.force-destroy');
    Route::resource('employees', EmployeeController::class);
    Route::post('employees/{employee}/documents', [EmployeeController::class, 'storeDocument'])->name('employees.documents.store');
    Route::put('employees/{employee}/documents/{document}', [EmployeeController::class, 'updateDocument'])->name('employees.documents.update');
    Route::get('employees/{employee}/documents/{document}/download', [EmployeeController::class, 'downloadDocument'])->name('employees.documents.download');
    Route::delete('employees/{employee}/documents/{document}', [EmployeeController::class, 'destroyDocument'])->name('employees.documents.destroy');
    Route::post('employees/{employee}/payrolls', [EmployeeController::class, 'uploadPayroll'])->name('employees.payrolls');
    Route::post('employees/payrolls/upload', [EmployeeController::class, 'uploadPayrollAuto'])->name('employees.payrolls.upload');

    // Nóminas
    Route::get('payrolls/{payroll}/view', [\App\Http\Controllers\PayrollController::class, 'view'])->whereNumber('payroll')->name('payrolls.view');
    Route::get('payroll/pending-send', [\App\Http\Controllers\PayrollController::class, 'pendingSend'])->name('payroll.pending-send');
    Route::get('payroll/process-status/{token}', [\App\Http\Controllers\PayrollController::class, 'processStatus'])->name('payroll.process-status');
    Route::post('payroll/send-bulk', [\App\Http\Controllers\PayrollController::class, 'sendBulk'])->name('payroll.send-bulk');
    Route::post('payroll/cancel-pending', [\App\Http\Controllers\PayrollController::class, 'cancelPending'])->name('payroll.cancel-pending');
    Route::post('payroll/pending-assign-employee', [\App\Http\Controllers\PayrollController::class, 'pendingAssignEmployee'])->name('payroll.pending-assign');
    Route::post('payroll/pending-remove', [\App\Http\Controllers\PayrollController::class, 'pendingRemove'])->name('payroll.pending-remove');
    Route::patch('payroll/{payroll}/assign', [\App\Http\Controllers\PayrollController::class, 'assignEmployee'])->name('payroll.assign');
    Route::patch('payroll/{payroll}/rename', [\App\Http\Controllers\PayrollController::class, 'rename'])->name('payroll.rename');
    Route::delete('payroll/{payroll}', [\App\Http\Controllers\PayrollController::class, 'destroy'])->name('payroll.destroy');

    // Pedidos (vista principal = listado de proveedores; segundo nivel = pedidos del proveedor)
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/supplier/{supplier}', [OrderController::class, 'supplierOrders'])->name('orders.supplier');
    Route::get('/orders/supplier/{supplier}/export', [OrderController::class, 'exportSupplierOrders'])->name('orders.supplier.export');
    Route::get('/orders/create', [OrderController::class, 'create'])->name('orders.create');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::get('/orders/{order}/edit', [OrderController::class, 'edit'])->name('orders.edit');
    Route::put('/orders/{order}', [OrderController::class, 'update'])->name('orders.update');
    Route::delete('/orders/{order}', [OrderController::class, 'destroy'])->name('orders.destroy');

    // Proveedores
    Route::resource('suppliers', \App\Http\Controllers\SupplierController::class);

    // Clientes: Pedidos clientes y Reparaciones (rutas independientes por submódulo)
    Route::prefix('clients')->name('clients.')->group(function () {
        Route::get('/', function () {
            if (auth()->user()->hasPermission('clients.orders.view')) {
                return redirect()->route('clients.orders.index');
            }
            if (auth()->user()->hasPermission('clients.repairs.view')) {
                return redirect()->route('clients.repairs.index');
            }
            abort(403);
        })->name('index');

        Route::prefix('orders')->name('orders.')->middleware('permission:clients.orders.view')->group(function () {
            Route::get('/', [\App\Http\Controllers\CustomerOrderController::class, 'index'])->name('index');
            Route::put('{customer_order}/status', [\App\Http\Controllers\CustomerOrderController::class, 'updateStatus'])->name('status')->middleware('permission:clients.orders.edit');
            Route::get('{store}/create', [\App\Http\Controllers\CustomerOrderController::class, 'create'])->name('create')->middleware('permission:clients.orders.create');
            Route::post('{store}', [\App\Http\Controllers\CustomerOrderController::class, 'store'])->name('store.post')->middleware('permission:clients.orders.create');
            Route::get('{store}/{customer_order}/edit', [\App\Http\Controllers\CustomerOrderController::class, 'edit'])->name('edit')->middleware('permission:clients.orders.edit');
            Route::put('{store}/{customer_order}', [\App\Http\Controllers\CustomerOrderController::class, 'update'])->name('update')->middleware('permission:clients.orders.edit');
            Route::delete('{store}/{customer_order}', [\App\Http\Controllers\CustomerOrderController::class, 'destroy'])->name('destroy')->middleware('permission:clients.orders.delete');
            Route::get('{store}', [\App\Http\Controllers\CustomerOrderController::class, 'storeIndex'])->name('store');
        });
        Route::prefix('repairs')->name('repairs.')->middleware('permission:clients.repairs.view')->group(function () {
            Route::get('/', [\App\Http\Controllers\CustomerRepairController::class, 'index'])->name('index');
            Route::put('{customer_repair}/status', [\App\Http\Controllers\CustomerRepairController::class, 'updateStatus'])->name('status')->middleware('permission:clients.repairs.edit');
            Route::get('{store}/create', [\App\Http\Controllers\CustomerRepairController::class, 'create'])->name('create')->middleware('permission:clients.repairs.create');
            Route::post('{store}', [\App\Http\Controllers\CustomerRepairController::class, 'store'])->name('store.post')->middleware('permission:clients.repairs.create');
            Route::get('{store}/{customer_repair}/edit', [\App\Http\Controllers\CustomerRepairController::class, 'edit'])->name('edit')->middleware('permission:clients.repairs.edit');
            Route::put('{store}/{customer_repair}', [\App\Http\Controllers\CustomerRepairController::class, 'update'])->name('update')->middleware('permission:clients.repairs.edit');
            Route::delete('{store}/{customer_repair}', [\App\Http\Controllers\CustomerRepairController::class, 'destroy'])->name('destroy')->middleware('permission:clients.repairs.delete');
            Route::get('{store}', [\App\Http\Controllers\CustomerRepairController::class, 'storeIndex'])->name('store');
        });
    });

    // Empresa
    Route::get('/company', [CompanyController::class, 'show'])->name('company.show');
    Route::put('/company', [CompanyController::class, 'update'])->name('company.update');
    Route::put('/company/rrhh-mail', [CompanyController::class, 'updateRrhhMail'])->name('company.update-rrhh-mail');
    Route::post('/company/businesses', [CompanyController::class, 'storeBusiness'])->name('company.businesses.store');
    Route::put('/company/businesses/{business}', [CompanyController::class, 'updateBusiness'])->name('company.businesses.update');
    Route::delete('/company/businesses/{business}', [CompanyController::class, 'destroyBusiness'])->name('company.businesses.destroy');

    // Tiendas
    Route::get('/stores/{store}/edit', [StoreController::class, 'edit'])->name('stores.edit');
    Route::post('/stores/{store}/bank-accounts', [StoreController::class, 'storeBankAccount'])->name('stores.bank-accounts.store');
    Route::delete('/bank-accounts/{bankAccount}', [StoreController::class, 'destroyBankAccount'])->name('bank-accounts.destroy');

    // Registros financieros - Rutas específicas ANTES del resource para evitar conflictos
    Route::get('/financial/export', [FinancialController::class, 'export'])->name('financial.export');
    Route::get('/financial/cash-control', [FinancialController::class, 'cashControl'])->name('financial.cash-control');
    Route::get('/financial/bank-control', [FinancialController::class, 'bankControl'])->name('financial.bank-control');
    Route::get('/financial/bank-import', [FinancialController::class, 'bankImportForm'])->name('financial.bank-import');
    Route::get('/financial/bank-import/template', [FinancialController::class, 'downloadBankImportTemplate'])->name('financial.bank-import.template');
    Route::post('/financial/bank-import', [FinancialController::class, 'bankImportStore'])->name('financial.bank-import.store');
    Route::get('/financial/bank-conciliation', [FinancialController::class, 'bankConciliation'])->name('financial.bank-conciliation');
    Route::get('/financial/bank-movements/{bankMovement}/edit', [FinancialController::class, 'editBankMovement'])->name('financial.bank-movements.edit');
    Route::put('/financial/bank-movements/{bankMovement}', [FinancialController::class, 'updateBankMovement'])->name('financial.bank-movements.update');
    Route::post('/financial/bank-movements/{bankMovement}/confirm-transfer', [FinancialController::class, 'confirmTransfer'])->name('financial.bank-movements.confirm-transfer');
    Route::post('/financial/bank-conciliation/{bankMovement}/link-expense', [FinancialController::class, 'linkBankMovementToExpense'])->name('financial.bank-conciliation.link-expense');
    Route::post('/financial/bank-conciliation/{bankMovement}/link-income', [FinancialController::class, 'linkBankMovementToIncome'])->name('financial.bank-conciliation.link-income');
    Route::post('/financial/bank-conciliation/{bankMovement}/create-expense', [FinancialController::class, 'createExpenseFromBankMovement'])->name('financial.bank-conciliation.create-expense');
    Route::post('/financial/bank-conciliation/{bankMovement}/conciliate-transfer', [FinancialController::class, 'conciliateAsTransfer'])->name('financial.bank-conciliation.conciliate-transfer');
    Route::post('/financial/bank-conciliation/{bankMovement}/conciliate-loan-payment', [LoanPaymentController::class, 'conciliateFromBank'])->name('financial.bank-conciliation.conciliate-loan-payment');
    Route::post('/financial/bank-conciliation/{bankMovement}/ignore', [FinancialController::class, 'ignoreBankMovement'])->name('financial.bank-conciliation.ignore');
    Route::delete('/financial/bank-conciliation/{bankMovement}', [FinancialController::class, 'destroyBankMovement'])->name('financial.bank-conciliation.destroy');
    Route::post('/financial/bank-conciliation/bulk-destroy', [FinancialController::class, 'destroyBulkBankMovements'])->name('financial.bank-conciliation.bulk-destroy');
    Route::get('/financial/bank-movements/available-expenses', [FinancialController::class, 'getAvailableExpenses'])->name('financial.bank-movements.available-expenses');
    Route::get('/financial/bank-movements/available-incomes', [FinancialController::class, 'getAvailableIncomes'])->name('financial.bank-movements.available-incomes');
    Route::put('/financial/bank-movements/{id}/conciliate', [FinancialController::class, 'conciliateBankMovement'])->name('financial.bank-movement.conciliate');
    Route::put('/financial/bank-movements/{id}/link', [FinancialController::class, 'linkBankMovement'])->name('financial.bank-movement.link');
    Route::post('/financial/bank-movements/create-expense', [FinancialController::class, 'createExpenseFromBankMovement'])->name('financial.bank-movement.create-expense');
    Route::put('/financial/bank-movements/{id}/ignore', [FinancialController::class, 'ignoreBankMovement'])->name('financial.bank-movement.ignore');
    Route::get('/financial/cash-control/{store}', [FinancialController::class, 'cashControlStore'])->name('financial.cash-control-store');
    Route::get('/financial/cash-control/{store}/{month}', [FinancialController::class, 'cashControlMonth'])->name('financial.cash-control-month');
    Route::post('/financial/cash-control/{store}/{month}/expense', [FinancialController::class, 'storeCashControlExpense'])->name('financial.cash-control-expense');
    Route::post('/financial/cash-control/{store}/day-comment', [FinancialController::class, 'storeCashControlDayComment'])->name('financial.cash-control-day-comment');
    Route::post('/financial/entry/{entry}/cash-real', [FinancialController::class, 'updateCashReal'])->name('financial.update-cash-real');
    Route::post('/financial/entry/{entry}/tpv-difference-expense', [FinancialController::class, 'storeTpvDifferenceExpense'])->name('financial.store-tpv-difference-expense');
    Route::get('/financial/add-cash-real-column', function () {
        try {
            \Illuminate\Support\Facades\Schema::table('financial_entries', function (\Illuminate\Database\Schema\Blueprint $table) {
                if (! \Illuminate\Support\Facades\Schema::hasColumn('financial_entries', 'cash_real')) {
                    $table->decimal('cash_real', 10, 2)->nullable()->after('cash_expenses');
                }
            });

            return redirect()->back()->with('success', 'Columna cash_real añadida correctamente');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Error: '.$e->getMessage());
        }
    })->name('financial.add-cash-real-column');
    Route::get('/financial/income', [FinancialController::class, 'income'])->name('financial.income');
    Route::get('/financial/expenses', [FinancialController::class, 'expenses'])->name('financial.expenses');
    Route::get('/financial/daily-closes', [FinancialController::class, 'dailyCloses'])->name('financial.daily-closes');
    Route::get('/financial/daily-closes/export', [FinancialController::class, 'exportDailyCloses'])->name('financial.daily-closes.export');
    // Papelera (módulo independiente con permisos trash.main.view, trash.main.edit, trash.main.delete)
    Route::get('/trash', [TrashController::class, 'index'])->name('trash.index');
    Route::post('/trash/restore/{id}', [TrashController::class, 'restore'])->name('trash.restore');
    Route::delete('/trash/force-delete/{id}', [TrashController::class, 'forceDelete'])->name('trash.force-delete');
    Route::post('/trash/empty', [TrashController::class, 'emptyTrash'])->name('trash.empty');
    Route::post('/financial/generate-daily-close-entries', [FinancialController::class, 'generateDailyCloseEntries'])->name('financial.generate-daily-close-entries');

    // Recogida de efectivo
    Route::get('/financial/cash-withdrawals/create', [FinancialController::class, 'createCashWithdrawal'])->name('financial.cash-withdrawals.create');
    Route::post('/financial/cash-withdrawals', [FinancialController::class, 'storeCashWithdrawal'])->name('financial.cash-withdrawals.store');
    Route::post('/financial/cash-deposits', [FinancialController::class, 'storeCashDeposit'])->name('financial.cash-deposits.store');
    Route::patch('/financial/{entry}/category', [FinancialController::class, 'updateExpenseCategory'])->name('financial.update-expense-category');
    Route::patch('/financial/{entry}/reporting-month', [FinancialController::class, 'updateReportingMonth'])->name('financial.update-reporting-month');
    Route::patch('/financial/{entry}/supplier', [FinancialController::class, 'updateExpenseSupplier'])->name('financial.update-expense-supplier');

    Route::resource('financial', FinancialController::class);

    // Roles
    Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
    Route::get('/roles/create', [RoleController::class, 'create'])->name('roles.create');
    Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
    Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
    Route::post('/roles/{role}/reset-permissions', [RoleController::class, 'resetPermissions'])->name('roles.reset-permissions');

    // Facturas
    Route::get('/invoices/upload', [InvoiceController::class, 'upload'])->name('invoices.upload');
    Route::post('/invoices/upload', [InvoiceController::class, 'storeFromUpload'])->name('invoices.upload.store');
    Route::post('/invoices/upload/batch', [InvoiceController::class, 'storeBatch'])->name('invoices.upload.batch');
    Route::get('/invoices/upload/review', [InvoiceController::class, 'reviewBatch'])->name('invoices.upload.review');
    Route::post('/invoices/upload/review/{item}/accept', [InvoiceController::class, 'acceptBatchItem'])->name('invoices.upload.batch.accept');
    Route::post('/invoices/upload/review/{item}/reject', [InvoiceController::class, 'rejectBatchItem'])->name('invoices.upload.batch.reject');
    Route::post('/invoices/upload/review/cancel', [InvoiceController::class, 'cancelBatch'])->name('invoices.upload.batch.cancel');
    Route::get('/invoices/upload/review/{item}/file', [InvoiceController::class, 'batchFile'])->name('invoices.upload.batch.file');
    Route::get('/invoices/clear-upload-session', [InvoiceController::class, 'clearUploadSession'])->name('invoices.clear-upload-session');
    Route::resource('invoices', InvoiceController::class);
    Route::get('/invoices/{invoice}/download', [InvoiceController::class, 'download'])->name('invoices.download');
    Route::get('/invoices/{invoice}/preview', [InvoiceController::class, 'preview'])->name('invoices.preview');
    Route::get('/invoices/{invoice}/serve', [InvoiceController::class, 'serve'])->name('invoices.serve');

    // Ventas Declaradas
    Route::get('/declared-sales', [DeclaredSalesController::class, 'index'])->name('declared-sales.index');
    Route::get('/declared-sales/export', [DeclaredSalesController::class, 'export'])->name('declared-sales.export');
    Route::post('/declared-sales/generate-from-daily-closes', [DeclaredSalesController::class, 'generateFromDailyCloses'])->name('declared-sales.generate-from-daily-closes');

    // Ajustes - hubs de módulos (dashboard, facturas, pedidos, clientes…)
    Route::get('/settings/hub/{group}', [\App\Http\Controllers\SettingsHubController::class, 'show'])->name('settings-hub.show');

    // Ajustes - conexión con el proveedor de IA (solo superadministrador)
    Route::get('/settings/ai-connection', [AiConnectionSettingsController::class, 'edit'])->name('settings.ai-connection.edit');
    Route::put('/settings/ai-connection', [AiConnectionSettingsController::class, 'update'])->name('settings.ai-connection.update');
    Route::delete('/settings/ai-connection', [AiConnectionSettingsController::class, 'destroy'])->name('settings.ai-connection.destroy');

    // Ajustes - columnas de tablas de pedidos
    Route::get('/settings/orders/table-columns', [\App\Http\Controllers\OrderTableSettingsController::class, 'index'])->name('order-table-settings.index');
    Route::put('/settings/orders/table-columns', [\App\Http\Controllers\OrderTableSettingsController::class, 'update'])->name('order-table-settings.update');

    // Configuración - Reducción de Efectivo por Tienda
    Route::get('/settings/cash-reductions', [StoreCashReductionController::class, 'index'])->name('store-cash-reductions.index');
    Route::put('/settings/cash-reductions', [StoreCashReductionController::class, 'update'])->name('store-cash-reductions.update');

    // Ajustes - Módulos (solo SuperAdmin)
    Route::get('/settings/modules', [ModuleSettingsController::class, 'index'])->name('module-settings.index');
    Route::put('/settings/modules', [ModuleSettingsController::class, 'update'])->name('module-settings.update');

    // Ajustes - Cierre de caja (nombres POS y toggle vales)
    Route::get('/settings/daily-close', [\App\Http\Controllers\DailyCloseSettingsController::class, 'index'])->name('daily-close-settings.index');
    Route::put('/settings/daily-close', [\App\Http\Controllers\DailyCloseSettingsController::class, 'update'])->name('daily-close-settings.update');

    // Objetivos mensuales
    Route::get('/objectives', [MonthlyObjectiveController::class, 'index'])->name('objectives.index');
    Route::get('/objectives/import', [MonthlyObjectiveController::class, 'importForm'])->name('objectives.import');
    Route::get('/objectives/import/template', [MonthlyObjectiveController::class, 'downloadTemplate'])->name('objectives.import.template');
    Route::post('/objectives/import', [MonthlyObjectiveController::class, 'processImport'])->name('objectives.import.process');
    Route::get('/objectives/store/{store}/{year}', [MonthlyObjectiveController::class, 'storeMonths'])->name('objectives.store-months');
    Route::get('/objectives/store/{store}/{year}/{month}', [MonthlyObjectiveController::class, 'monthDetail'])->name('objectives.month');
    Route::put('/objectives/store/{store}/{year}/{month}/bases', [MonthlyObjectiveController::class, 'updateMonthBases'])->name('objectives.update-month-bases');
    Route::put('/objectives/rows/{objectiveDailyRow}', [MonthlyObjectiveController::class, 'updateBase'])->name('objectives.update-base');

    // Ajustes - Objetivos de ventas (definiciones + porcentajes por mes)
    Route::get('/settings/objectives', [MonthlyObjectiveSettingController::class, 'index'])->name('objectives-settings.index');
    Route::post('/settings/objectives', [MonthlyObjectiveSettingController::class, 'store'])->name('objectives-settings.store');
    Route::post('/settings/objectives/definitions', [MonthlyObjectiveSettingController::class, 'storeObjectiveDefinition'])->name('objectives-settings.definitions.store');
    Route::delete('/settings/objectives/definitions/{objective_definition}', [MonthlyObjectiveSettingController::class, 'destroyObjectiveDefinition'])->name('objectives-settings.definitions.destroy');
    Route::delete('/settings/objectives/{objectives_setting}', [MonthlyObjectiveSettingController::class, 'destroy'])->name('objectives-settings.destroy');

    // Horas extras
    Route::get('/overtime', [OvertimeController::class, 'index'])->name('overtime.index');
    Route::get('/overtime/store/{store}/{year}', [OvertimeController::class, 'storeMonths'])->name('overtime.store-months');
    Route::get('/overtime/store/{store}/{year}/{month}', [OvertimeController::class, 'monthDetail'])->name('overtime.month');
    Route::get('/overtime/store/{store}/{year}/{month}/create', [OvertimeController::class, 'create'])->name('overtime.create');
    Route::post('/overtime/store/{store}/{year}/{month}', [OvertimeController::class, 'store'])->name('overtime.store');
    Route::get('/overtime/employee/{employee}', [OvertimeController::class, 'employeeDetail'])->name('overtime.employee');
    Route::get('/overtime/records/{overtimeRecord}/edit', [OvertimeController::class, 'editRecord'])->name('overtime.records.edit');
    Route::put('/overtime/records/{overtimeRecord}', [OvertimeController::class, 'updateRecord'])->name('overtime.records.update');
    Route::delete('/overtime/records/{overtimeRecord}', [OvertimeController::class, 'destroyRecord'])->name('overtime.records.destroy');

    // Vacaciones
    Route::get('/vacations', [VacationController::class, 'index'])->name('vacations.index');
    Route::get('/vacations/store/{store}/{year}', [VacationController::class, 'storeView'])->name('vacations.store');
    Route::get('/vacations/store/{store}/{year}/calendar', [VacationController::class, 'calendarMonths'])->name('vacations.calendar-months');
    Route::get('/vacations/store/{store}/{year}/{month}', [VacationController::class, 'calendarMonth'])->name('vacations.calendar-month');
    Route::put('/vacations/store/{store}/{year}/periods', [VacationController::class, 'updatePeriods'])->name('vacations.update-periods');
    Route::post('/vacations/days', [VacationController::class, 'toggleDay'])->name('vacations.toggle-day');
    Route::post('/vacations/days/bulk', [VacationController::class, 'registerWeeks'])->name('vacations.register-weeks');

    // Workforce admin
    Route::get('/workforce/time-control', [\App\Http\Controllers\Workforce\TimeControlController::class, 'index'])->name('workforce.time-control');
    Route::get('/workforce/time-control/pendientes', [\App\Http\Controllers\Workforce\TimeControlPendingController::class, 'index'])->name('workforce.time-control.pending');
    Route::get('/workforce/time-control/empleados', [\App\Http\Controllers\Workforce\TimeControlEmployeesController::class, 'index'])->name('workforce.time-control.employees');
    Route::get('/workforce/time-control/historial', [\App\Http\Controllers\Workforce\TimeControlHistoryController::class, 'index'])->name('workforce.time-control.history');
    Route::post('/workforce/time-control/export', [\App\Http\Controllers\Workforce\TimeControlExportController::class, 'download'])->name('workforce.time-control.export');
    Route::get('/workforce/workdays', [\App\Http\Controllers\Workforce\WorkdayAdminController::class, 'index'])->name('workforce.workdays.index');
    Route::get('/workforce/workdays/{workday}', [\App\Http\Controllers\Workforce\WorkdayAdminController::class, 'show'])->name('workforce.workdays.show');
    Route::get('/workforce/validations', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'index'])->name('workforce.validations.index');
    Route::post('/workforce/validations/propose', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'propose'])->name('workforce.validations.propose');
    Route::post('/workforce/validations/confirm', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'confirm'])->name('workforce.validations.confirm');
    Route::post('/workforce/validations/confirm-manual', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'confirmManual'])->name('workforce.validations.confirm-manual');
    Route::post('/workforce/validations/bulk-preview', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'bulkPreview'])->name('workforce.validations.bulk-preview');
    Route::post('/workforce/validations/bulk-review', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'bulkReview'])->name('workforce.validations.bulk-review');
    Route::post('/workforce/validations/bulk-confirm', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'bulkConfirm'])->name('workforce.validations.bulk-confirm');
    Route::post('/workforce/validations/reconcile-bulk', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'reconcileBulk'])->name('workforce.validations.reconcile-bulk');
    Route::post('/workforce/validations/{validation}/reconcile', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'reconcile'])->name('workforce.validations.reconcile');
    Route::post('/workforce/validations/{validation}/reopen', [\App\Http\Controllers\Workforce\WorkdayValidationController::class, 'reopen'])->name('workforce.validations.reopen');
    Route::get('/workforce/daily-labor', [\App\Http\Controllers\Workforce\DailyLaborResultController::class, 'index'])->name('workforce.daily-labor.index');
    Route::post('/workforce/daily-labor/recalculate-week', [\App\Http\Controllers\Workforce\DailyLaborResultController::class, 'recalculateWeek'])->name('workforce.daily-labor.recalculate-week');
    Route::get('/workforce/daily-labor/{result}', [\App\Http\Controllers\Workforce\DailyLaborResultController::class, 'show'])->name('workforce.daily-labor.show');
    Route::post('/workforce/daily-labor/{result}/recalculate', [\App\Http\Controllers\Workforce\DailyLaborResultController::class, 'recalculate'])->name('workforce.daily-labor.recalculate');
    Route::get('/workforce/monthly-balances', [\App\Http\Controllers\Workforce\MonthlyLaborBalanceController::class, 'index'])->name('workforce.monthly-balances.index');
    Route::post('/workforce/monthly-balances/recalculate-all', [\App\Http\Controllers\Workforce\MonthlyLaborBalanceController::class, 'recalculateAll'])->name('workforce.monthly-balances.recalculate-all');
    Route::get('/workforce/monthly-balances/{balance}', [\App\Http\Controllers\Workforce\MonthlyLaborBalanceController::class, 'show'])->name('workforce.monthly-balances.show');
    Route::post('/workforce/monthly-balances/{balance}/recalculate', [\App\Http\Controllers\Workforce\MonthlyLaborBalanceController::class, 'recalculate'])->name('workforce.monthly-balances.recalculate');
    Route::post('/workforce/labor-periods/{period}/close', [\App\Http\Controllers\Workforce\MonthlyLaborBalanceController::class, 'close'])->name('workforce.monthly-balances.close');
    Route::post('/workforce/labor-periods/{period}/reopen', [\App\Http\Controllers\Workforce\MonthlyLaborBalanceController::class, 'reopen'])->name('workforce.monthly-balances.reopen');
    Route::get('/workforce/additional-hours', [\App\Http\Controllers\Workforce\AdditionalHourController::class, 'index'])->name('workforce.additional-hours.index');
    Route::post('/workforce/additional-hours/detect', [\App\Http\Controllers\Workforce\AdditionalHourController::class, 'detect'])->name('workforce.additional-hours.detect');
    Route::get('/workforce/additional-hours/{case}', [\App\Http\Controllers\Workforce\AdditionalHourController::class, 'show'])->name('workforce.additional-hours.show');
    Route::post('/workforce/additional-hours/{case}/start-review', [\App\Http\Controllers\Workforce\AdditionalHourController::class, 'startReview'])->name('workforce.additional-hours.start-review');
    Route::post('/workforce/additional-hours/{case}/decide', [\App\Http\Controllers\Workforce\AdditionalHourController::class, 'decide'])->name('workforce.additional-hours.decide');
    Route::get('/workforce/hour-bank', [\App\Http\Controllers\Workforce\HourBankController::class, 'index'])->name('workforce.hour-bank.index');
    Route::get('/workforce/hour-bank/employees/{employee}', [\App\Http\Controllers\Workforce\HourBankController::class, 'show'])->name('workforce.hour-bank.show');
    Route::post('/workforce/hour-bank/decisions/{decision}/classify', [\App\Http\Controllers\Workforce\HourBankController::class, 'classify'])->name('workforce.hour-bank.classify');
    Route::post('/workforce/hour-bank/decisions/{decision}/credit', [\App\Http\Controllers\Workforce\HourBankController::class, 'credit'])->name('workforce.hour-bank.credit');
    Route::post('/workforce/hour-bank/employees/{employee}/reserve', [\App\Http\Controllers\Workforce\HourBankController::class, 'reserve'])->name('workforce.hour-bank.reserve');
    Route::post('/workforce/hour-bank/reservations/{reservation}/release', [\App\Http\Controllers\Workforce\HourBankController::class, 'release'])->name('workforce.hour-bank.release');
    Route::post('/workforce/hour-bank/reservations/{reservation}/consume', [\App\Http\Controllers\Workforce\HourBankController::class, 'consume'])->name('workforce.hour-bank.consume');
    Route::post('/workforce/hour-bank/employees/{employee}/adjust', [\App\Http\Controllers\Workforce\HourBankController::class, 'adjust'])->name('workforce.hour-bank.adjust');
    Route::post('/workforce/hour-bank/employees/{employee}/pay', [\App\Http\Controllers\Workforce\HourBankController::class, 'pay'])->name('workforce.hour-bank.pay');
    Route::post('/workforce/hour-bank/cases/{case}/recognize', [\App\Http\Controllers\Workforce\HourBankController::class, 'recognize'])->name('workforce.hour-bank.recognize');
    Route::post('/workforce/hour-bank/cases/{case}/reject', [\App\Http\Controllers\Workforce\HourBankController::class, 'rejectCase'])->name('workforce.hour-bank.reject');
    Route::post('/workforce/hour-bank/reservations/{reservation}/confirm-enjoyment', [\App\Http\Controllers\Workforce\HourBankController::class, 'confirmEnjoyment'])->name('workforce.hour-bank.confirm-enjoyment');
    Route::get('/workforce/corrections', [\App\Http\Controllers\Workforce\PunchCorrectionAdminController::class, 'index'])->name('workforce.corrections.index');
    Route::get('/workforce/workdays/{workday}/corrections/create', [\App\Http\Controllers\Workforce\PunchCorrectionAdminController::class, 'create'])->name('workforce.corrections.create');
    Route::post('/workforce/workdays/{workday}/corrections', [\App\Http\Controllers\Workforce\PunchCorrectionAdminController::class, 'store'])->name('workforce.corrections.store');
    Route::get('/workforce/corrections/{correction}', [\App\Http\Controllers\Workforce\PunchCorrectionAdminController::class, 'show'])->name('workforce.corrections.show');
    Route::post('/workforce/corrections/{correction}/approve', [\App\Http\Controllers\Workforce\PunchCorrectionAdminController::class, 'approve'])->name('workforce.corrections.approve');
    Route::post('/workforce/corrections/{correction}/reject', [\App\Http\Controllers\Workforce\PunchCorrectionAdminController::class, 'reject'])->name('workforce.corrections.reject');
    Route::get('/workforce/devices', [\App\Http\Controllers\Workforce\DeviceAdminPageController::class, 'index'])->name('workforce.admin.devices');
    Route::post('/workforce/devices', [\App\Http\Controllers\Workforce\DeviceAdminPageController::class, 'store'])->name('workforce.admin.devices.store');
    Route::post('/workforce/devices/{device}/reveal-code', [\App\Http\Controllers\Workforce\DeviceAdminPageController::class, 'revealCode'])->name('workforce.admin.devices.reveal-code');
    Route::post('/workforce/devices/{device}/revoke', [\App\Http\Controllers\Workforce\DeviceAdminPageController::class, 'revoke'])->name('workforce.admin.devices.revoke');
    Route::delete('/workforce/devices/{device}', [\App\Http\Controllers\Workforce\DeviceAdminPageController::class, 'destroy'])->name('workforce.admin.devices.destroy');
    Route::post('/workforce/devices/api', [\App\Http\Controllers\Workforce\DeviceAdminController::class, 'store'])->name('workforce.devices.store');
    Route::post('/workforce/devices/api/{device}/revoke', [\App\Http\Controllers\Workforce\DeviceAdminController::class, 'revoke'])->name('workforce.devices.revoke');
    Route::delete('/workforce/devices/api/{device}', [\App\Http\Controllers\Workforce\DeviceAdminController::class, 'destroy'])->name('workforce.devices.destroy');
    Route::post('/workforce/employees/{employee}/pins', [\App\Http\Controllers\Workforce\PinAdminController::class, 'store'])->name('workforce.pins.store');

    // Workforce · Horarios y turnos (Fase 4.3)
    Route::get('/workforce/schedules', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'index'])->name('workforce.schedules.index');
    Route::get('/workforce/schedules/day', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'day'])->name('workforce.schedules.day');
    Route::get('/workforce/schedules/month', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'month'])->name('workforce.schedules.month');
    Route::post('/workforce/schedules/slot-preview', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'previewSlot'])->name('workforce.schedules.slot-preview');
    Route::post('/workforce/schedules/shifts', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'storeShift'])->name('workforce.schedules.shifts.store');
    Route::put('/workforce/schedules/shifts/{shift}', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'updateShift'])->name('workforce.schedules.shifts.update');
    Route::post('/workforce/schedules/shifts/{shift}/update', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'updateShift'])->name('workforce.schedules.shifts.update.post');
    Route::delete('/workforce/schedules/shifts/{shift}', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'destroyShift'])->name('workforce.schedules.shifts.destroy');
    Route::post('/workforce/schedules/shifts/{shift}/delete', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'destroyShift'])->name('workforce.schedules.shifts.destroy.post');
    Route::post('/workforce/schedules/absences', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'storeAbsence'])->name('workforce.schedules.absences.store');
    Route::put('/workforce/schedules/absences/{absence}', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'updateAbsence'])->name('workforce.schedules.absences.update');
    Route::post('/workforce/schedules/absences/{absence}/update', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'updateAbsence'])->name('workforce.schedules.absences.update.post');
    Route::delete('/workforce/schedules/absences/{absence}', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'destroyAbsence'])->name('workforce.schedules.absences.destroy');
    Route::post('/workforce/schedules/absences/{absence}/delete', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'destroyAbsence'])->name('workforce.schedules.absences.destroy.post');
    Route::post('/workforce/schedules/delete-batch', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'deleteBatch'])->name('workforce.schedules.delete-batch');
    Route::post('/workforce/schedules/restore-deleted-batch', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'restoreDeletedBatch'])->name('workforce.schedules.restore-deleted-batch');
    Route::post('/workforce/schedules/redelete-restored-batch', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'redeleteRestoredBatch'])->name('workforce.schedules.redelete-restored-batch');
    Route::post('/workforce/schedules/publish', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'publish'])->name('workforce.schedules.publish');
    Route::get('/workforce/schedules/publish-preview', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'publishPreview'])->name('workforce.schedules.publish-preview');
    Route::post('/workforce/schedules/publish-review', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'publishReview'])->name('workforce.schedules.publish-review');
    Route::post('/workforce/schedules/publish-batch', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'publishBatch'])->name('workforce.schedules.publish-batch');
    Route::get('/workforce/schedules/changes', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'changes'])->name('workforce.schedules.changes');
    Route::post('/workforce/schedules/copy-week', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'copyWeek'])->name('workforce.schedules.copy-week');
    Route::post('/workforce/schedules/paste', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'paste'])->name('workforce.schedules.paste');
    Route::post('/workforce/schedules/transfer-employee-week', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'transferEmployeeWeek'])->name('workforce.schedules.transfer-employee-week');
    Route::post('/workforce/schedules/undo-employee-week-transfer', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'undoEmployeeWeekTransfer'])->name('workforce.schedules.undo-employee-week-transfer');
    Route::post('/workforce/schedules/apply-template', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'applyTemplate'])->name('workforce.schedules.apply-template');
    Route::post('/workforce/schedules/bulk-role', [\App\Http\Controllers\Workforce\ScheduleCalendarController::class, 'bulkRole'])->name('workforce.schedules.bulk-role');
    Route::get('/workforce/schedule-roles', [\App\Http\Controllers\Workforce\ScheduleRoleController::class, 'index'])->name('workforce.schedule-roles.index');
    Route::post('/workforce/schedule-roles', [\App\Http\Controllers\Workforce\ScheduleRoleController::class, 'store'])->name('workforce.schedule-roles.store');
    Route::put('/workforce/schedule-roles/{role}', [\App\Http\Controllers\Workforce\ScheduleRoleController::class, 'update'])->name('workforce.schedule-roles.update');
    Route::delete('/workforce/schedule-roles/{role}', [\App\Http\Controllers\Workforce\ScheduleRoleController::class, 'destroy'])->name('workforce.schedule-roles.destroy');
    Route::get('/workforce/schedule-templates', [\App\Http\Controllers\Workforce\ScheduleTemplateController::class, 'index'])->name('workforce.schedule-templates.index');
    Route::post('/workforce/schedule-templates', [\App\Http\Controllers\Workforce\ScheduleTemplateController::class, 'store'])->name('workforce.schedule-templates.store');
    Route::delete('/workforce/schedule-templates/{template}', [\App\Http\Controllers\Workforce\ScheduleTemplateController::class, 'destroy'])->name('workforce.schedule-templates.destroy');

    // Ajustes RR.HH. · Control horario (propuesta Validado) vs políticas laborales (4.4.1)
    Route::get('/settings/workforce/time-control', [\App\Http\Controllers\Settings\WorkforceTimeControlSettingsController::class, 'index'])->name('settings.workforce.time-control');
    Route::post('/settings/workforce/time-control', [\App\Http\Controllers\Settings\WorkforceTimeControlSettingsController::class, 'update'])->name('settings.workforce.time-control.update');
    Route::get('/settings/workforce/store-operating-hours', [\App\Http\Controllers\Settings\WorkforceStoreOperatingHoursController::class, 'index'])->name('settings.workforce.store-operating-hours');
    Route::post('/settings/workforce/store-operating-hours', [\App\Http\Controllers\Settings\WorkforceStoreOperatingHoursController::class, 'update'])->name('settings.workforce.store-operating-hours.update');
    Route::get('/settings/workforce/labor-policies', [\App\Http\Controllers\Settings\WorkforceLaborPolicySettingsController::class, 'index'])->name('settings.workforce.labor-policies');
    Route::post('/settings/workforce/labor-policies', [\App\Http\Controllers\Settings\WorkforceLaborPolicySettingsController::class, 'update'])->name('settings.workforce.labor-policies.update');
    Route::get('/settings/workforce/contract-profiles', [\App\Http\Controllers\Settings\WorkforceContractProfileSettingsController::class, 'index'])->name('settings.workforce.contract-profiles');
    Route::post('/settings/workforce/contract-profiles', [\App\Http\Controllers\Settings\WorkforceContractProfileSettingsController::class, 'store'])->name('settings.workforce.contract-profiles.store');
    Route::put('/settings/workforce/contract-profiles/{profile}', [\App\Http\Controllers\Settings\WorkforceContractProfileSettingsController::class, 'update'])->name('settings.workforce.contract-profiles.update');
    Route::post('/settings/workforce/contract-profiles/{profile}/deactivate', [\App\Http\Controllers\Settings\WorkforceContractProfileSettingsController::class, 'deactivate'])->name('settings.workforce.contract-profiles.deactivate');
    // Compatibilidad: la asignación vive en la ficha del empleado.
    Route::post('/settings/workforce/contract-profiles/assign', [EmployeeController::class, 'assignContractProfileLegacy'])->name('settings.workforce.contract-profiles.assign');
    Route::post('/employees/{employee}/contract-assignment', [EmployeeController::class, 'assignContractProfile'])->name('employees.contract-assignment');
    Route::post('/employees/{employee}/contract-temporary', [EmployeeController::class, 'storeTemporaryContractChange'])->name('employees.contract-temporary');
    Route::post('/employees/{employee}/contract-temporary/{assignment}/cancel', [EmployeeController::class, 'cancelTemporaryContractChange'])->name('employees.contract-temporary.cancel');
    Route::post('/employees/{employee}/contract-temporary/{assignment}/reschedule', [EmployeeController::class, 'rescheduleTemporaryContractChange'])->name('employees.contract-temporary.reschedule');
    Route::get('/settings/workforce/absence-types', [\App\Http\Controllers\Settings\WorkforceAbsenceTypesSettingsController::class, 'index'])->name('settings.workforce.absence-types');
    Route::get('/settings/workforce/absence-types/{type}/advanced', [\App\Http\Controllers\Settings\WorkforceAbsenceTypesSettingsController::class, 'advancedPanel'])->name('settings.workforce.absence-types.advanced');
    Route::post('/settings/workforce/absence-types/bulk', [\App\Http\Controllers\Settings\WorkforceAbsenceTypesSettingsController::class, 'bulkUpdate'])->name('settings.workforce.absence-types.bulk');
    Route::put('/settings/workforce/absence-types/{type}', [\App\Http\Controllers\Settings\WorkforceAbsenceTypesSettingsController::class, 'update'])->name('settings.workforce.absence-types.update');
    Route::post('/settings/workforce/absence-types/{type}/rules', [\App\Http\Controllers\Settings\WorkforceAbsenceTypesSettingsController::class, 'publishRule'])->name('settings.workforce.absence-types.rules');

    // Ajustes - Horas extras (tipos + precios por empleada)
    Route::get('/settings/overtime', [OvertimeSettingController::class, 'index'])->name('overtime-settings.index');
    Route::put('/settings/overtime', [OvertimeSettingController::class, 'update'])->name('overtime-settings.update');
    Route::post('/settings/overtime-types', [OvertimeSettingController::class, 'storeType'])->name('overtime-types.store');
    Route::put('/settings/overtime-types/{overtimeType}', [OvertimeSettingController::class, 'updateType'])->name('overtime-types.update');
    Route::delete('/settings/overtime-types/{overtimeType}', [OvertimeSettingController::class, 'destroyType'])->name('overtime-types.destroy');

    // Ajustes - Productos
    Route::get('/settings/products', [\App\Http\Controllers\ProductSettingsController::class, 'index'])->name('product-settings.index');
    Route::get('/settings/products/create', [\App\Http\Controllers\ProductSettingsController::class, 'create'])->name('product-settings.create');
    Route::post('/settings/products', [\App\Http\Controllers\ProductSettingsController::class, 'store'])->name('product-settings.store');
    Route::get('/settings/products/{product}/edit', [\App\Http\Controllers\ProductSettingsController::class, 'edit'])->name('product-settings.edit');
    Route::put('/settings/products/{product}', [\App\Http\Controllers\ProductSettingsController::class, 'update'])->name('product-settings.update');
    Route::delete('/settings/products/{product}', [\App\Http\Controllers\ProductSettingsController::class, 'destroy'])->name('product-settings.destroy');
    Route::post('/settings/products/categories', [\App\Http\Controllers\ProductSettingsController::class, 'storeCategory'])->name('product-settings.categories.store');

    // Ajustes - Inventarios (solo toggle anillos)
    Route::get('/settings/inventories', [\App\Http\Controllers\InventorySettingsController::class, 'index'])->name('inventory-settings.index');
    Route::post('/settings/inventories/toggle-rings', [\App\Http\Controllers\InventorySettingsController::class, 'toggleRings'])->name('inventory-settings.toggle-rings');

    // Ajustes - Categorías de gastos (por empresa)
    Route::get('/settings/expense-categories', [\App\Http\Controllers\ExpenseCategorySettingsController::class, 'index'])->name('expense-categories-settings.index');
    Route::post('/settings/expense-categories', [\App\Http\Controllers\ExpenseCategorySettingsController::class, 'store'])->name('expense-categories-settings.store');
    Route::put('/settings/expense-categories/{expenseCategory}', [\App\Http\Controllers\ExpenseCategorySettingsController::class, 'update'])->name('expense-categories-settings.update');
    Route::delete('/settings/expense-categories/{expenseCategory}', [\App\Http\Controllers\ExpenseCategorySettingsController::class, 'destroy'])->name('expense-categories-settings.destroy');

    // Ajustes - Puestos de empleado (fichas RRHH)
    Route::get('/settings/job-positions', [\App\Http\Controllers\JobPositionSettingsController::class, 'index'])->name('job-positions-settings.index');
    Route::post('/settings/job-positions', [\App\Http\Controllers\JobPositionSettingsController::class, 'store'])->name('job-positions-settings.store');
    Route::put('/settings/job-positions/{jobPosition}', [\App\Http\Controllers\JobPositionSettingsController::class, 'update'])->name('job-positions-settings.update');
    Route::delete('/settings/job-positions/{jobPosition}', [\App\Http\Controllers\JobPositionSettingsController::class, 'destroy'])->name('job-positions-settings.destroy');

    // Ajustes - Tipos de préstamo
    Route::get('/settings/loan-types', [LoanTypeController::class, 'index'])->name('loan-types-settings.index');
    Route::post('/settings/loan-types', [LoanTypeController::class, 'store'])->name('loan-types-settings.store');
    Route::put('/settings/loan-types/{loanType}', [LoanTypeController::class, 'update'])->name('loan-types-settings.update');
    Route::delete('/settings/loan-types/{loanType}', [LoanTypeController::class, 'destroy'])->name('loan-types-settings.destroy');
    // Plantillas de email RRHH
    Route::get('/settings/email-templates', [\App\Http\Controllers\EmailTemplateController::class, 'index'])->name('email-templates-settings.index');
    Route::get('/settings/email-templates/create', [\App\Http\Controllers\EmailTemplateController::class, 'create'])->name('email-templates-settings.create');
    Route::post('/settings/email-templates', [\App\Http\Controllers\EmailTemplateController::class, 'store'])->name('email-templates-settings.store');
    Route::get('/settings/email-templates/{email_template}/edit', [\App\Http\Controllers\EmailTemplateController::class, 'edit'])->name('email-templates-settings.edit');
    Route::put('/settings/email-templates/{email_template}', [\App\Http\Controllers\EmailTemplateController::class, 'update'])->name('email-templates-settings.update');
    Route::delete('/settings/email-templates/{email_template}', [\App\Http\Controllers\EmailTemplateController::class, 'destroy'])->name('email-templates-settings.destroy');

    // Carteras de Efectivo
    Route::get('/cash-wallets', [CashWalletController::class, 'index'])->name('cash-wallets.index');
    Route::get('/cash-wallets/create', [CashWalletController::class, 'create'])->name('cash-wallets.create');
    Route::post('/cash-wallets', [CashWalletController::class, 'store'])->name('cash-wallets.store');
    Route::get('/cash-wallets/{cashWallet}', [CashWalletController::class, 'show'])->name('cash-wallets.show');
    Route::get('/cash-wallets/{cashWallet}/edit', [CashWalletController::class, 'edit'])->name('cash-wallets.edit');
    Route::put('/cash-wallets/{cashWallet}', [CashWalletController::class, 'update'])->name('cash-wallets.update');
    Route::delete('/cash-wallets/{cashWallet}', [CashWalletController::class, 'destroy'])->name('cash-wallets.destroy');
    Route::post('/cash-wallets/{cashWallet}/expense', [CashWalletController::class, 'storeExpense'])->name('cash-wallets.expense');
    Route::post('/cash-wallets/expense-quick', [CashWalletController::class, 'storeExpenseQuick'])->name('cash-wallets.expense-quick');
    Route::get('/cash-wallets/{cashWallet}/expenses/{expense}/edit', [CashWalletController::class, 'editExpense'])->name('cash-wallets.expenses.edit');
    Route::put('/cash-wallets/{cashWallet}/expenses/{expense}', [CashWalletController::class, 'updateExpense'])->name('cash-wallets.expenses.update');
    Route::delete('/cash-wallets/{cashWallet}/expenses/{expense}', [CashWalletController::class, 'destroyExpense'])->name('cash-wallets.expenses.destroy');
    Route::post('/cash-wallets/{cashWallet}/transfer', [CashWalletController::class, 'storeTransfer'])->name('cash-wallets.transfer');
    Route::get('/cash-wallets/{cashWallet}/transfers/{transfer}/edit', [CashWalletController::class, 'editTransfer'])->name('cash-wallets.transfers.edit');
    Route::put('/cash-wallets/{cashWallet}/transfers/{transfer}', [CashWalletController::class, 'updateTransfer'])->name('cash-wallets.transfers.update');
    Route::delete('/cash-wallets/{cashWallet}/transfers/{transfer}', [CashWalletController::class, 'destroyTransfer'])->name('cash-wallets.transfers.destroy');
    Route::get('/cash-wallets/{cashWallet}/withdrawals/{withdrawal}/edit', [CashWalletController::class, 'editWithdrawal'])->name('cash-wallets.withdrawals.edit');
    Route::put('/cash-wallets/{cashWallet}/withdrawals/{withdrawal}', [CashWalletController::class, 'updateWithdrawal'])->name('cash-wallets.withdrawals.update');
    Route::delete('/cash-wallets/{cashWallet}/withdrawals/{withdrawal}', [CashWalletController::class, 'destroyWithdrawal'])->name('cash-wallets.withdrawals.destroy');

    // Traspasos
    Route::get('/transfers', [TransferController::class, 'index'])->name('transfers.index');
    Route::get('/transfers/create', [TransferController::class, 'create'])->name('transfers.create');
    Route::post('/transfers', [TransferController::class, 'store'])->name('transfers.store');
    Route::get('/transfers/{transfer}/edit', [TransferController::class, 'edit'])->name('transfers.edit');
    Route::put('/transfers/{transfer}', [TransferController::class, 'update'])->name('transfers.update');
    Route::delete('/transfers/{transfer}', [TransferController::class, 'destroy'])->name('transfers.destroy');

    // Préstamos
    Route::get('/loans', [LoanController::class, 'index'])->name('loans.index');
    Route::get('/loans/create', [LoanController::class, 'create'])->name('loans.create');
    Route::post('/loans', [LoanController::class, 'store'])->name('loans.store');
    Route::get('/loans/{loan}', [LoanController::class, 'show'])->name('loans.show');
    Route::get('/loans/{loan}/edit', [LoanController::class, 'edit'])->name('loans.edit');
    Route::put('/loans/{loan}', [LoanController::class, 'update'])->name('loans.update');
    Route::delete('/loans/{loan}', [LoanController::class, 'destroy'])->name('loans.destroy');
    Route::post('/loans/{loan}/payments', [LoanPaymentController::class, 'store'])->name('loans.payments.store');
    Route::get('/loans/{loan}/payments/{payment}/edit', [LoanPaymentController::class, 'edit'])->name('loans.payments.edit');
    Route::put('/loans/{loan}/payments/{payment}', [LoanPaymentController::class, 'update'])->name('loans.payments.update');
    Route::delete('/loans/{loan}/payments/{payment}', [LoanPaymentController::class, 'destroy'])->name('loans.payments.destroy');

    // Inventarios por categoría
    Route::get('/inventory/categories', [\App\Http\Controllers\CategoryInventoryController::class, 'categories'])->name('inventory.categories.index');
    Route::get('/inventory/categories/{category}/inventories', [\App\Http\Controllers\CategoryInventoryController::class, 'inventories'])->name('inventory.categories.inventories');
    Route::get('/inventory/categories/{category}/inventories/create', [\App\Http\Controllers\CategoryInventoryController::class, 'create'])->name('inventory.categories.create');
    Route::post('/inventory/categories/{category}/inventories', [\App\Http\Controllers\CategoryInventoryController::class, 'store'])->name('inventory.categories.store');
    Route::get('/inventory/categories/{category}/inventories/{inventory}', [\App\Http\Controllers\CategoryInventoryController::class, 'show'])->name('inventory.categories.show');
    Route::put('/inventory/categories/{category}/inventories/{inventory}', [\App\Http\Controllers\CategoryInventoryController::class, 'update'])->name('inventory.categories.update');
    Route::post('/inventory/categories/{category}/inventories/{inventory}/add-purchase', [\App\Http\Controllers\CategoryInventoryController::class, 'addPurchase'])->name('inventory.categories.add-purchase');

    // Ventas de productos
    Route::get('/inventory/sales', [\App\Http\Controllers\InventorySalesController::class, 'index'])->name('inventory.sales.index');
    Route::post('/inventory/sales', [\App\Http\Controllers\InventorySalesController::class, 'store'])->name('inventory.sales.store');
    Route::get('/inventory/sales/inventories', [\App\Http\Controllers\InventorySalesController::class, 'getInventories'])->name('inventory.sales.inventories');

    // Inventario de anillos (módulo Inventario) - requiere rings_inventory_enabled
    Route::middleware('rings.enabled')->group(function () {
        Route::get('/inventory/ring-inventories', [RingInventoryController::class, 'index'])->name('ring-inventories.index');
        Route::get('/inventory/ring-inventories/create', [RingInventoryController::class, 'create'])->name('ring-inventories.create');
        Route::post('/inventory/ring-inventories', [RingInventoryController::class, 'store'])->name('ring-inventories.store');
        Route::get('/inventory/ring-inventories/store/{store}/{year}', [RingInventoryController::class, 'storeMonths'])->name('ring-inventories.store-months');
        Route::get('/inventory/ring-inventories/store/{store}/{year}/{month}', [RingInventoryController::class, 'monthRecords'])->name('ring-inventories.month');
        Route::get('/inventory/ring-inventories/{ringInventory}', [RingInventoryController::class, 'show'])->name('ring-inventories.show');
        Route::get('/inventory/ring-inventories/{ringInventory}/edit', [RingInventoryController::class, 'edit'])->name('ring-inventories.edit');
        Route::put('/inventory/ring-inventories/{ringInventory}', [RingInventoryController::class, 'update'])->name('ring-inventories.update');
        Route::delete('/inventory/ring-inventories/{ringInventory}', [RingInventoryController::class, 'destroy'])->name('ring-inventories.destroy');
    });
});

Route::prefix('mi')->group(function () {
    Route::get('/sw.js', [\App\Http\Controllers\Portal\PortalAssetController::class, 'sw'])->name('portal.asset.sw');
    Route::get('/manifest.webmanifest', [\App\Http\Controllers\Portal\PortalAssetController::class, 'manifest'])->name('portal.asset.manifest');
    Route::get('/offline.html', [\App\Http\Controllers\Portal\PortalAssetController::class, 'offline'])->name('portal.asset.offline');
    Route::get('/css/portal.css', [\App\Http\Controllers\Portal\PortalAssetController::class, 'css'])->name('portal.asset.css');
    Route::get('/icons/icon-192.svg', [\App\Http\Controllers\Portal\PortalAssetController::class, 'icon192'])->name('portal.asset.icon192');
    Route::get('/icons/icon-512.svg', [\App\Http\Controllers\Portal\PortalAssetController::class, 'icon512'])->name('portal.asset.icon512');
    Route::get('/icons/icon-192.png', [\App\Http\Controllers\Portal\PortalAssetController::class, 'icon192Png'])->name('portal.asset.icon192.png');
    Route::get('/icons/icon-512.png', [\App\Http\Controllers\Portal\PortalAssetController::class, 'icon512Png'])->name('portal.asset.icon512.png');
    Route::get('/icons/icon-maskable-512.png', [\App\Http\Controllers\Portal\PortalAssetController::class, 'iconMaskable512'])->name('portal.asset.icon.maskable');
    Route::get('/icons/favicon-32.png', [\App\Http\Controllers\Portal\PortalAssetController::class, 'favicon32'])->name('portal.asset.favicon');
    Route::get('/icons/apple-touch-icon.png', [\App\Http\Controllers\Portal\PortalAssetController::class, 'appleTouch'])->name('portal.asset.apple.icons');
    Route::get('/apple-touch-icon.png', [\App\Http\Controllers\Portal\PortalAssetController::class, 'appleTouch'])->name('portal.asset.apple');
});

Route::prefix('mi')->middleware('portal.nocache')->group(function () {
    Route::middleware('throttle:10,1')->group(function () {
        Route::get('/login', [\App\Http\Controllers\Portal\PortalSessionController::class, 'create'])->name('portal.login');
        Route::post('/login', [\App\Http\Controllers\Portal\PortalSessionController::class, 'store'])->name('portal.login.store');
        Route::get('/recuperar', [\App\Http\Controllers\Portal\PortalAccountController::class, 'recoveryForm'])->name('portal.recovery.create');
        Route::post('/recuperar', [\App\Http\Controllers\Portal\PortalAccountController::class, 'sendRecovery'])->name('portal.recovery.store');
        Route::get('/invitacion/{token}', [\App\Http\Controllers\Portal\PortalAccountController::class, 'showInvitation'])
            ->middleware('signed')
            ->where('token', '[a-f0-9]{64}')
            ->name('portal.invitation.show');
        Route::post('/invitacion/{token}', [\App\Http\Controllers\Portal\PortalAccountController::class, 'acceptInvitation'])
            ->middleware('signed')
            ->where('token', '[a-f0-9]{64}')
            ->name('portal.invitation.store');
        Route::get('/recuperar/{token}', [\App\Http\Controllers\Portal\PortalAccountController::class, 'showRecovery'])
            ->middleware('signed')
            ->where('token', '[a-f0-9]{64}')
            ->name('portal.recovery.show');
        Route::post('/recuperar/{token}', [\App\Http\Controllers\Portal\PortalAccountController::class, 'acceptRecovery'])
            ->middleware('signed')
            ->where('token', '[a-f0-9]{64}')
            ->name('portal.recovery.update');
    });

    Route::middleware(['auth', 'active.user'])->group(function () {
        Route::get('/empresa', [\App\Http\Controllers\Portal\PortalCompanyController::class, 'create'])->name('portal.company');
        Route::post('/empresa', [\App\Http\Controllers\Portal\PortalCompanyController::class, 'store'])->name('portal.company.store');
    });

    Route::middleware(['auth', 'active.user', 'portal.employee', 'portal.password'])->group(function () {
        Route::get('/', [\App\Http\Controllers\Portal\PortalHomeController::class, 'home'])->name('portal.home');
        Route::get('/horarios', [\App\Http\Controllers\Portal\PortalHomeController::class, 'horarios'])->name('portal.horarios');
        Route::get('/horas', [\App\Http\Controllers\Portal\PortalHomeController::class, 'horas'])->name('portal.horas');
        Route::get('/horas/{workday}', [\App\Http\Controllers\Portal\PortalHomeController::class, 'jornada'])
            ->whereNumber('workday')
            ->name('portal.horas.show');
        Route::get('/perfil', [\App\Http\Controllers\Portal\PortalHomeController::class, 'perfil'])->name('portal.perfil');
        Route::get('/perfil/personal', [\App\Http\Controllers\Portal\PortalHomeController::class, 'perfilPersonal'])->name('portal.perfil.personal');
        Route::get('/perfil/laboral', [\App\Http\Controllers\Portal\PortalHomeController::class, 'perfilLaboral'])->name('portal.perfil.laboral');
        Route::get('/perfil/banco', [\App\Http\Controllers\Portal\PortalHomeController::class, 'perfilBanco'])->name('portal.perfil.banco');
        Route::get('/perfil/banco/iban', [\App\Http\Controllers\Portal\PortalHomeController::class, 'perfilIban'])->name('portal.perfil.iban');
        Route::get('/perfil/documentos', [\App\Http\Controllers\Portal\PortalDocumentController::class, 'index'])->name('portal.perfil.documentos');
        Route::get('/perfil/nominas/{payroll}', [\App\Http\Controllers\Portal\PortalDocumentController::class, 'showPayroll'])
            ->whereNumber('payroll')
            ->name('portal.perfil.nominas.ver');
        Route::get('/perfil/nominas/{payroll}/descargar', [\App\Http\Controllers\Portal\PortalDocumentController::class, 'downloadPayroll'])
            ->whereNumber('payroll')
            ->name('portal.perfil.nominas.descargar');
        Route::get('/perfil/documentos/{document}', [\App\Http\Controllers\Portal\PortalDocumentController::class, 'showDocument'])
            ->whereNumber('document')
            ->name('portal.perfil.documentos.ver');
        Route::get('/perfil/documentos/{document}/descargar', [\App\Http\Controllers\Portal\PortalDocumentController::class, 'downloadDocument'])
            ->whereNumber('document')
            ->name('portal.perfil.documentos.descargar');
        Route::get('/perfil/uniforme', [\App\Http\Controllers\Portal\PortalHomeController::class, 'perfilUniforme'])->name('portal.perfil.uniforme');
        Route::get('/perfil/seguridad', [\App\Http\Controllers\Portal\PortalHomeController::class, 'perfilSeguridad'])->name('portal.perfil.seguridad');
        Route::post('/pin/mostrar', [\App\Http\Controllers\Portal\PortalPinController::class, 'reveal'])->name('portal.pin.reveal');
        Route::post('/pin/regenerar', [\App\Http\Controllers\Portal\PortalPinController::class, 'regenerate'])->name('portal.pin.regenerate');
        Route::get('/perfil/aprobaciones', [\App\Http\Controllers\Portal\PortalApprovalController::class, 'index'])->name('portal.approvals.index');
        Route::get('/perfil/aprobaciones/{change}', [\App\Http\Controllers\Portal\PortalApprovalController::class, 'show'])
            ->whereNumber('change')
            ->name('portal.approvals.show');
        Route::post('/perfil/aprobaciones/{change}/aprobar', [\App\Http\Controllers\Portal\PortalApprovalController::class, 'approve'])
            ->whereNumber('change')
            ->name('portal.approvals.approve');
        Route::post('/perfil/aprobaciones/{change}/rechazar', [\App\Http\Controllers\Portal\PortalApprovalController::class, 'reject'])
            ->whereNumber('change')
            ->name('portal.approvals.reject');
        Route::post('/perfil/aprobaciones/{change}/valores', [\App\Http\Controllers\Portal\PortalApprovalController::class, 'reveal'])
            ->whereNumber('change')
            ->name('portal.approvals.reveal');
        Route::get('/perfil/solicitudes', [\App\Http\Controllers\Portal\PortalChangeController::class, 'index'])->name('portal.perfil.solicitudes');
        Route::get('/perfil/solicitudes/nueva/{field}', [\App\Http\Controllers\Portal\PortalChangeController::class, 'create'])
            ->where('field', 'first_name|last_name|birth_date|dni|phone|email|address|social_security|iban|shirt_size|blazer_size|pants_size')
            ->name('portal.changes.create');
        Route::post('/perfil/solicitudes/revisar', [\App\Http\Controllers\Portal\PortalChangeController::class, 'review'])->name('portal.changes.review');
        Route::get('/perfil/solicitudes/revisar', [\App\Http\Controllers\Portal\PortalChangeController::class, 'confirm'])->name('portal.changes.confirm');
        Route::post('/perfil/solicitudes', [\App\Http\Controllers\Portal\PortalChangeController::class, 'store'])->name('portal.changes.store');
        Route::get('/perfil/solicitudes/{change}', [\App\Http\Controllers\Portal\PortalChangeController::class, 'show'])
            ->whereNumber('change')
            ->name('portal.changes.show');
        Route::post('/perfil/solicitudes/{change}/cancelar', [\App\Http\Controllers\Portal\PortalChangeController::class, 'cancel'])
            ->whereNumber('change')
            ->name('portal.changes.cancel');
        Route::get('/contrasena', [\App\Http\Controllers\Portal\PortalAccountController::class, 'editPassword'])->name('portal.password.edit');
        Route::post('/contrasena', [\App\Http\Controllers\Portal\PortalAccountController::class, 'updatePassword'])->name('portal.password.update');
        Route::post('/salir', [\App\Http\Controllers\Portal\PortalSessionController::class, 'destroy'])->name('portal.logout');
    });
});
