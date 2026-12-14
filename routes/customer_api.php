<?php

use App\Http\Controllers\Cutomer_api\AuthController;
use App\Http\Controllers\Cutomer_api\PhoneVerificationController;
use App\Http\Controllers\Cutomer_api\BookingController;
use App\Http\Controllers\Cutomer_api\CustomerAppController;
use App\Http\Controllers\Cutomer_api\SocialLoginController;

use App\Http\Controllers\Core\Auth\User\UserUpdateController;

use Illuminate\Http\Request;

use App\Http\Controllers\Backend\ContractController;
use App\Http\Controllers\Backend\EstimateController;
use App\Http\Controllers\Backend\InvoiceController;
use App\Http\Controllers\Backend\MoveInRequestController;
use App\Http\Controllers\Backend\PaymentController;
use App\Http\Controllers\Customer\CustomerHomeController;
use App\Http\Controllers\Frontend\OrderController;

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
Route::post('/customer/register', [AuthController::class, 'registerCustomer'])
    ->middleware('throttle:5,1,customer-register');
Route::post('/customer/verify-otp', [AuthController::class, 'verifyCustomerOtp'])
    ->middleware('throttle:10,1,customer-verify-otp');
Route::post('/customer/resend-otp', [AuthController::class, 'resendCustomerOtp'])
    ->middleware('throttle:5,1,customer-resend-otp');
Route::post('/customer/login', [AuthController::class, 'loginCustomer'])
    ->middleware('throttle:10,1,customer-login');
Route::post('/customer/forgot-password', [AuthController::class, 'forgotPasswordCustomer'])
    ->middleware('throttle:5,1,customer-forgot-password');
Route::post('/customer/social-login', [SocialLoginController::class, 'login'])
    ->middleware('throttle:10,1,customer-social-login');

// Booking form before sign-in: a guest picks a warehouse, units, term and
// extras and sees the price. Creating the booking (POST /booking) and every
// later step still need the customer's token.
Route::prefix('booking')->middleware('throttle:60,1,customer-booking-public')->group(function () {
    Route::get('/config', [BookingController::class, 'config']);
    Route::get('/warehouses', [BookingController::class, 'warehouses']);
    Route::get('/warehouses/{id}/floors', [BookingController::class, 'floors'])->whereNumber('id');
    Route::get('/warehouses/{id}/units', [BookingController::class, 'units'])->whereNumber('id');
    Route::post('/quote', [BookingController::class, 'quote']);
    // N-Genius returns here after an app payment opened with return_to=app;
    // the page opens the app again through its deep link.
    Route::get('/{id}/payment-return', [BookingController::class, 'paymentReturn'])->whereNumber('id');
});


//Route::apiResource('users',[AuthController::class, 'users'])->middleware('auth:sanctum');

Route::middleware('auth:sanctum')->get('/users', function (Request $request) {
    return $request->user();
});



Route::middleware(['auth:sanctum', 'token.type:customer'])->group(function () {

    //user related api
    Route::post('/profile',[AuthController::class, 'getCustomer'])->middleware('customer.scope');
    Route::post('/customer',[AuthController::class, 'dashboardApi'])->middleware('customer.scope');
    Route::post('/update-profile',[CustomerHomeController::class, 'updateProfileApi']);
    Route::post('/contract-list',[ContractController::class, 'getCustomerContractsApi'])->middleware('customer.scope');
    Route::post('/sign-contract',[ContractController::class, 'signContractApi'])->middleware('customer.scope');
    Route::post('/invoice-list',[InvoiceController::class, 'getCustomerInvoicesApi'])->middleware('customer.scope');
    Route::post('/pay-invoice',[InvoiceController::class, 'payInvoiceApi']);
    Route::post('/verify-payment',[InvoiceController::class, 'verifyPaymentApi']);
    Route::post('/order-list',[OrderController::class, 'getCustomerOrdersApi'])->middleware('customer.scope');
    Route::post('/payment-list',[PaymentController::class, 'getCustomerPaymentsApi'])->middleware('customer.scope');
    Route::post('/move-in-request',[MoveInRequestController::class, 'saveMoveInRequestApi'])->middleware('customer.scope');
    Route::post('/move-out-request',[MoveInRequestController::class, 'saveMoveOutRequestApi'])->middleware('customer.scope');

    //mobile app: session, details, PDFs, move requests
    Route::post('/logout',[CustomerAppController::class, 'logout']);
    Route::post('/set-password',[CustomerAppController::class, 'setPassword']);
    Route::post('/contract-detail',[ContractController::class, 'contractDetailApi']);
    Route::get('/contract-pdf/{id}',[ContractController::class, 'contractPdfApi'])->whereNumber('id');
    Route::post('/invoice-detail',[CustomerAppController::class, 'invoiceDetail']);
    Route::get('/invoice-pdf/{id}',[CustomerAppController::class, 'invoicePdf'])->whereNumber('id');
    Route::post('/pending-invoices',[CustomerAppController::class, 'pendingInvoices']);
    Route::post('/move-requests',[CustomerAppController::class, 'moveRequests']);
    Route::post('/move-request/cancel',[CustomerAppController::class, 'cancelMoveRequest']);

    //mobile number verification by SMS code
    Route::post('/phone/send-otp',[PhoneVerificationController::class, 'sendOtp'])->middleware('throttle:10,1,customer-phone-otp');
    Route::post('/phone/verify-otp',[PhoneVerificationController::class, 'verifyOtp'])->middleware('throttle:20,1,customer-phone-verify');

    //estimate document upload (mobile app)
    Route::post('/estimate-list',[EstimateController::class, 'getCustomerEstimatesApi']);
    Route::post('/estimate-required-documents',[EstimateController::class, 'getEstimateRequiredDocumentsApi']);
    Route::post('/upload-estimate-documents',[EstimateController::class, 'uploadEstimateDocumentsApi']);
    Route::post('/reset-password',[CustomerHomeController::class, 'resetPassword'])->middleware('auth:sanctum');

    //booking a unit or locker in the app
    // config, warehouses, floors, units and quote are public (see above the group).
    Route::prefix('booking')->middleware('throttle:60,1,customer-booking')->group(function () {
        Route::get('/', [BookingController::class, 'index']);
        Route::post('/', [BookingController::class, 'store'])->middleware('throttle:10,1,customer-booking-create');
        Route::get('/{id}', [BookingController::class, 'show'])->whereNumber('id');
        Route::delete('/{id}', [BookingController::class, 'destroy'])->whereNumber('id');
        Route::post('/{id}/documents', [BookingController::class, 'uploadDocument'])->whereNumber('id');
        Route::delete('/{id}/documents/{type}', [BookingController::class, 'deleteDocument'])->whereNumber('id');
        Route::get('/{id}/agreement', [BookingController::class, 'agreement'])->whereNumber('id');
        Route::post('/{id}/sign', [BookingController::class, 'sign'])->whereNumber('id');
        Route::post('/{id}/pay', [BookingController::class, 'pay'])->whereNumber('id')->middleware('throttle:10,1,customer-booking-pay');
        Route::post('/{id}/verify-payment', [BookingController::class, 'verifyPayment'])->whereNumber('id');
    });

    //account deletion (mobile app)
    Route::get('/delete-account-reasons',[AuthController::class, 'deleteAccountReasons']);
    Route::post('/delete-account',[AuthController::class, 'deleteAccount'])->middleware('throttle:5,1,customer-delete-account');

});