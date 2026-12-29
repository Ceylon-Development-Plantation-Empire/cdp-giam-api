<?php

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BulkImportController;
use App\Http\Controllers\Api\DataExportController;
use App\Http\Controllers\Api\DatabaseManagementController;
use App\Http\Controllers\Api\DraftController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\GiamRbacController;
use App\Http\Controllers\Api\Integrations\ProjectIdentityController;
use App\Http\Controllers\Api\Integrations\ProjectResourceController;
use App\Http\Controllers\Api\OrganizationMasterDataController;
use App\Http\Controllers\Api\PasswordResetAssistanceAdminController;
use App\Http\Controllers\Api\PendingCredentialController;
use App\Http\Controllers\Api\ProjectAccessRequestController;
use App\Http\Controllers\Api\ProjectApiKeyAdminController;
use App\Http\Controllers\Api\ProjectCatalogController;
use App\Http\Controllers\Api\ProjectConnectorController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectIntegrationController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SyncJobController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserProjectAccessController;
use App\Http\Middleware\AuthenticateGiamSessionOrBearer;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Version 1 API Routes
|--------------------------------------------------------------------------
|
| Canonical RESTful API v1 endpoints for GIAM (Global Identity & Access
| Management). Mirrors the architecture and routing structure of CDP Connect.
|
*/

Route::prefix('v1')->group(function () {
    // Health Check endpoint
    Route::get('/health-check', function () {
        return response()->json([
            'status' => 'healthy',
            'service' => 'GIAM API v1',
            'timestamp' => now()->toIso8601String(),
        ]);
    });

    // Public Authentication & Password Reset endpoints
    Route::prefix('auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth')->name('login');
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password-reset');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password-reset');
        Route::post('/password-reset-assistance', [AuthController::class, 'requestAssistance'])->middleware('throttle:password-reset');
    });

    // Authenticated & Verified GIAM session or Bearer token endpoints
    Route::middleware([AuthenticateGiamSessionOrBearer::class, 'giam.can_login', 'throttle:api'])->group(function () {
        // Auth session (accessible even when must_change_password is true)
        Route::prefix('auth')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:password-reset');
        });

        // All other authenticated routes require password change to be completed first
        Route::middleware(['giam.password_changed'])->group(function () {
            Route::get('/auth/my-projects', [AuthController::class, 'myProjects']);

        // Password Reset Assistance Administration
        Route::prefix('admin/password-reset-requests')->group(function () {
            Route::get('/', [PasswordResetAssistanceAdminController::class, 'index'])->middleware('giam.permission:USER_VIEW');
            Route::post('/{id}/approve', [PasswordResetAssistanceAdminController::class, 'approve'])->middleware(['giam.permission:USER_PASSWORD_RESET', 'throttle:sensitive-writes']);
            Route::post('/{id}/reject', [PasswordResetAssistanceAdminController::class, 'reject'])->middleware(['giam.permission:USER_UPDATE', 'throttle:sensitive-writes']);
        });

        // Employees Management
        Route::prefix('employees')->group(function () {
            Route::get('/template', [BulkImportController::class, 'downloadTemplate'])->defaults('entity', 'employees')->middleware('giam.permission:EMPLOYEE_CREATE');
            Route::post('/bulk-import', [BulkImportController::class, 'import'])->defaults('entity', 'employees')->middleware(['giam.permission:EMPLOYEE_CREATE', 'throttle:sensitive-writes']);
            Route::get('/', [EmployeeController::class, 'index'])->middleware('giam.permission:EMPLOYEE_VIEW,USER_VIEW');
            Route::post('/', [EmployeeController::class, 'store'])->middleware(['giam.permission:EMPLOYEE_CREATE,USER_CREATE', 'throttle:sensitive-writes']);
            Route::get('/{id}', [EmployeeController::class, 'show'])->middleware('giam.permission:EMPLOYEE_VIEW,USER_VIEW');
            Route::put('/{id}', [EmployeeController::class, 'update'])->middleware(['giam.permission:EMPLOYEE_UPDATE,USER_UPDATE', 'throttle:sensitive-writes']);
            Route::delete('/{id}', [EmployeeController::class, 'destroy'])->middleware(['giam.permission:USER_DEACTIVATE', 'throttle:sensitive-writes']);
        });

        // Users Management & Drafts
        Route::prefix('users')->group(function () {
            Route::get('/template', [BulkImportController::class, 'downloadTemplate'])->defaults('entity', 'users')->middleware('giam.permission:USER_CREATE');
            Route::post('/bulk-import', [BulkImportController::class, 'import'])->defaults('entity', 'users')->middleware(['giam.permission:USER_CREATE', 'throttle:sensitive-writes']);

            // First credentials for bulk-imported accounts: sent only when an admin explicitly asks
            Route::get('/pending-credentials', [PendingCredentialController::class, 'summary'])->middleware('giam.permission:USER_UPDATE');
            Route::post('/pending-credentials/send', [PendingCredentialController::class, 'send'])->middleware(['giam.permission:USER_UPDATE', 'throttle:sensitive-writes']);

            // Multi-step drafts
            Route::post('/drafts', [DraftController::class, 'store'])->middleware(['giam.permission:USER_CREATE', 'throttle:sensitive-writes']);
            Route::get('/drafts/{token}', [DraftController::class, 'show'])->middleware('giam.permission:USER_CREATE');
            Route::delete('/drafts/{token}', [DraftController::class, 'destroy'])->middleware('giam.permission:USER_CREATE');

            // Users CRUD
            Route::get('/', [UserController::class, 'index'])->middleware('giam.permission:USER_VIEW');
            Route::post('/', [UserController::class, 'store'])->middleware(['giam.permission:USER_CREATE', 'throttle:sensitive-writes']);
            Route::get('/{id}', [UserController::class, 'show'])->middleware('giam.permission:USER_VIEW');
            Route::put('/{id}', [UserController::class, 'update'])->middleware(['giam.permission:USER_UPDATE', 'throttle:sensitive-writes']);
            Route::patch('/{id}/status', [UserController::class, 'updateStatus'])->middleware(['giam.permission:USER_DEACTIVATE', 'throttle:sensitive-writes']);
            Route::post('/{id}/resend-credentials', [UserController::class, 'resendCredentials'])->middleware(['giam.permission:USER_UPDATE', 'throttle:sensitive-writes']);
            Route::post('/{id}/reset-password', [UserController::class, 'resetPassword'])->middleware(['giam.permission:USER_PASSWORD_RESET', 'throttle:admin-password-reset']);
            Route::patch('/{id}/username', [UserController::class, 'updateUsername'])->middleware(['giam.permission:USER_USERNAME_UPDATE', 'throttle:sensitive-writes']);
            Route::delete('/{id}', [UserController::class, 'destroy'])->middleware(['giam.permission:USER_DEACTIVATE', 'throttle:sensitive-writes']);
            Route::post('/{id}/restore', [UserController::class, 'restore'])->middleware(['giam.permission:USER_DEACTIVATE', 'throttle:sensitive-writes']);

            // Multi-Project Access Assignment, Inspection, Update & Revocation
            Route::get('/{userId}/project-access', [UserProjectAccessController::class, 'index'])->middleware('giam.permission:ACCESS_VIEW');
            Route::post('/{userId}/project-access', [UserProjectAccessController::class, 'store'])->middleware(['giam.permission:ACCESS_ASSIGN', 'throttle:sensitive-writes']);
            Route::get('/{userId}/project-access/{projectId}', [UserProjectAccessController::class, 'show'])->middleware('giam.permission:ACCESS_VIEW');
            Route::match(['put', 'patch'], '/{userId}/project-access/{projectId}', [UserProjectAccessController::class, 'update'])->middleware(['giam.permission:ACCESS_ASSIGN', 'throttle:sensitive-writes']);
            Route::delete('/{userId}/project-access/{projectId}', [UserProjectAccessController::class, 'destroy'])->middleware(['giam.permission:ACCESS_REVOKE', 'throttle:sensitive-writes']);
        });

        // HR Project Access Requests (Workflow 2)
        Route::prefix('project-access-requests')->group(function () {
            Route::get('/counts', [ProjectAccessRequestController::class, 'counts'])->middleware('giam.permission:ACCESS_VIEW');
            Route::get('/', [ProjectAccessRequestController::class, 'index'])->middleware('giam.permission:ACCESS_VIEW');
            Route::get('/{id}', [ProjectAccessRequestController::class, 'show'])->middleware('giam.permission:ACCESS_VIEW');
            Route::post('/{id}/resolve', [ProjectAccessRequestController::class, 'resolve'])->middleware(['giam.permission:ACCESS_ASSIGN', 'throttle:sensitive-writes']);
            Route::post('/{id}/reject', [ProjectAccessRequestController::class, 'reject'])->middleware(['giam.permission:ACCESS_ASSIGN', 'throttle:sensitive-writes']);
        });

        // Projects Registry & Integrations (Read, Status & Health/Sync Operations)
        Route::prefix('projects')->group(function () {
            Route::get('/', [ProjectController::class, 'index'])->middleware('giam.permission:PROJECT_VIEW');
            // Names only (id, code, name) of active projects, for pick lists such as the onboarding project request
            Route::get('/options', [ProjectController::class, 'options'])->middleware('giam.permission:PROJECT_VIEW,EMPLOYEE_CREATE,ACCESS_ASSIGN');
            Route::post('/', [ProjectController::class, 'store'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::get('/{id}', [ProjectController::class, 'show'])->middleware('giam.permission:PROJECT_VIEW');
            Route::put('/{id}', [ProjectController::class, 'update'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::delete('/{id}', [ProjectController::class, 'destroy'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);

            // Project Integration Settings & Health Check
            Route::get('/{id}/integration', [ProjectIntegrationController::class, 'show'])->middleware('giam.permission:PROJECT_MANAGE');
            Route::put('/{id}/integration', [ProjectIntegrationController::class, 'update'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::post('/{id}/health-check', [ProjectIntegrationController::class, 'healthCheck'])->middleware('giam.permission:PROJECT_MANAGE');
            Route::post('/{id}/integration/verify', [ProjectIntegrationController::class, 'verify'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::post('/{id}/integration/credentials/provision', [ProjectIntegrationController::class, 'provisionCredentials'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::post('/{id}/integration/credentials/rotate', [ProjectIntegrationController::class, 'rotateCredentials'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::post('/{id}/integration/credentials/revoke', [ProjectIntegrationController::class, 'revokeCredentials'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::post('/{id}/integration/credentials/revoke-previous', [ProjectIntegrationController::class, 'revokePreviousSecret'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::post('/{id}/integration/activate', [ProjectIntegrationController::class, 'activate'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::post('/{id}/integration/deactivate', [ProjectIntegrationController::class, 'deactivate'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);

            // RBAC Catalog Discovery & Display
            Route::get('/{id}/catalog', [ProjectCatalogController::class, 'show'])->middleware('giam.permission:PROJECT_VIEW,EMPLOYEE_CREATE,ACCESS_ASSIGN');
            Route::post('/{id}/sync-catalog', [ProjectCatalogController::class, 'sync'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:catalog-sync']);

            // Project database connector (link existing project users; Super Admin sets the DB login)
            Route::get('/{id}/connector', [ProjectConnectorController::class, 'show'])->middleware('giam.permission:PROJECT_CONNECTOR_MANAGE');
            Route::put('/{id}/connector', [ProjectConnectorController::class, 'update'])->middleware(['giam.permission:PROJECT_CONNECTOR_MANAGE', 'throttle:sensitive-writes']);
            Route::post('/{id}/connector/test', [ProjectConnectorController::class, 'test'])->middleware(['giam.permission:PROJECT_CONNECTOR_MANAGE', 'throttle:sensitive-writes']);
            Route::get('/{id}/connector/users', [ProjectConnectorController::class, 'users'])->middleware('giam.permission:ACCESS_ASSIGN');
            Route::post('/{id}/connector/link', [ProjectConnectorController::class, 'link'])->middleware(['giam.permission:ACCESS_ASSIGN', 'throttle:sensitive-writes']);
            Route::post('/{id}/connector/unlink', [ProjectConnectorController::class, 'unlink'])->middleware(['giam.permission:ACCESS_REVOKE', 'throttle:sensitive-writes']);
            Route::post('/{id}/connector/refresh-roles', [ProjectConnectorController::class, 'refreshRoles'])->middleware(['giam.permission:ACCESS_ASSIGN', 'throttle:sensitive-writes']);

            // Project Inbound API Keys Management
            Route::get('/{id}/api-keys', [ProjectApiKeyAdminController::class, 'index'])->middleware('giam.permission:PROJECT_MANAGE');
            Route::post('/{id}/api-keys', [ProjectApiKeyAdminController::class, 'store'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
            Route::post('/{id}/api-keys/{keyId}/revoke', [ProjectApiKeyAdminController::class, 'revoke'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
        });

        // Outbox Sync Jobs & Manual Retry
        Route::prefix('sync-jobs')->group(function () {
            Route::get('/', [SyncJobController::class, 'index'])->middleware('giam.permission:PROJECT_VIEW');
            Route::get('/{id}', [SyncJobController::class, 'show'])->middleware('giam.permission:PROJECT_VIEW');
            Route::post('/{id}/retry', [SyncJobController::class, 'retry'])->middleware(['giam.permission:PROJECT_MANAGE', 'throttle:sensitive-writes']);
        });

        // Audit Trail & Security Event Logs
        Route::prefix('audit-logs')->group(function () {
            Route::get('/', [AuditLogController::class, 'index'])->middleware('giam.permission:AUDIT_VIEW');
            Route::get('/{id}', [AuditLogController::class, 'show'])->middleware('giam.permission:AUDIT_VIEW');
        });

        // Access & Compliance Reporting (CSV / PDF)
        Route::prefix('reports')->group(function () {
            Route::get('/access', [ReportController::class, 'accessReport'])->middleware('giam.permission:REPORT_VIEW');
            Route::get('/access/export/csv', [ReportController::class, 'exportAccessCsv'])->middleware('giam.permission:REPORT_EXPORT');
            Route::get('/access/export/pdf', [ReportController::class, 'exportAccessPdf'])->middleware('giam.permission:REPORT_EXPORT');
            Route::get('/audit/export/csv', [ReportController::class, 'exportAuditCsv'])->middleware(['giam.permission:REPORT_EXPORT', 'giam.permission:AUDIT_VIEW']);
            Route::get('/password-rollout', [ReportController::class, 'passwordRollout'])->middleware('giam.permission:REPORT_VIEW');
        });

        // GIAM Internal RBAC Hierarchy, Roles, Modules, Permission Groups, and Permissions
        Route::prefix('rbac')->group(function () {
            Route::get('/hierarchy', [GiamRbacController::class, 'hierarchy'])->middleware('giam.permission:GIAM_ROLE_VIEW');

            // Roles (Protected strictly by GIAM_ROLE_VIEW to prevent unauthorized HR inspection)
            // Pick list for screens that assign a GIAM role (names only, no permission lists)
            Route::get('/roles/options', [GiamRbacController::class, 'roleOptions'])->middleware('giam.permission:GIAM_ROLE_VIEW,USER_CREATE,USER_UPDATE,EMPLOYEE_CREATE,ACCESS_ASSIGN');
            Route::get('/roles', [GiamRbacController::class, 'roles'])->middleware('giam.permission:GIAM_ROLE_VIEW');
            Route::get('/roles/{id}', [GiamRbacController::class, 'showRole'])->middleware('giam.permission:GIAM_ROLE_VIEW');
            Route::post('/roles', [GiamRbacController::class, 'storeRole'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
            Route::put('/roles/{id}', [GiamRbacController::class, 'updateRole'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
            Route::delete('/roles/{id}', [GiamRbacController::class, 'destroyRole'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
            Route::put('/roles/{id}/permissions', [GiamRbacController::class, 'syncRolePermissions'])->middleware('giam.permission:GIAM_ROLE_MANAGE');

            // Modules
            Route::get('/modules', [GiamRbacController::class, 'modules'])->middleware('giam.permission:GIAM_ROLE_VIEW');
            Route::post('/modules', [GiamRbacController::class, 'storeModule'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
            Route::put('/modules/{id}', [GiamRbacController::class, 'updateModule'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
            Route::delete('/modules/{id}', [GiamRbacController::class, 'destroyModule'])->middleware('giam.permission:GIAM_ROLE_MANAGE');

            // Permission Groups
            Route::get('/permission-groups', [GiamRbacController::class, 'permissionGroups'])->middleware('giam.permission:GIAM_ROLE_VIEW');
            Route::post('/permission-groups', [GiamRbacController::class, 'storePermissionGroup'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
            Route::put('/permission-groups/{id}', [GiamRbacController::class, 'updatePermissionGroup'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
            Route::delete('/permission-groups/{id}', [GiamRbacController::class, 'destroyPermissionGroup'])->middleware('giam.permission:GIAM_ROLE_MANAGE');

            // Permissions
            Route::get('/permissions', [GiamRbacController::class, 'permissions'])->middleware('giam.permission:GIAM_ROLE_VIEW');
            Route::post('/permissions', [GiamRbacController::class, 'storePermission'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
            Route::put('/permissions/{id}', [GiamRbacController::class, 'updatePermission'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
            Route::delete('/permissions/{id}', [GiamRbacController::class, 'destroyPermission'])->middleware('giam.permission:GIAM_ROLE_MANAGE');
        });

        // Universal Bulk Ingestion Hub
        Route::prefix('bulk-import')->group(function () {
            Route::get('/templates/{entity}', [BulkImportController::class, 'downloadTemplate'])->middleware('giam.permission:USER_CREATE,EMPLOYEE_CREATE,MASTER_DATA_MANAGE');
            Route::get('/readiness', [BulkImportController::class, 'getReadiness'])->middleware('giam.permission:USER_CREATE,EMPLOYEE_CREATE,MASTER_DATA_MANAGE');
            Route::get('/jobs', [BulkImportController::class, 'listJobs'])->middleware('giam.permission:USER_CREATE,EMPLOYEE_CREATE,MASTER_DATA_MANAGE');
            Route::get('/jobs/{uuid}', [BulkImportController::class, 'getJobStatus'])->middleware('giam.permission:USER_CREATE,EMPLOYEE_CREATE,MASTER_DATA_MANAGE');
            Route::get('/jobs/{uuid}/error-report', [BulkImportController::class, 'downloadErrorReport'])->middleware('giam.permission:USER_CREATE,EMPLOYEE_CREATE,MASTER_DATA_MANAGE');
            Route::post('/{entity}', [BulkImportController::class, 'import'])->middleware(['giam.permission:USER_CREATE,EMPLOYEE_CREATE,MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
        });

        // Organization Master Data Administration
        Route::prefix('master-data')->group(function () {
            // Countries
            Route::get('/countries', [OrganizationMasterDataController::class, 'countries'])->middleware('giam.permission:USER_VIEW,EMPLOYEE_VIEW');
            Route::post('/countries', [OrganizationMasterDataController::class, 'storeCountry'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::put('/countries/{id}', [OrganizationMasterDataController::class, 'updateCountry'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::delete('/countries/{id}', [OrganizationMasterDataController::class, 'deleteCountry'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);

            // Provinces
            Route::get('/provinces', [OrganizationMasterDataController::class, 'provinces'])->middleware('giam.permission:USER_VIEW,EMPLOYEE_VIEW');
            Route::post('/provinces', [OrganizationMasterDataController::class, 'storeProvince'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::put('/provinces/{id}', [OrganizationMasterDataController::class, 'updateProvince'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::delete('/provinces/{id}', [OrganizationMasterDataController::class, 'deleteProvince'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);

            // Zones
            Route::get('/zones', [OrganizationMasterDataController::class, 'zones'])->middleware('giam.permission:USER_VIEW,EMPLOYEE_VIEW');
            Route::post('/zones', [OrganizationMasterDataController::class, 'storeZone'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::put('/zones/{id}', [OrganizationMasterDataController::class, 'updateZone'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::delete('/zones/{id}', [OrganizationMasterDataController::class, 'deleteZone'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);

            // Regions
            Route::get('/regions', [OrganizationMasterDataController::class, 'regions'])->middleware('giam.permission:USER_VIEW,EMPLOYEE_VIEW');
            Route::post('/regions', [OrganizationMasterDataController::class, 'storeRegion'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::put('/regions/{id}', [OrganizationMasterDataController::class, 'updateRegion'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::delete('/regions/{id}', [OrganizationMasterDataController::class, 'deleteRegion'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);

            // Groups
            Route::get('/groups', [OrganizationMasterDataController::class, 'groups'])->middleware('giam.permission:USER_VIEW,EMPLOYEE_VIEW');
            Route::post('/groups', [OrganizationMasterDataController::class, 'storeGroup'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::put('/groups/{id}', [OrganizationMasterDataController::class, 'updateGroup'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::delete('/groups/{id}', [OrganizationMasterDataController::class, 'deleteGroup'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);

            // Branches
            Route::get('/branches', [OrganizationMasterDataController::class, 'branches'])->middleware('giam.permission:USER_VIEW,EMPLOYEE_VIEW');
            Route::post('/branches', [OrganizationMasterDataController::class, 'storeBranch'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::put('/branches/{id}', [OrganizationMasterDataController::class, 'updateBranch'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::delete('/branches/{id}', [OrganizationMasterDataController::class, 'deleteBranch'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);

            // Departments
            Route::get('/departments', [OrganizationMasterDataController::class, 'departments'])->middleware('giam.permission:USER_VIEW,EMPLOYEE_VIEW');
            Route::post('/departments', [OrganizationMasterDataController::class, 'storeDepartment'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::put('/departments/{id}', [OrganizationMasterDataController::class, 'updateDepartment'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::delete('/departments/{id}', [OrganizationMasterDataController::class, 'deleteDepartment'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);

            // Designations
            Route::get('/designations', [OrganizationMasterDataController::class, 'designations'])->middleware('giam.permission:USER_VIEW,EMPLOYEE_VIEW');
            Route::post('/designations', [OrganizationMasterDataController::class, 'storeDesignation'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::put('/designations/{id}', [OrganizationMasterDataController::class, 'updateDesignation'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);
            Route::delete('/designations/{id}', [OrganizationMasterDataController::class, 'deleteDesignation'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);

            // Employee Hierarchy Tree & Manager Assignment
            Route::get('/hierarchy', [OrganizationMasterDataController::class, 'hierarchy'])->middleware('giam.permission:USER_VIEW,EMPLOYEE_VIEW');
            Route::put('/hierarchy/{id}/reporting-manager', [OrganizationMasterDataController::class, 'updateReportingManager'])->middleware(['giam.permission:MASTER_DATA_MANAGE', 'throttle:sensitive-writes']);

        });

        // Data Export Hub
        Route::prefix('data-export')->group(function () {
            Route::get('/tables', [DataExportController::class, 'getExportableTables'])->middleware('giam.permission:REPORT_VIEW');
            Route::get('/download', [DataExportController::class, 'exportTable'])->middleware('giam.permission:REPORT_EXPORT');
        });

        // Database Management (Snapshot Backups)
        Route::prefix('database')->group(function () {
            Route::post('/export-sql', [DatabaseManagementController::class, 'exportSnapshot'])->middleware(['giam.permission:DATABASE_BACKUP', 'throttle:sensitive-writes']);
        });
        });
    });

    // Inbound Project Resource APIs (Authenticated via X-API-KEY)
    // Project backend to GIAM: check one linked person before acting for them.
    Route::get('integrations/users/{giamUserId}', [ProjectIdentityController::class, 'show'])
        ->whereNumber('giamUserId')
        ->middleware(['project.api_key', 'throttle:project-resource-api']);

    Route::prefix('integrations/resources')->middleware(['project.api_key', 'throttle:project-resource-api'])->group(function () {
        // Employee master resources
        Route::middleware('project.resource:employees:read')->group(function () {
            Route::get('/employees', [ProjectResourceController::class, 'employees']);
            Route::get('/employees/{employeeCode}', [ProjectResourceController::class, 'showEmployee']);
        });

        // Organizational reference resources
        Route::get('/departments', [ProjectResourceController::class, 'departments'])
            ->middleware('project.resource:departments:read');

        Route::get('/designations', [ProjectResourceController::class, 'designations'])
            ->middleware('project.resource:designations:read');

        Route::get('/branches', [ProjectResourceController::class, 'branches'])
            ->middleware('project.resource:branches:read');

        Route::get('/regions', [ProjectResourceController::class, 'regions'])
            ->middleware('project.resource:regions:read');

        Route::get('/zones', [ProjectResourceController::class, 'zones'])
            ->middleware('project.resource:zones:read');

        Route::get('/provinces', [ProjectResourceController::class, 'provinces'])
            ->middleware('project.resource:provinces:read');
    });
});

