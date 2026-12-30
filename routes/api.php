<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Tenant\Dashboard\EmployeeDashboardController;
use App\Http\Controllers\Tenant\Employee\AttendanceController;
use App\Http\Controllers\Tenant\Employee\AttendancePunchInController;
use App\Http\Controllers\Tenant\Settings\GeneralSettingController;
use App\Http\Controllers\Tenant\Employee\ManualAttendanceController;
use App\Http\Controllers\Core\Auth\User\UserUpdateController;
use App\Http\Controllers\Core\Auth\User\UserPasswordController;
use Illuminate\Http\Request;
use App\Http\Controllers\Tenant\Attendance\AttendanceRequestController;
use App\Http\Controllers\Core\Log\ActivityLogController;
use App\Http\Controllers\Tenant\Employee\EmployeeController;
use App\Http\Controllers\Tenant\Attendance\AttendanceLogController;
use App\Http\Controllers\Tenant\Attendance\AttendanceStatusController;
use App\Http\Controllers\Tenant\Employee\EmployeeLeaveAllowanceController;
use App\Http\Controllers\Tenant\Employee\DocumentController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\Api\WebsiteFormsController;
use App\Http\Controllers\Api\McpBlogController;
use App\Http\Controllers\Api\McpStreamController;
use App\Http\Controllers\Api\McpSiteController;
use App\Http\Controllers\Api\McpPageController;
use App\Http\Controllers\Api\McpTaxonomyController;
use App\Http\Controllers\Api\McpRedirectController;
use App\Http\Controllers\Api\McpAuditController;
use App\Http\Controllers\Api\McpAnalyticsController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/
//auth api
Route::post('/auth/register', [AuthController::class, 'createUser'])->middleware('throttle:5,1,employee-register');
Route::post('/auth/login', [AuthController::class, 'loginUser']);

// Website forms for the mobile app (public, no login). Docs: docs/WEBSITE-FORMS-API.md
Route::prefix('website')->group(function () {
    Route::get('/form-options', [WebsiteFormsController::class, 'formOptions']);
    Route::get('/countries', [WebsiteFormsController::class, 'countries']);
    Route::get('/cities', [WebsiteFormsController::class, 'cities']);
    Route::get('/locations', [WebsiteFormsController::class, 'locations']);
    Route::get('/warehouses', [WebsiteFormsController::class, 'warehouses']);
    Route::get('/storage-units', [WebsiteFormsController::class, 'storageUnits']);
    Route::get('/storage-units/{id}', [WebsiteFormsController::class, 'storageUnit'])->whereNumber('id');
    Route::post('/inquiries', [WebsiteFormsController::class, 'storeInquiry'])
        ->middleware('throttle:5,1,website-inquiry');
    Route::post('/reservations', [WebsiteFormsController::class, 'storeReservation'])
        ->middleware('throttle:5,1,website-reservation');
});

Route::post('/webhook/receive-customer', [WebhookController::class, 'handleCustomerResponse']);
Route::post('/webhook/receive-product', [WebhookController::class, 'handleProductResponse']);
Route::post('/webhook/receive-service', [WebhookController::class, 'handleServiceResponse']);
Route::post('/webhook/receive-invoice', [WebhookController::class, 'handleInvoiceResponse']);
Route::post('/webhook/receive-payment', [WebhookController::class, 'handlePaymentResponse']);

// MCP blog tools (token auth) — Cursor stdio MCP + Claude.ai remote connector
Route::middleware(['mcp.blog', 'throttle:60,1'])->group(function () {
    // Streamable HTTP MCP for Claude.ai → URL: /api/mcp  or  /api/mcp/claude/{token}
    Route::match(['GET', 'POST', 'DELETE'], '/mcp', [McpStreamController::class, 'handle']);
    Route::match(['GET', 'POST', 'DELETE'], '/mcp/claude/{mcpToken}', [McpStreamController::class, 'handle']);

    Route::prefix('mcp')->group(function () {
        Route::get('/blogs', [McpBlogController::class, 'index']);
        Route::post('/blogs', [McpBlogController::class, 'store']);
        Route::get('/blogs/search', [McpBlogController::class, 'search']);
        Route::post('/blogs/bulk-update', [McpBlogController::class, 'bulkUpdate']);
        Route::get('/blogs/{idOrSlug}/seo', [McpBlogController::class, 'seoMeta']);
        Route::match(['PUT', 'PATCH'], '/blogs/{idOrSlug}/seo', [McpBlogController::class, 'updateSeoMeta']);
        Route::get('/blogs/{idOrSlug}/schema', [McpBlogController::class, 'schema']);
        Route::match(['PUT', 'PATCH'], '/blogs/{idOrSlug}/schema', [McpBlogController::class, 'updateSchema']);
        Route::get('/blogs/{idOrSlug}', [McpBlogController::class, 'show']);
        Route::match(['PUT', 'PATCH'], '/blogs/{idOrSlug}', [McpBlogController::class, 'update']);
        Route::delete('/blogs/{idOrSlug}', [McpBlogController::class, 'destroy']);

        Route::get('/site-info', [McpSiteController::class, 'siteInfo']);
        Route::get('/pages', [McpSiteController::class, 'pages']);
        Route::get('/sitemap', [McpSiteController::class, 'sitemap']);
        Route::get('/media', [McpSiteController::class, 'listMedia']);
        Route::post('/media', [McpSiteController::class, 'uploadMedia']);

        // DB CMS pages (additive). Keep GET /pages as static get_pages tool.
        Route::get('/cms-pages', [McpPageController::class, 'index']);
        Route::post('/cms-pages', [McpPageController::class, 'store']);
        Route::get('/cms-pages/{idOrSlug}', [McpPageController::class, 'show']);
        Route::match(['PUT', 'PATCH'], '/cms-pages/{idOrSlug}', [McpPageController::class, 'update']);
        Route::delete('/cms-pages/{idOrSlug}', [McpPageController::class, 'destroy']);

        Route::get('/categories', [McpTaxonomyController::class, 'categories']);
        Route::post('/categories', [McpTaxonomyController::class, 'createCategory']);
        Route::get('/tags', [McpTaxonomyController::class, 'tags']);
        Route::post('/tags', [McpTaxonomyController::class, 'createTag']);
        Route::post('/blogs/{idOrSlug}/taxonomies', [McpTaxonomyController::class, 'setBlogTaxonomies']);

        Route::get('/redirects', [McpRedirectController::class, 'index']);
        Route::post('/redirects', [McpRedirectController::class, 'store']);
        Route::delete('/redirects/{id}', [McpRedirectController::class, 'destroy']);

        Route::get('/internal-links', [McpAuditController::class, 'internalLinks']);
        Route::post('/broken-links', [McpAuditController::class, 'checkBrokenLinks']);
        Route::get('/content-audit', [McpAuditController::class, 'auditContent']);
        Route::get('/validate-sitemap-robots', [McpAuditController::class, 'validateSitemapRobots']);
        Route::get('/stale-posts', [McpAuditController::class, 'stalePosts']);
        Route::post('/blogs/{idOrSlug}/mark-reviewed', [McpAuditController::class, 'markReviewed']);

        Route::get('/analytics/summary', [McpAnalyticsController::class, 'summary']);
        Route::get('/analytics/top-pages', [McpAnalyticsController::class, 'topPages']);
        Route::get('/analytics/search-queries', [McpAnalyticsController::class, 'searchQueries']);
    });
});


//Route::apiResource('users',[AuthController::class, 'users'])->middleware('auth:sanctum');

Route::middleware('auth:sanctum')->get('/users', function (Request $request) {
    return $request->user();
});



Route::middleware(['auth:sanctum', 'token.type:employee'])->group(function () {

    //user related api
    Route::post('/user',[AuthController::class, 'getUser']);
    Route::get('/getUserProfile',[UserUpdateController::class, 'editUserApi'])->middleware('auth:sanctum');
    Route::post('/updateprofile',[UserUpdateController::class, 'updateApi']);
    Route::post('/updatePassword',[UserPasswordController::class, 'updatePasswordApi']);

    //employee dashboard api
    Route::get('/employeeAttendance',[EmployeeDashboardController::class, 'employeeAttendance']);
    Route::get('/announcements',[EmployeeDashboardController::class, 'announcementsApi']);
    Route::get('/employeeMonthlyAttendanceLog',[EmployeeDashboardController::class, 'employeeMonthlyAttendanceLog']);
    Route::get('/employeeLeaveSummaries',[EmployeeDashboardController::class, 'employeeLeaveSummariesApi']);

    //employee attendence api
    Route::get('/checkPunchIn',[AttendancePunchInController::class, 'checkPunchInAPI']);
    Route::post('/punch-In',[AttendanceController::class, 'punchInApi']);
    Route::post('/punch-Out',[AttendanceController::class, 'punchOutApi']);
    Route::post('/attendanceRequest',[ManualAttendanceController::class, 'attendanceRequestApi'])->middleware('check_behavior');
    Route::get('/getAttendanceRequests',[AttendanceRequestController::class, 'getRequestsApi']);

    //app settings api
    Route::get('/settings',[GeneralSettingController::class, 'getAppSettings']);
    Route::get('/activity-log',[ActivityLogController::class, 'userActivityLogAPI']);
    Route::get('/job-desk',[EmployeeController::class, 'jobdeskAPI']);
    Route::get('/getDocuments',[DocumentController::class, 'getDocumentsAPI']);
    Route::post('/attendanceslog',[AttendanceLogController::class, 'attendencelogAPI']);
    Route::post('/attendenceRequestCancel',[AttendanceStatusController::class, 'updateCancelAPI']);
    Route::post('/leaveAllowance',[EmployeeLeaveAllowanceController::class, 'leaveAllowanceAPI']);

    // Employee app v2: attendance with dates, past-date and on-behalf
    // attendance, and leave (balances, apply, history, cancel, approvals).
    Route::middleware(['authorize', 'check_behavior'])->group(function () {
        Route::get('/attendance/today', [\App\Http\Controllers\Tenant\Employee\EmployeeAppAttendanceController::class, 'today']);
        Route::post('/attendance/manual', [\App\Http\Controllers\Tenant\Employee\EmployeeAppAttendanceController::class, 'manual'])
            ->middleware('throttle:20,1');
        Route::get('/attendance/employees', [\App\Http\Controllers\Tenant\Employee\EmployeeAppAttendanceController::class, 'employees']);
        // Automatic punch-out when the employee leaves the work location.
        Route::get('/attendance/work-location', [\App\Http\Controllers\Tenant\Employee\EmployeeAppWorkLocationController::class, 'show']);
        Route::post('/attendance/location-event', [\App\Http\Controllers\Tenant\Employee\EmployeeAppWorkLocationController::class, 'event'])
            ->middleware('throttle:30,1');

        Route::get('/leave/balances', [\App\Http\Controllers\Tenant\Leave\EmployeeAppLeaveController::class, 'balances']);
        Route::post('/leave/apply', [\App\Http\Controllers\Tenant\Leave\EmployeeAppLeaveController::class, 'apply'])
            ->middleware('throttle:20,1');
        Route::get('/leave/history', [\App\Http\Controllers\Tenant\Leave\EmployeeAppLeaveController::class, 'history']);
        Route::post('/leave/{id}/cancel', [\App\Http\Controllers\Tenant\Leave\EmployeeAppLeaveController::class, 'cancel'])->whereNumber('id');
        Route::get('/leave/requests', [\App\Http\Controllers\Tenant\Leave\EmployeeAppLeaveController::class, 'requests']);
        Route::post('/leave/{id}/status', [\App\Http\Controllers\Tenant\Leave\EmployeeAppLeaveController::class, 'review'])->whereNumber('id');

        // Attendance calendar with swipes, who is in today, holidays, payslips.
        Route::get('/attendance/calendar', [\App\Http\Controllers\Tenant\Employee\EmployeeAppHrInfoController::class, 'calendar']);
        Route::get('/attendance/who-is-in', [\App\Http\Controllers\Tenant\Employee\EmployeeAppHrInfoController::class, 'whoIsIn']);
        Route::get('/holidays', [\App\Http\Controllers\Tenant\Employee\EmployeeAppHrInfoController::class, 'holidays']);
        Route::get('/payslips', [\App\Http\Controllers\Tenant\Employee\EmployeeAppHrInfoController::class, 'payslips']);
        Route::get('/payslips/{id}/pdf', [\App\Http\Controllers\Tenant\Employee\EmployeeAppHrInfoController::class, 'payslipPdf'])
            ->whereNumber('id')->middleware('throttle:30,1');
    });

    //account deletion (employee app)
    Route::get('/delete-account-reasons',[AuthController::class, 'deleteAccountReasons']);
    Route::post('/delete-account',[AuthController::class, 'deleteAccount'])->middleware('throttle:5,1,employee-delete-account');
});