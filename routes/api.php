<?php

use App\Http\Controllers\Api\AccountBalanceController;
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AccountPlanController;
use App\Http\Controllers\Api\CompanySettingController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\JournalEntryController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\ReportMappingController;
use App\Http\Controllers\Api\ReportsController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegistrationController;
use Illuminate\Support\Facades\Route;

// ===== PUBLIC AUTHENTICATION ROUTES =====
Route::post('/register', [RegistrationController::class, 'register'])->middleware('throttle:5,1')->name('api.register');
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:5,1')->name('api.login');
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth:api')->name('api.logout');
Route::get('/user', [LoginController::class, 'user'])->middleware('auth:api')->name('api.user');
Route::get('/config', [\App\Http\Controllers\PublicConfigController::class, 'index']);

Route::middleware(['api', 'auth:api', \App\Http\Middleware\SetTenantFromUser::class])->group(function () {
    // ===== UNPROTECTED ROUTES (accessible during onboarding) =====

    // Note: auth:sanctum supports BOTH session auth (web) AND token auth (API)
    // This allows the frontend to call these routes during onboarding (session)
    // and also via API tokens after login

    // Onboarding Status
    Route::get('/onboarding/status', [OnboardingController::class, 'status']);
    Route::post('/onboarding/complete', [OnboardingController::class, 'complete']);

    // Support Mail Route (rate-limited gegen Spam: 5 Anfragen pro Stunde je User/IP)
    Route::post('/support/send', [\App\Http\Controllers\Api\SupportMailController::class, 'send'])
        ->middleware('throttle:5,60');

    // Company Settings (needed for onboarding)
    Route::get('/settings', [CompanySettingController::class, 'show']);
    Route::post('/settings', [CompanySettingController::class, 'update']);

    // Account Plan Management
    Route::post('/account-plan/generate', [AccountPlanController::class, 'generate']);
    Route::post('/account-plan/extend', [AccountPlanController::class, 'extend']);
    Route::get('/account-plan/status', [AccountPlanController::class, 'status']);
    Route::get('/account-plan/missing', [AccountPlanController::class, 'missing']);

    // ===== PROTECTED ROUTES (require completed onboarding) =====
    Route::middleware(['onboarding.complete'])->group(function () {
        // Dashboard
        Route::get('/dashboard/summary', [DashboardController::class, 'summary']);
        Route::get('/dashboard/chart', [DashboardController::class, 'chart']);
        Route::get('/dashboard/recent-bookings', [DashboardController::class, 'recentBookings']);
        Route::get('/dashboard/open-invoices', [DashboardController::class, 'openInvoices']);

        // Accounts
        Route::get('/accounts', [AccountController::class, 'index']);
        Route::post('/accounts', [AccountController::class, 'store']);

        // Account Balances
        Route::get('/accounts/balances', [AccountBalanceController::class, 'index']);
        Route::get('/accounts/{account}/balance', [AccountBalanceController::class, 'show']);
        Route::get('/accounts/{id}', [AccountController::class, 'show'])->whereNumber('id');

        // Contacts
        Route::apiResource('contacts', ContactController::class);

        // Reports Routes
        Route::prefix('reports')->middleware('role:owner|buchhalter,api')->group(function () {
            Route::get('/quality', [ReportsController::class, 'quality']);
            Route::get('/ustva/transfer-sheet', [ReportsController::class, 'transferSheet']);
            Route::get('/euer/transfer-sheet', [ReportsController::class, 'euerTransferSheet']);
            Route::get('/{type}/export', [ReportsController::class, 'export'])
                ->whereIn('type', ['trial-balance', 'profit-loss', 'balance-sheet', 'bwa', 'ustva', 'euer', 'journal', 'journal-export', 'account-movements', 'vat', 'tax-report']);
            Route::get('/{type}', [ReportsController::class, 'show'])
                ->whereIn('type', ['trial-balance', 'profit-loss', 'balance-sheet', 'bwa', 'ustva', 'euer', 'journal', 'journal-export', 'account-movements', 'vat', 'tax-report']);

            // Bestehende Pfade bleiben wegen Frontend-Kompatibilität über {type} erhalten.
            Route::get('/open-items', \App\Http\Controllers\Api\OpenItemsReportController::class)
                ->middleware('role:owner|manager|buchhalter,api');
            // SPEC-08 (Teil A)
            Route::get('/cost-centers', [ReportsController::class, 'costCenters']);
            Route::get('/projects/{project}/profitability', [ReportsController::class, 'projectProfitability']);

            // SPEC-11A-R TEIL 5: Report Exports (XLSX & Queue)
            Route::get('/exports', [ReportsController::class, 'exportsIndex']);
            Route::post('/{type}/exports', [ReportsController::class, 'createExport'])
                ->whereIn('type', ['trial-balance', 'profit-loss', 'balance-sheet', 'bwa', 'ustva', 'euer', 'journal', 'journal-export', 'account-movements', 'vat', 'tax-report']);
            Route::get('/exports/{export}', [ReportsController::class, 'showExport']);
            Route::get('/exports/{export}/download', [ReportsController::class, 'downloadExport']);
            Route::delete('/exports/{export}', [ReportsController::class, 'deleteExport']);
        });

        Route::get('/report-mappings/accounts', [ReportMappingController::class, 'mappableAccounts'])
            ->middleware('role:owner,api');
        Route::get('/report-mappings/bwa', [ReportMappingController::class, 'index'])
            ->middleware('role:owner|buchhalter,api');
        Route::put('/report-mappings/bwa', [ReportMappingController::class, 'update'])
            ->middleware('role:owner,api');
        Route::get('/report-mappings/ustva', [ReportMappingController::class, 'ustvaIndex'])
            ->middleware('role:owner,api');
        Route::put('/report-mappings/ustva', [ReportMappingController::class, 'ustvaUpdate'])
            ->middleware('role:owner,api');
        Route::get('/report-mappings/euer', [ReportMappingController::class, 'euerIndex'])
            ->middleware('role:owner,api');
        Route::put('/report-mappings/euer', [ReportMappingController::class, 'euerUpdate'])
            ->middleware('role:owner,api');

        // Projekte, Kostenstellen & Kostenträger (SPEC-08, Teil A)
        // index/show offen für alle angemeldeten Rollen (u.a. für die
        // Projekt-Auswahl beim Erfassen von Belegen/Rechnungen); Schreib-Routen
        // (store/update/destroy) auf owner|manager|buchhalter beschränkt -
        // analog zum bestehenden Muster bei /bookings/lock-period und
        // /audit-logs oben.
        Route::get('/cost-centers/{costCenter}/summary', [\App\Http\Controllers\Api\CostCenterController::class, 'summary']);
        Route::get('/cost-centers/{costCenter}/cost-report', [\App\Http\Controllers\Api\CostCenterController::class, 'costReport']);
        Route::apiResource('cost-centers', \App\Http\Controllers\Api\CostCenterController::class)->only(['index', 'show']);
        Route::apiResource('cost-centers', \App\Http\Controllers\Api\CostCenterController::class)
            ->only(['store', 'update', 'destroy'])
            ->middleware('role:owner|manager|buchhalter,api');

        Route::apiResource('cost-objects', \App\Http\Controllers\Api\CostObjectController::class)->only(['index', 'show']);
        Route::apiResource('cost-objects', \App\Http\Controllers\Api\CostObjectController::class)
            ->only(['store', 'update', 'destroy'])
            ->middleware('role:owner|manager|buchhalter,api');

        Route::apiResource('projects', \App\Http\Controllers\Api\ProjectController::class)->only(['index', 'show']);
        Route::apiResource('projects', \App\Http\Controllers\Api\ProjectController::class)
            ->only(['store', 'update', 'destroy'])
            ->middleware('role:owner|manager|buchhalter,api');

        Route::get('/projects/{project}/summary', [\App\Http\Controllers\Api\ProjectController::class, 'summary']);
        Route::get('/projects/{project}/entries', [\App\Http\Controllers\Api\ProjectController::class, 'entries']);
        Route::get('/projects/{project}/cost-report', [\App\Http\Controllers\Api\ProjectController::class, 'costReport']);
        Route::get('/projects/{project}/cost-report/pdf', [\App\Http\Controllers\Api\ProjectController::class, 'costReportPdf']);
        Route::post('/projects/{project}/cost-report/send', [\App\Http\Controllers\Api\ProjectController::class, 'costReportSend'])
            ->middleware('role:owner|manager|buchhalter,api');

        // Invoices
        Route::apiResource('invoices', \App\Http\Controllers\Api\InvoiceController::class);
        Route::put('/invoices/{invoice}', [\App\Http\Controllers\Api\InvoiceController::class, 'update']);
        Route::post('/invoices/{invoice}/book', [\App\Http\Controllers\Api\InvoiceController::class, 'book']);
        Route::post('/invoices/{invoice}/send', [\App\Http\Controllers\Api\InvoiceController::class, 'send']);
        Route::post('/invoices/{invoice}/payment', [\App\Http\Controllers\Api\InvoiceController::class, 'recordPayment']);
        Route::get('/invoices/{invoice}/payments', [\App\Http\Controllers\Api\PaymentController::class, 'indexInvoice'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::post('/invoices/{invoice}/payments', [\App\Http\Controllers\Api\PaymentController::class, 'storeInvoice'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::get('/invoices/{invoice}/pdf', [\App\Http\Controllers\Api\InvoiceController::class, 'downloadPDF']);

        // Belege (Documents/Receipts)
        Route::post('/belege/ocr-upload', [\App\Http\Controllers\Api\BelegController::class, 'ocrUpload']);
        Route::apiResource('belege', \App\Http\Controllers\Api\BelegController::class)->parameters(['belege' => 'beleg']);
        Route::post('/belege/{beleg}/book', [\App\Http\Controllers\Api\BelegController::class, 'book']);
        Route::get('/belege/{beleg}/payments', [\App\Http\Controllers\Api\PaymentController::class, 'indexBeleg'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::post('/belege/{beleg}/payments', [\App\Http\Controllers\Api\PaymentController::class, 'storeBeleg'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::delete('/payments/{payment}', [\App\Http\Controllers\Api\PaymentController::class, 'destroy'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::post('/belege/{beleg}/upload', [\App\Http\Controllers\Api\BelegController::class, 'uploadFile']);
        Route::get('/belege/{beleg}/download', [\App\Http\Controllers\Api\BelegController::class, 'downloadFile']);

        // Journal Entries
        Route::get('/bookings', [JournalEntryController::class, 'index']);
        // SPEC-05 (Teil B): vor /bookings/{id} registriert, sonst würde die
        // {id}-Route "lock-status" als ID interpretieren.
        Route::get('/bookings/lock-status', [JournalEntryController::class, 'lockStatus']);
        Route::post('/bookings/lock-period', [JournalEntryController::class, 'lockPeriod'])->middleware('role:owner|buchhalter,api');
        Route::get('/bookings/{id}', [JournalEntryController::class, 'show']);
        Route::post('/bookings', [JournalEntryController::class, 'store']);
        Route::post('/bookings/{id}/lock', [JournalEntryController::class, 'lock']);
        Route::post('/bookings/{id}/reverse', [JournalEntryController::class, 'reverse']);
        Route::post('/bookings/{id}/discard', [JournalEntryController::class, 'discard'])->middleware('role:owner|buchhalter,api');
        Route::patch('/bookings/{id}/dimensions', [JournalEntryController::class, 'updateDimensions']);

        // Audit-Log (SPEC-06)
        Route::get('/audit-logs', [\App\Http\Controllers\Api\AuditLogController::class, 'index'])->middleware('role:owner|buchhalter,api');

        // Inventory Report
        Route::get('/inventory-report', [\App\Http\Controllers\Api\InventoryReportController::class, 'index']);

        // Products & Inventory
        Route::apiResource('products', \App\Http\Controllers\Api\ProductController::class);

        // Product Categories
        Route::get('/product-categories', [\App\Http\Controllers\Api\ProductCategoryController::class, 'index']);
        Route::post('/product-categories', [\App\Http\Controllers\Api\ProductCategoryController::class, 'store']);
        Route::put('/product-categories/{id}', [\App\Http\Controllers\Api\ProductCategoryController::class, 'update']);
        Route::delete('/product-categories/{id}', [\App\Http\Controllers\Api\ProductCategoryController::class, 'destroy']);

        // Bank Accounts
        Route::apiResource('bank-accounts', \App\Http\Controllers\Api\BankAccountController::class);
        Route::post('/bank-accounts/{id}/set-default', [\App\Http\Controllers\Api\BankAccountController::class, 'setDefault']);

        // Bankabgleich (SPEC-12)
        Route::post('/bank-imports/preview', [\App\Http\Controllers\Api\BankImportController::class, 'preview'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::post('/bank-imports', [\App\Http\Controllers\Api\BankImportController::class, 'store'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::get('/bank-imports/{batch}/skipped', [\App\Http\Controllers\Api\BankImportController::class, 'skipped'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::get('/bank-transactions', [\App\Http\Controllers\Api\BankTransactionController::class, 'index']);
        Route::get('/bank-transactions/suggestions', [\App\Http\Controllers\Api\BankTransactionController::class, 'suggestions']);
        Route::get('/bank-transactions/{tx}', [\App\Http\Controllers\Api\BankTransactionController::class, 'show']);
        Route::patch('/bank-transactions/{tx}', [\App\Http\Controllers\Api\BankTransactionController::class, 'update'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::post('/bank-transactions/assign-suggestions', [\App\Http\Controllers\Api\BankTransactionController::class, 'assignSuggestions'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::post('/bank-transactions/{tx}/assign', [\App\Http\Controllers\Api\BankTransactionController::class, 'assign'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::post('/bank-transactions/{tx}/ignore', [\App\Http\Controllers\Api\BankTransactionController::class, 'ignore'])
            ->middleware('role:owner|manager|buchhalter,api');
        Route::post('/bank-transactions/{tx}/unassign', [\App\Http\Controllers\Api\BankTransactionController::class, 'unassign'])
            ->middleware('role:owner|manager|buchhalter,api');

        // Quotes (Angebote)
        Route::apiResource('quotes', \App\Http\Controllers\Api\QuoteController::class);
        Route::post('/quotes/{quote}/send', [\App\Http\Controllers\Api\QuoteController::class, 'send']);
        Route::post('/quotes/{quote}/accept', [\App\Http\Controllers\Api\QuoteController::class, 'accept']);
        Route::post('/quotes/{quote}/create-order', [\App\Http\Controllers\Api\QuoteController::class, 'createOrder']);
        Route::get('/quotes/{id}/download-pdf', [\App\Http\Controllers\Api\QuoteController::class, 'downloadPDF']);

        // Orders (Aufträge)
        Route::apiResource('orders', \App\Http\Controllers\Api\OrderController::class);
        Route::post('/orders/{order}/send', [\App\Http\Controllers\Api\OrderController::class, 'send']);
        Route::post('/orders/{order}/create-delivery-note', [\App\Http\Controllers\Api\OrderController::class, 'createDeliveryNote']);
        Route::post('/orders/{order}/create-invoice', [\App\Http\Controllers\Api\OrderController::class, 'createInvoice']);
        Route::get('/orders/{id}/download-pdf', [\App\Http\Controllers\Api\OrderController::class, 'downloadPDF']);

        // Delivery Notes (Lieferscheine)
        Route::apiResource('delivery-notes', \App\Http\Controllers\Api\DeliveryNoteController::class);
        Route::post('/delivery-notes/{deliveryNote}/create-invoice', [\App\Http\Controllers\Api\DeliveryNoteController::class, 'createInvoice']);

        // Role & User Management
        Route::get('/roles', [\App\Http\Controllers\Api\RoleController::class, 'index']);
        Route::apiResource('users', \App\Http\Controllers\Api\UserController::class);
        Route::apiResource('bug-reports', \App\Http\Controllers\Api\BugReportController::class)->only(['index', 'store']);

        // Backup & Restore
        Route::prefix('backup')->group(function () {
            // Export
            Route::post('/export', [\App\Http\Controllers\Api\BackupController::class, 'startExport']);

            // Jobs
            Route::get('/jobs', [\App\Http\Controllers\Api\BackupController::class, 'listJobs']);
            Route::get('/jobs/{id}', [\App\Http\Controllers\Api\BackupController::class, 'getJob']);
            Route::get('/jobs/{id}/download-url', [\App\Http\Controllers\Api\BackupController::class, 'getDownloadUrl']);
            Route::delete('/jobs/{id}', [\App\Http\Controllers\Api\BackupController::class, 'deleteBackup']);
            Route::post('/jobs/{id}/cancel', [\App\Http\Controllers\Api\BackupController::class, 'cancelJob']);

            // Import
            Route::post('/import/upload', [\App\Http\Controllers\Api\BackupController::class, 'uploadImport']);
            Route::post('/import/{id}/validate', [\App\Http\Controllers\Api\BackupController::class, 'validateImport']);
            Route::post('/import/{id}/start', [\App\Http\Controllers\Api\BackupController::class, 'startImport']);
        });
    });
});

// Public backup download (uses signed token, no auth required)
Route::get('/backup/download/{id}', [\App\Http\Controllers\Api\BackupController::class, 'downloadBackupSigned']);

// Admin Routes - Outside tenant middleware (global access)
Route::middleware(['auth:api', 'role:admin,api'])->prefix('admin')->group(function () {
    Route::get('/stats', [\App\Http\Controllers\Api\AdminController::class, 'stats']);
    Route::get('/tenants', [\App\Http\Controllers\Api\AdminController::class, 'tenants']);
    Route::get('/users', [\App\Http\Controllers\Api\AdminController::class, 'users']);
    Route::get('/bug-reports', [\App\Http\Controllers\Api\AdminController::class, 'bugReports']);
    Route::patch('/bug-reports/{id}', [\App\Http\Controllers\Api\AdminController::class, 'updateBugReport']);

    // Serial Numbers
    Route::get('/serial-numbers', [\App\Http\Controllers\Api\Admin\SerialNumberController::class, 'index']);
    Route::post('/serial-numbers', [\App\Http\Controllers\Api\Admin\SerialNumberController::class, 'store']);
    Route::delete('/serial-numbers/{id}', [\App\Http\Controllers\Api\Admin\SerialNumberController::class, 'destroy']);

    // User Blocking
    Route::post('/users/{id}/block', [\App\Http\Controllers\Api\AdminController::class, 'blockUser']);
    Route::post('/users/{id}/unblock', [\App\Http\Controllers\Api\AdminController::class, 'unblockUser']);
});
