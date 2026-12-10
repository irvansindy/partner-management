<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SuperAdminController;
use App\Http\Controllers\PartnerController;
use App\Http\Controllers\RoleAndPermissionController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\DepartmentManagementController;
use App\Http\Controllers\DivisionManagementController;
use App\Http\Controllers\PartnerManagementController;
use App\Http\Controllers\OfficeManagementController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\ApprovalSettingController;
use App\Http\Controllers\EndUserLicenseAgreementController;
use App\Http\Controllers\TenderForVendorController;
use App\Http\Controllers\API\V1\Admin\APIWhiteListManageController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\GeocodeController;
use App\Http\Controllers\Admin\FormLinkController;
use App\Http\Controllers\Admin\ApprovalProcessController;
use App\Http\Controllers\PublicFormController;
use App\Http\Controllers\CompanyImportController;
use App\Http\Controllers\CompanyExportController;
use App\Http\Controllers\Admin\PostalCodeImportController;
use App\Http\Controllers\Admin\CompanyAttachmentController;
use App\Http\Controllers\Admin\SystemMaintenanceController;

use Illuminate\Support\Facades\DB;

Route::get('/', function () {
    return redirect()->route('login');
})->name('/');
Route::get('/refresh-csrf', function () {
    return response()->json([
        'token' => csrf_token()
    ]);
})->name('refresh-csrf');
Route::get('lang/{locale}', [LocaleController::class, 'switch'])->name('locale.switch');
Route::get('/profile', [\App\Http\Controllers\ProfileController::class, 'show'])
    ->middleware('auth')->name('profile');
Route::post('/profile/password', [\App\Http\Controllers\ProfileController::class, 'updatePassword'])
    ->middleware(['auth', 'throttle:6,1'])->name('profile.password.update');
Route::post('/profile/photo', [\App\Http\Controllers\ProfileController::class, 'updatePhoto'])
    ->middleware(['auth', 'throttle:6,1'])->name('profile.photo.update');
Route::get('/profile/photo', [\App\Http\Controllers\ProfileController::class, 'photo'])
    ->middleware('auth')->name('profile.photo');
Route::get('fetch-end-user-license-agreement-wo-auth', [EndUserLicenseAgreementController::class,'fetchEula'])->name('fetch-end-user-license-agreement-wo-auth');

Route::get('map-geocoder', [GeocodeController::class,'index'])->name('map-geocoder');
Route::post('forward-map', [GeocodeController::class,'forward'])->name('forward-map');
Route::post('reverse-map', [GeocodeController::class, 'reverse'])
    ->middleware('throttle:60,1')
    ->name('reverse-map');

// ========================================
// PUBLIC ROUTES - Form Submission
// ========================================
Route::prefix('f')->name('public.form.')->group(function () {
    Route::get('/{token}', [PublicFormController::class, 'show'])
        ->middleware('throttle:public-form-view')
        ->name('show');
    Route::post('/{token}/validate-website', [PublicFormController::class, 'validateWebsite'])
        ->middleware('throttle:10,1')
        ->name('validate-website');
    Route::post('/{token}', [PublicFormController::class, 'submit'])
        ->middleware('throttle:public-form-submit')
        ->name('submit');
});
Route::get('/form/success', [PublicFormController::class, 'success'])->name('public.form.success');
Route::get('/fetch-provinces', [PartnerController::class,'fetchProvinces'])->name('fetch-provinces');
Route::get('/fetch-regencies', [PartnerController::class,'fetchRegencies'])->name('fetch-regencies');
Route::middleware('throttle:60,1')->prefix('address-master')->name('public.form.')->group(function () {
    Route::get('provinces', [PublicFormController::class, 'provinces'])->name('provinces');
    Route::get('provinces/{province}/regencies', [PublicFormController::class, 'regencies'])->name('regencies');
    Route::get('regencies/{regency}/postal-codes', [PublicFormController::class, 'postalCodes'])->name('postal-codes');
});

Route::middleware(['auth', 'role:super-admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('observability', [\App\Http\Controllers\Admin\ObservabilityController::class, 'index'])->name('observability.index');
    Route::get('observability/data', [\App\Http\Controllers\Admin\ObservabilityController::class, 'data'])->name('observability.data');
    Route::get('postal-codes/import', [PostalCodeImportController::class, 'show'])->name('postal-codes.import.form');
    Route::post('postal-codes/import', [PostalCodeImportController::class, 'store'])->name('postal-codes.import.store');
    Route::get('postal-codes/import/errors', [PostalCodeImportController::class, 'errors'])->name('postal-codes.import.errors');
    Route::get('system-maintenance', [SystemMaintenanceController::class, 'index'])->name('system-maintenance.index');
    Route::post('system-maintenance/execute', [SystemMaintenanceController::class, 'execute'])->name('system-maintenance.execute');
});
// ========================================
// ADMIN ROUTES - Form Management
// ========================================
Route::middleware(['auth'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('company-attachments/{companyAttachment}', [CompanyAttachmentController::class, 'show'])
        ->name('company-attachments.show');
    Route::get('company-attachments/{companyAttachment}/download', [CompanyAttachmentController::class, 'download'])
        ->name('company-attachments.download');

    // Form Links Management
    Route::resource('form-links', FormLinkController::class);
    Route::post('form-links/{formLink}/toggle-status', [FormLinkController::class, 'toggleStatus'])
        ->name('form-links.toggle-status');
    Route::get('form-links/{formLink}/submissions', [FormLinkController::class, 'submissions'])
        ->name('form-links.submissions');
    Route::get('form-links/{formLink}/submissions/{companyId}', [FormLinkController::class, 'submissionDetail'])
        ->name('form-links.submission-detail');
    Route::get('form-links/{formLink}/submissions/{companyId}/export-pdf', [FormLinkController::class, 'exportSubmissionPdf'])
    ->name('form-links.submission-pdf');
    Route::get('form-links/{formLink}/submissions/{companyId}/edit', [FormLinkController::class, 'submissionEdit'])
    ->name('form-links.submission-edit');
    
    Route::put('form-links/{formLink}/submissions/{companyId}', [FormLinkController::class, 'submissionUpdate'])
    ->name('form-links.submission-update');

    // ========================================
    // IMPORT ROUTES (CompanyImportController)
    // ========================================
    Route::get('company/import', [CompanyImportController::class, 'showForm'])
        ->name('company.import.form');

    Route::post('company/import/preview', [CompanyImportController::class, 'preview'])
        ->name('company.import.preview');

    Route::post('company/import/confirm', [CompanyImportController::class, 'importConfirm'])
        ->name('company.import.confirm');

    // ========================================
    // EXPORT ROUTES (CompanyExportController)
    // ========================================
    Route::prefix('company/export')->name('company.export.')->group(function () {
        Route::get('/', [CompanyExportController::class, 'showForm'])
            ->name('form');
        Route::post('custom', [CompanyExportController::class, 'exportCustom'])
            ->name('custom');
        Route::post('custom-pdf', [CompanyExportController::class, 'exportCustomPdf'])->name('custom.pdf');
        Route::get('all', [CompanyExportController::class, 'exportAll'])
            ->name('all');
        Route::get('template', [CompanyExportController::class, 'downloadTemplate'])
            ->name('template');
    });

    // Approval Process Routes
    Route::middleware('role:super-admin|admin|super-user')->prefix('approvals')->name('approvals.')->group(function () {
        // List all approval processes
        Route::get('/', [ApprovalProcessController::class, 'index'])
            ->name('index');

        // My pending approvals (as approver)
        Route::get('/my/pending', [ApprovalProcessController::class, 'myApprovals'])
            ->name('my');

        // Show specific approval detail
        Route::get('/{approval}', [ApprovalProcessController::class, 'show'])
            ->name('show');

        // Show approval action form - PENTING: Harus di atas route show
        Route::get('/step/{step}/action', [ApprovalProcessController::class, 'showApprovalForm'])
            ->name('step.action');

        // Process approval action (approve/reject)
        Route::post('/step/{step}/process', [ApprovalProcessController::class, 'processAction'])
            ->name('step.process');

        // View company approval history
        Route::get('/company/{companyId}/history', [ApprovalProcessController::class, 'companyApprovalHistory'])
            ->name('company.history');
    });

});

Route::middleware(['auth'])->group(function () {
    Route::get('/home', [HomeController::class, 'index'])->name('home');
    Route::get('/dashboard', action: [DashboardController::class, 'index'])->name('dashboard')->middleware('role:admin|super-admin|super-user');
});

Route::middleware(['auth', 'role:super-admin'])->group(function () {
    Route::get('approval-setting', [ApprovalSettingController::class, 'index'])->name('approval-setting');
    Route::get('fetch-approval', [ApprovalSettingController::class, 'fetchApproval'])->name('fetch-approval');
    Route::get('fetch-user-approval', [ApprovalSettingController::class, 'fetchUserApproval'])->name('fetch-user-approval');
    Route::get('fetch-office-department', [ApprovalSettingController::class, 'fetchOfficeAndDepartment'])->name('fetch-office-department');
    Route::post('store-approval-master', [ApprovalSettingController::class, 'storeApprovalTemplate'])->name('store-approval-master');
    Route::post('submit-approval-detail', [ApprovalSettingController::class, 'submitApprovalDetail'])->name('submit-approval-detail');
    Route::delete('delete-approval-template', [ApprovalSettingController::class, 'deleteApprovalTemplate'])->name('delete-approval-template');
});
// Route::middleware(['auth', 'role:user|admin', 'verified'])->group(function () {
Route::middleware(['auth', 'role:user|admin'])->group(function () {
    Route::get('/user-attachment', [PartnerController::class,'viewAttachment'])->name('user-attachment');
    Route::get('/fetch-doctype', [PartnerController::class,'fetchDocTypeCategories'])->name('fetch-doctype');
    Route::get('/fetch-income-balance', [PartnerController::class,'fetchIncomeStatementBalanceSheet'])->name('fetch-income-balance');

    Route::get('/fetch-partner', [PartnerController::class,'fetchCompany'])->name('fetch-partner');
    Route::get('/detail-partner', [PartnerController::class,'detailPartner'])->name('detail-partner');
    Route::get('/fetch-partner-by-user', [PartnerController::class,'fetchCompanyPartnerById'])->name('fetch-partner-by-user');
    Route::get('/fetch-partner-contact', [PartnerController::class,'fetchContactById'])->name('fetch-partner-contact');
    Route::get('/fetch-partner-address', [PartnerController::class,'fetchAddressById'])->name('fetch-partner-address');
    Route::get('/fetch-partner-bank', [PartnerController::class,'fetchBankById'])->name('fetch-partner-bank');
    Route::get('/fetch-partner-tax', [PartnerController::class,'fetchTaxById'])->name('fetch-partner-tax');

    Route::post('/result-financial-ratio', [PartnerController::class,'resultFinancialRatio'])->name('result-financial-ratio');
    Route::post('/update-partner', [PartnerController::class,'update'])->name('update-partner');
    Route::post('store-attachment', [PartnerController::class,'storeAttachment'])->name('store-attachment');
    Route::post('update-attachment', [PartnerController::class,'updateAttachmentById'])->name('update-attachment');
});

Route::middleware(['auth', 'role:super-admin'])->group(function () {
    Route::get('/user-manage', [UserManagementController::class,'index'])->name('user-manage');
    Route::get('/fetch-user', [UserManagementController::class,'fetchUser'])->name('fetch-user');
    Route::get('/fetch-role-office-dept', [UserManagementController::class,'fetchRoleOfficeDepartment'])->name('fetch-role-office-dept');
    Route::post('/store-user', [UserManagementController::class,'storeUser'])->name('store-user');
    Route::get('/detail-user', [UserManagementController::class,'detailUser'])->name('detail-user');
    Route::post('/update-user', [UserManagementController::class,'updateUser'])->name('update-user');
    Route::post('/update-user-password', [UserManagementController::class,'updatePassword'])->name('update-user-password');
    Route::post('/delete-user', [UserManagementController::class,'deleteUser'])->name('delete-user');

    Route::get('/role-permission', [RoleAndPermissionController::class,'index'])->name('role-permission');
    Route::get('/fetch-role', [RoleAndPermissionController::class,'fetchRole'])->name('fetch-role');
    Route::get('/fetch-permission', [RoleAndPermissionController::class,'fetchPermission'])->name('fetch-permission');

    Route::post('store-role', [RoleAndPermissionController::class,'storeRole'])->name('store-role');
    Route::get('detail-role', [RoleAndPermissionController::class,'detailRole'])->name('detail-role');
    Route::post('update-role', [RoleAndPermissionController::class,'updateRole'])->name('update-role');
    Route::post('delete-role', [RoleAndPermissionController::class,'deleteRole'])->name('delete-role');

    Route::post('store-permission', [RoleAndPermissionController::class,'storePermission'])->name('store-permission');
    Route::get('detail-permission', [RoleAndPermissionController::class,'detailPermission'])->name('detail-permission');
    Route::post('update-permission', [RoleAndPermissionController::class,'updatePermission'])->name('update-permission');
    Route::post('delete-permission', [RoleAndPermissionController::class,'deletePermission'])->name('delete-permission');

    Route::get('fetch-permission-in-role', [RoleAndPermissionController::class,'fetchPermissionInRole'])->name('fetch-permission-in-role');
    Route::post('add-or-remove-permission', [RoleAndPermissionController::class,'addOrRemovePermissionToRole'])->name('add-or-remove-permission');

    Route::get('export-pdf', [PartnerManagementController::class,'exportPartnerToPdf'])->name('export-pdf');
    Route::get('export-excel', [PartnerManagementController::class,'exportPartnerToExcel'])->name('export-excel');
    Route::get('getMenusWithSubmenus', [PartnerManagementController::class,'getMenusWithSubmenus'])->name('getMenusWithSubmenus');

    Route::get('menu-setting', [MenuController::class,'index'])->name('menu-setting');
    Route::get('fetch-menu', [MenuController::class,'fetchMenu'])->name('fetch-menu');
    Route::get('fetch-menu-by-id', [MenuController::class,'fetchMenuById'])->name('fetch-menu-by-id');
    Route::get('fetch-parent-menu', [MenuController::class,'fetchParentMenu'])->name('fetch-parent-menu');
    Route::get('fetch-children-menu', [MenuController::class,'fetchChildrenMenu'])->name('fetch-children-menu');
    Route::get('/fetch-permission-view', [RoleAndPermissionController::class,'fetchPermissionView'])->name('fetch-permission-view');
    Route::post('store-menu', [MenuController::class,'storeMenu'])->name('store-menu');
    Route::post('update-menu', [MenuController::class,'updateMenu'])->name('update-menu');
    Route::post('delete-menu', [MenuController::class,'deleteMenu'])->name('delete-menu');

    Route::get('end-user-license-agreement', [EndUserLicenseAgreementController::class,'index'])->name('end-user-license-agreement');
    Route::get('fetch-end-user-license-agreement', [EndUserLicenseAgreementController::class,'fetchEula'])->name('fetch-end-user-license-agreement');
    Route::get('fetch-end-user-license-agreement-by-id', [EndUserLicenseAgreementController::class,'fetchEulaById'])->name('fetch-end-user-license-agreement-by-id');
    Route::post('submit-end-user-license-agreement', [EndUserLicenseAgreementController::class,'submitEula'])->name('submit-end-user-license-agreement');

    Route::get('tender-vendor', [TenderForVendorController::class,'index'])->name('tender-vendor');
    Route::get('fetch-tender-vendor', [TenderForVendorController::class,'fetchTenderVendor'])->name('fetch-tender-vendor');
    Route::get('fetch-tender-vendor-by-id', [TenderForVendorController::class,'fetchTenderVendorById'])->name('fetch-tender-vendor-by-id');
    Route::post('store-tender-vendor', [TenderForVendorController::class,'storeTenderVendor'])->name('store-tender-vendor');

    Route::get('department-setting', [DepartmentManagementController::class,'index'])->name('department-setting');
    Route::get('fetch-department-setting', [DepartmentManagementController::class,'fetchDepartment'])->name('fetch-department-setting');
    Route::post('submit-department-setting', [DepartmentManagementController::class,'CreateOrUpdateDepartment'])->name('submit-department-setting');

    Route::get('division-setting', [DivisionManagementController::class,'index'])->name('division-setting');
    Route::get('fetch-division', [DivisionManagementController::class,'fetchDivision'])->name('fetch-division');
    Route::post('division-setting', [DivisionManagementController::class, 'store'])->name('division.store');
    Route::put('division-setting/{division}', [DivisionManagementController::class, 'update'])->name('division.update');
    Route::delete('division-setting/{division}', [DivisionManagementController::class, 'destroy'])->name('division.destroy');

    Route::get('office-setting', [OfficeManagementController::class,'index'])->name('office-setting');
    Route::get('fetch-office-setting', [OfficeManagementController::class,'fetchOffice'])->name('fetch-office-setting');
    Route::get('fetch-office-setting-by-id', [OfficeManagementController::class,'fetchOfficeById'])->name('fetch-office-setting-by-id');
    Route::post('submit-office-setting', [OfficeManagementController::class,'CreateOrUpdateOffice'])->name('submit-office-setting');
});

Route::middleware(['auth', 'role:user|super-user|admin|super-admin'])->group(function () {
    Route::get('/create-partner', [PartnerController::class,'viewCreatePartner'])->name('create-partner');
    Route::get('fetch-data-count', [DashboardController::class, 'fetchDataCount'])->name('fetch-data-count');
    Route::get('fetch-recent-customer', [DashboardController::class, 'fetchRecentCustomer'])->name('fetch-recent-customer');
    Route::get('fetch-recent-vendor', [DashboardController::class, 'fetchRecentVendor'])->name('fetch-recent-vendor');
    Route::get('fetch-recent-approvals', [DashboardController::class, 'fetchRecentApprovals'])->name('fetch-recent-approvals');
    Route::get('fetch-map-point', [DashboardController::class, 'mapPoint'])->name('fetch-map-point');
    Route::get('fetch-regency-summary', [DashboardController::class, 'fetchDataCountByRegency'])->name('fetch-regency-summary');

    Route::get('/partner-list', [PartnerManagementController::class,'index'])->name('partner-list');
    Route::get('/fetch-partner-list', [PartnerManagementController::class,'fetchPartner'])->name('fetch-partner-list');
    Route::get('/user-attachment', [PartnerController::class,'viewAttachment'])->name('user-attachment');
    Route::get('/fetch-income-balance', [PartnerController::class,'fetchIncomeStatementBalanceSheet'])->name('fetch-income-balance');
    Route::get('/fetch-partner-detail', [PartnerManagementController::class,'detailPartner'])->name('fetch-partner-detail');
    Route::get('/fetch-vendor-for-tender', [PartnerManagementController::class,'fetchVendorForTender'])->name('fetch-vendor-for-tender');
    Route::post('/submit-partner', [PartnerController::class,'store'])->name('submit-partner')->middleware('public_form');
    Route::post('approval-partner', [PartnerManagementController::class,'approvalPartner'])->name('approval-partner');
});


// Endpoint admin untuk whitelist IP
Route::middleware(['auth', 'role:super-admin'])->group(function () {
    Route::get('ip-whitelist', [APIWhiteListManageController::class, 'index'])->name('ip-whitelist');
    Route::get('ip-whitelist.fetch', [APIWhiteListManageController::class, 'fetch'])->name('ip-whitelist.fetch');
    Route::get('ip-whitelist.fetch-by-id', [APIWhiteListManageController::class, 'fetchById'])->name('ip-whitelist.fetch-by-id');
    Route::post('ip-whitelist.submit', [APIWhiteListManageController::class, 'createOrUpdate'])->name('ip-whitelist.submit');
    Route::post('ip-whitelist.delete', [APIWhiteListManageController::class, 'delete'])->name('ip-whitelist.delete');
    Route::get('/system/clear-optimize', [SuperAdminController::class, 'clearOptimize'])->name('system.clear-optimize');
});

// Auth::routes();

Auth::routes([
    'login'=> 'true',
    'register' => false,
    'confirm' => false,
    'reset' => false,
    'verify' => true,
]);

Route::middleware(['auth', 'can:vendor-evaluation-template.manage'])
    ->prefix('admin/vendor-evaluation/templates')->name('rubrics.')
    ->controller(\App\Http\Controllers\Admin\VendorRubricController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'create')->name('create');
        Route::get('/{rubric}', 'edit')->name('edit');
        Route::post('/{rubric}/preview', 'preview')->name('preview');
        Route::post('/{rubric}', 'change')->name('change');
    });

Route::middleware('auth')->controller(\App\Http\Controllers\Admin\VendorEvaluationController::class)->group(function () {
    Route::get('approval-setting/vendor-evaluations', 'settings')->middleware('role:super-admin')->name('evaluations.settings');
    Route::post('approval-setting/vendor-evaluations', 'configure')->middleware('role:super-admin')->name('evaluations.configure');
    Route::get('admin/vendor-evaluations', 'index')->middleware('can:vendor-evaluation.view')->name('evaluations.index');
    Route::post('admin/vendor-evaluations', 'store')->middleware('can:vendor-evaluation.create')->name('evaluations.store');
    Route::put('admin/vendor-evaluations/{id}', 'update')->whereNumber('id')->middleware('can:vendor-evaluation.create')->name('evaluations.update');
    Route::get('admin/vendor-evaluations/{id}', 'show')->whereNumber('id')->name('evaluations.show');
    Route::post('admin/vendor-evaluations/{id}/decision', 'decide')->whereNumber('id')->name('evaluations.decide');
});

Route::middleware(['auth', 'can:vendor-evaluation.view'])->group(function () {
    Route::get('admin/vendor-evaluation-reports', [\App\Http\Controllers\Admin\VendorEvaluationReportController::class, 'index'])->name('evaluations.reports');
    Route::get('admin/vendor-evaluation-reports/{id}', [\App\Http\Controllers\Admin\VendorEvaluationReportController::class, 'show'])->whereNumber('id')->name('evaluations.report');
});
