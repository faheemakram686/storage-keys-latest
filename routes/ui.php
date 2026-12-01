<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Frontend\HomeController;
use App\Http\Controllers\Frontend\SitemapController;
use App\Http\Controllers\Frontend\BookingController;
use App\Http\Controllers\Frontend\LeadController;
use App\Http\Controllers\Backend\CityController;
use App\Http\Controllers\Backend\LocationController;
use App\Http\Controllers\Backend\WarehouseController;
use App\Http\Controllers\Backend\EstimateController;
use App\Http\Controllers\TestingController;
use App\Http\Controllers\Backend\ContractController;
use App\Http\Controllers\Backend\ContactController;
use App\Http\Controllers\Backend\InvoiceController;
use App\Http\Controllers\Frontend\CartController;
use App\Http\Controllers\Frontend\CheckoutController;
use App\Http\Controllers\Frontend\OrderController;
use App\Http\Controllers\Backend\InquiryController;
use App\Http\Controllers\NgeniusWebhookController;


require __DIR__.'/auth.php';

Route::post('/webhooks/ngenius', [NgeniusWebhookController::class, 'handle'])->name('ngenius.webhook');

// CmsTakeover shows a published CMS page in place of a coded content page (App\Support\CodedPages).
Route::middleware(['set.guard', \App\Http\Middleware\CmsTakeover::class])->group(function () {
    // Your protected routes here...

// Frontend Routes
    Route::get('/', [HomeController::class, 'index'])->name('index');
    Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
    // Edited with the MCP update_robots tool (App\Services\Mcp\RobotsTxt); no static public/robots.txt.
    Route::get('/robots.txt', fn () => response(\App\Services\Mcp\RobotsTxt::content(), 200, ['Content-Type' => 'text/plain; charset=UTF-8']))->name('robots');
    Route::get('/notify', [HomeController::class, 'notify'])->name('notify');
    Route::get('/storage-options', [HomeController::class, 'storageOption'])->name('storageOption');
    Route::get('/shop', [HomeController::class, 'shop'])->name('shop');
    Route::get('/business-storage', [HomeController::class, 'businessStorage'])->name('businessStorage');
    Route::get('/warehouse-storage', [HomeController::class, 'warehouseStorage'])->name('warehouseStorage');
    Route::get('/personal-storage', [HomeController::class, 'personalStorage'])->name('personalStorage');
    Route::get('/furniture-storage', [HomeController::class, 'furnitureStorage'])->name('furnitureStorage');
    Route::get('/box-storage', [HomeController::class, 'boxStorage'])->name('boxStorage');
    Route::get('/appliance-storage', [HomeController::class, 'applianceStorage'])->name('applianceStorage');
    Route::get('/residential-storage', [HomeController::class, 'residentialStorage'])->name('residentialStorage');
    Route::get('/climate-controlled-storage', [HomeController::class, 'climateControlledStorage'])->name('climateControlledStorage');
    Route::get('/moving-services', [HomeController::class, 'movingServices'])->name('movingServices');
    Route::get('/luggage-storage', [HomeController::class, 'luggageStorage'])->name('luggageStorage');
    Route::get('/car-storage', [HomeController::class, 'carStorage'])->name('carStorage');
    Route::get('/short-term-storage', [HomeController::class, 'shortTermStorage'])->name('shortTermStorage');
    Route::get('/vehicle-storage', [HomeController::class, 'vehicleStorage'])->name('vehicleStorage');
    Route::get('/long-term-storage', [HomeController::class, 'longTermStorage'])->name('longTermStorage');
    Route::get('/office-storage', [HomeController::class, 'officeStorage'])->name('officeStorage');
    Route::get('/art-storage', [HomeController::class, 'artStorage'])->name('artStorage');
    Route::get('/equipment-storage', [HomeController::class, 'equipmentStorage'])->name('equipmentStorage');
    Route::get('/construction-storage', [HomeController::class, 'constructionStorage'])->name('constructionStorage');
    Route::get('/boat-storage', [HomeController::class, 'boatStorage'])->name('boatStorage');
    Route::get('/pharmaceutical-storage', [HomeController::class, 'pharmaceuticalStorage'])->name('pharmaceuticalStorage');
    // Location pages: /self-storage-dubai, /personal-storage-sharjah, ... (App\Support\LocationPages)
    // One literal route per slug: a second '/{slug}' route would be replaced by the CMS catch-all below.
    foreach (\App\Support\LocationPages::slugs() as $locationSlug) {
        Route::get('/' . $locationSlug, [HomeController::class, 'location'])
            ->defaults('slug', $locationSlug)
            ->name('location.' . $locationSlug);
    }
    Route::get('/product-details', [HomeController::class, 'productDetails'])->name('productDetails');
    Route::any('/product-detail', [HomeController::class, 'productDetail'])->name('productDetails');
    Route::get('/booking', [HomeController::class, 'booking'])->name('booking');
    Route::get('/reservation/{id}', [HomeController::class, 'bookingReservation'])->name('booking-res');
    Route::get('/blogs', [HomeController::class, 'blogs'])->name('blogs');
    Route::get('/blogs/{slug}', [HomeController::class, 'blogDetails'])->name('blogDetails');
    Route::get('/blog-details', function () {
        return redirect()->route('blogs');
    });
    Route::get('/about-us', [HomeController::class, 'aboutUs'])->name('aboutUs');
    Route::get('/contact-us', [HomeController::class, 'contactUs'])->name('contactUs');
    Route::get('/privacy-policy', [HomeController::class, 'privacyPolicy'])->name('privacyPolicy');
    Route::get('/security-policy', [HomeController::class, 'securityPolicy'])->name('securityPolicy');
    Route::get('/support-policy', [HomeController::class, 'supportPolicy'])->name('supportPolicy');
    Route::get('/cookie-policy', [HomeController::class, 'cookiePolicy'])->name('cookiePolicy');
    Route::get('/terms-of-service', [HomeController::class, 'termsOfService'])->name('termsOfService');
    Route::get('/frequently-asked-questions', [HomeController::class, 'frequentlyAskedQuestions'])->name('frequentlyAskedQuestions');
    Route::get('/estimatetocustomer/{id}', [EstimateController::class, 'estimateToCustomer'])->name('estimate-customer')->middleware('hashid');
    Route::get('/contract-to-customer/{id}', [ContractController::class, 'contractToCustomer'])->name('contract-customer')->middleware('hashid');
    Route::any('estimate-upload-document/{id}', [EstimateController::class, 'showUploadDocuments'])->name('show-upload-document')->middleware('hashid');
    Route::any('upload-estimate-documents', [EstimateController::class, 'uploadDocuments'])->name('upload-document');
//sign contract and download contract
    Route::post('sign-contract', [ContractController::class, 'signContract'])->name('contract.sign');
    Route::any('contract-pdf/{id}', [ContractController::class, 'contractPdf'])->name('contract-pdf')->middleware('hashid');

    Route::post('/inquiry/store', [InquiryController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('inquiry.store');
    Route::get('/thank-you', [HomeController::class, 'thankYou'])->name('inquiry.thankyou');

//booking filter routes
    Route::any('/get-cities', [CityController::class, 'getCountryBaseCity'])->name('country-cities');
    Route::any('/get-locations', [LocationController::class, 'getCityBaseLocation'])->name('cities-location');
    Route::any('/get-warehouse', [WarehouseController::class, 'getLocBaseWarehouse'])->name('location-warehouse');
    Route::any('/get-warehouse', [WarehouseController::class, 'getLocBaseWarehouse'])->name('location-warehouse');
    Route::any('/get-storageunit', [BookingController::class, 'getSunitWarehouseWise'])->name('warehouse-storageunit');
    Route::any('/country-wise', [BookingController::class, 'countrywise'])->name('country-wise');
    Route::any('/send', [TestingController::class, 'send'])->name('test-email');

    Route::get('cart', [CartController::class, 'cartList'])->name('cart.list');
    Route::post('cart', [CartController::class, 'addToCart'])->name('cart.store');
    Route::get('update-cart', [CartController::class, 'updateCart'])->name('cart.update');
    Route::post('remove', [CartController::class, 'removeCart'])->name('cart.remove');
    Route::post('clear', [CartController::class, 'clearAllCart'])->name('cart.clear');
    Route::post('apply-coupon', [CartController::class, 'applyCoupon'])->name('apply.coupon');
});
    //checkout
    Route::get('checkout', [CheckoutController::class, 'checkout'])->name('checkout')->middleware(['customer','set.guard']);
    Route::post('save-order', [OrderController::class, 'save'])
        ->middleware(['set.guard', 'customer'])
        ->name('order.save');

    Route::get('/redirectPaymentRef', [OrderController::class, 'handleRedirect'])
        ->middleware(['set.guard'])
        ->name('handle.redirect');


//lead save
    Route::any('/save-lead', [LeadController::class, 'saveLead'])->name('save-lead');


Route::get("/test", function(){
      return view("test");;
});

    Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
        return $request->user();
    });


    Route::get('contact-setpassword/{token}', [ContactController::class, 'setPassword'])
        ->name('contact.password.reset');
    Route::any('contact-savepassword', [ContactController::class, 'savePassword'])
        ->name('password.save');

// One-time image upload page made by the MCP create_image_upload_link tool.
Route::middleware(['throttle:20,1'])->group(function () {
    Route::get('/mcp-upload/{token}', [\App\Http\Controllers\Frontend\McpImageUploadController::class, 'show'])
        ->where('token', '[A-Za-z0-9]{48}')->name('mcp.image-upload');
    Route::post('/mcp-upload/{token}', [\App\Http\Controllers\Frontend\McpImageUploadController::class, 'store'])
        ->where('token', '[A-Za-z0-9]{48}')->name('mcp.image-upload.store');
});

// CMS DB pages — last so every existing static/app URL keeps priority unchanged.
Route::middleware(['set.guard'])->group(function () {
    Route::get('/{slug}', [\App\Http\Controllers\Frontend\CmsPageController::class, 'show'])
        ->where('slug', '^[a-z0-9]+(?:-[a-z0-9]+)*$')
        ->name('cms.page');
});












