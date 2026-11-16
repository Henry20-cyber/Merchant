<?php

use App\Domains\Identity\Controllers\AuthController;
use App\Domains\Identity\Controllers\RoleController;
use App\Domains\Identity\Controllers\EmployeeRegistrationController;
use App\Domains\Identity\Controllers\RegistrationEmailVerificationController;
use App\Domains\Organization\Controllers\RegistrationLocationController;

use App\Domains\Product\Controllers\ProductController;
use App\Domains\Inventory\Controllers\InventoryController;

use App\Domains\Organization\Controllers\BusinessContextController;
use App\Domains\Organization\Controllers\BusinessController;
use App\Domains\Organization\Controllers\BusinessMemberController;
use App\Domains\Organization\Controllers\BusinessJoinRequestController;
use App\Domains\Organization\Controllers\BusinessTypeController;
use App\Domains\Organization\Controllers\BranchController;

use App\Domains\Subscription\Controllers\SubscriptionController;
use App\Domains\Subscription\Controllers\SubscriptionCheckoutRecoveryController;
use App\Domains\Subscription\Controllers\SubscriptionPaymentVerificationController;
use App\Domains\Receipt\Controllers\ReceiptController;
use App\Domains\Receipt\Controllers\PublicReceiptVerificationController;
use App\Domains\Customer\Controllers\CustomerController;

use App\Domains\Sales\Http\Controllers\SaleController;

use App\Domains\Credit\Http\Controllers\CreditController;

use App\Domains\Payment\Controllers\PaystackWebhookController;

use App\Domains\Catalog\Controllers\CategoryController;
use App\Domains\Service\Controllers\ServiceController;
use App\Domains\Expenses\Controllers\ExpenseController;

use App\Domains\Organization\Services\BusinessContextService;


use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Authentication
|--------------------------------------------------------------------------
*/

Route::post('/auth/register', [
    AuthController::class,
    'register',
])->middleware('throttle:register');

Route::post('/auth/registration/email-code', [RegistrationEmailVerificationController::class, 'send'])
    ->middleware('throttle:registration-email-code');
Route::post('/auth/registration/verify-email', [RegistrationEmailVerificationController::class, 'verify'])
    ->middleware('throttle:registration-email-verify');

Route::post('/auth/register-employee', [
    EmployeeRegistrationController::class,
    'register',
])->middleware('throttle:employee-registration');

Route::post('/auth/login', [
    AuthController::class,
    'login',
])->middleware('throttle:login');

Route::post('/auth/forgot-password', [
    AuthController::class,
    'forgotPassword',
])->middleware('throttle:6,1');

Route::post('/auth/reset-password', [
    AuthController::class,
    'resetPassword',
])->middleware('throttle:6,1');

Route::get('/receipts/verify/{token}', [
    PublicReceiptVerificationController::class,
    'show',
])->where('token', '[a-f0-9]{64}')->middleware('throttle:20,1');

/*
|--------------------------------------------------------------------------
| Public Reference Data
|--------------------------------------------------------------------------
*/

Route::get('/business-types', [
    BusinessTypeController::class,
    'index',
])->middleware('throttle:public-api');

Route::get('/locations/countries', [RegistrationLocationController::class, 'countries'])->middleware('throttle:public-api');
Route::get('/locations/countries/{countryCode}/states', [RegistrationLocationController::class, 'states'])->middleware('throttle:public-api');
Route::get('/locations/countries/{countryCode}/states/{state}/cities', [RegistrationLocationController::class, 'cities'])->middleware('throttle:public-api');

Route::get('/subscription-plans', [
    SubscriptionController::class,
    'plans',
])->middleware('throttle:public-api');

/*
|--------------------------------------------------------------------------
| Authenticated API
|--------------------------------------------------------------------------
|
| MerchantOS uses Laravel Sanctum SPA authentication.
|
| statefulApi() is configured globally in bootstrap/app.php.
|
| Do NOT add the web middleware to API routes.
|
*/

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Current User
    |--------------------------------------------------------------------------
    */

    Route::get('/auth/me', [
        AuthController::class,
        'me',
    ])->middleware('business.context');

    /*
    |--------------------------------------------------------------------------
    | Logout
    |--------------------------------------------------------------------------
    */

    Route::post('/auth/logout', [
        AuthController::class,
        'logout',
    ]);

    Route::put('/auth/profile', [
        AuthController::class,
        'updateProfile',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Business Management
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Create Business
    |--------------------------------------------------------------------------
    */

    Route::post('/businesses', [
        BusinessController::class,
        'store',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Current Business
    |--------------------------------------------------------------------------
    |
    | This route must appear before /businesses/{business}.
    |
    */

    Route::get('/businesses/current', [
        BusinessController::class,
        'current',
    ])->middleware('business.context');

    Route::post('/businesses/current/logo', [
        BusinessController::class,
        'uploadLogo',
    ])->middleware(['business.context', 'permission:business.update']);

    Route::delete('/businesses/current/logo', [
        BusinessController::class,
        'deleteLogo',
    ])->middleware(['business.context', 'permission:business.update']);

    /*
    |--------------------------------------------------------------------------
    | Specific Business
    |--------------------------------------------------------------------------
    */

    Route::get('/businesses/{business}', [
        BusinessController::class,
        'show',
    ]);

    Route::put('/businesses/{business}', [
        BusinessController::class,
        'update',
    ])->middleware([
        'business.context',
        'permission:business.update',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Switch Business
    |--------------------------------------------------------------------------
    */

    Route::post('/businesses/{business}/switch', [
        BusinessContextController::class,
        'set',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Business Context
    |--------------------------------------------------------------------------
    |
    | Legacy/context endpoints.
    |
    */

    Route::get('/business/current', [
        BusinessContextController::class,
        'current',
    ])->middleware('business.context');

    Route::post('/business/current/clear', [
        BusinessContextController::class,
        'clear',
    ])->middleware('business.context');

    /*
    |--------------------------------------------------------------------------
    | Employee Join Requests
    |--------------------------------------------------------------------------
    |
    | Employee submits a request to join a business using its Merchant ID.
    |
    | IMPORTANT:
    | This route intentionally does NOT use business.context because
    | the employee is not a member of the business yet.
    |
    */

    Route::post('/businesses/join-requests', [
        BusinessJoinRequestController::class,
        'store',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Business Join Request Management
    |--------------------------------------------------------------------------
    |
    | Only users with users.join_requests.review permission can manage
    | pending employee join requests.
    |
    | Owner + Manager receive this permission.
    |
    */

    Route::middleware([
        'business.context',
        'permission:users.join_requests.review',
    ])->group(function () {

        Route::get(
            '/businesses/current/join-requests',
            [
                BusinessJoinRequestController::class,
                'index',
            ]
        );

        Route::post(
            '/businesses/current/join-requests/{joinRequest}/approve',
            [
                BusinessJoinRequestController::class,
                'approve',
            ]
        )->middleware('subscription');

        Route::post(
            '/businesses/current/join-requests/{joinRequest}/reject',
            [
                BusinessJoinRequestController::class,
                'reject',
            ]
        );
    });

    /*
|--------------------------------------------------------------------------
| Business Members
|--------------------------------------------------------------------------
*/

    Route::get('/businesses/current/members', [
        BusinessMemberController::class,
        'index',
    ])->middleware(['business.context', 'permission:users.view']);


    /*
|--------------------------------------------------------------------------
| Assign Member Role
|--------------------------------------------------------------------------
*/

    Route::put('/businesses/current/members/{user}/role', [
        BusinessMemberController::class,
        'assignRole',
    ])->middleware(['business.context', 'permission:roles.assign']);


    /*
|--------------------------------------------------------------------------
| Remove Business Member
|--------------------------------------------------------------------------
*/

    Route::delete('/businesses/current/members/{user}', [
        BusinessMemberController::class,
        'removeMember',
    ])->middleware('business.context');

    /*
|--------------------------------------------------------------------------
| Branch Management
|--------------------------------------------------------------------------
|
| Branches are always scoped to the authenticated user's current
| business through business.context.
|
| Current branch permissions:
| - branches.view
| - branches.create
| - branches.update
|
| There is intentionally no DELETE route because the permission
| catalog currently has no branches.delete permission.
|
*/

    /*
|--------------------------------------------------------------------------
| Switch Current Branch
|--------------------------------------------------------------------------
|
| Switch the authenticated user's active location within the
| current business.
|
| IMPORTANT:
| This route uses business.context but does NOT use branch.context,
| because the purpose of this endpoint is to establish branch context.
|
*/
    Route::get('/businesses/current/branch', [
        BranchController::class,
        'current',
    ])->middleware([
        'business.context',
        'subscription',
    ]);


    Route::post('/businesses/current/branches/{branch}/switch', [
        BranchController::class,
        'switch',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:branches.view',
    ]);


    /*
|--------------------------------------------------------------------------
| List Branches
|--------------------------------------------------------------------------
*/

    Route::get('/businesses/current/branches', [
        BranchController::class,
        'index',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:branches.view',
    ]);


    /*
|--------------------------------------------------------------------------
| Create Branch
|--------------------------------------------------------------------------
*/

    Route::post('/businesses/current/branches', [
        BranchController::class,
        'store',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:branches.create',
    ]);


    /*
|--------------------------------------------------------------------------
| Update Branch
|--------------------------------------------------------------------------
*/

    Route::put('/businesses/current/branches/{branch}', [
        BranchController::class,
        'update',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:branches.update',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Custom Role Management
    |--------------------------------------------------------------------------
    */

    Route::get('/businesses/current/roles', [
        RoleController::class,
        'index',
    ])->middleware([
        'business.context',
        'permission:roles.view',
        'subscription.capability:advanced_rbac',
    ]);

    Route::post('/businesses/current/roles', [
        RoleController::class,
        'store',
    ])->middleware([
        'business.context',
        'permission:roles.create',
        'subscription.capability:advanced_rbac',
    ]);

    Route::put('/businesses/current/roles/{role}', [
        RoleController::class,
        'update',
    ])->middleware([
        'business.context',
        'permission:roles.update',
        'subscription.capability:advanced_rbac',
    ]);

    Route::delete('/businesses/current/roles/{role}', [
        RoleController::class,
        'destroy',
    ])->middleware([
        'business.context',
        'permission:roles.delete',
        'subscription.capability:advanced_rbac',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Product Management
    |--------------------------------------------------------------------------
    */

    Route::get('/businesses/current/products', [
        ProductController::class,
        'index',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:products.view',
    ]);

    Route::post('/businesses/current/products', [
        ProductController::class,
        'store',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:products.create',
    ]);

    Route::get('/businesses/current/products/{product}', [
        ProductController::class,
        'show',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:products.view',
    ]);

    Route::put('/businesses/current/products/{product}', [
        ProductController::class,
        'update',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:products.update',
    ]);

    Route::delete('/businesses/current/products/{product}', [
        ProductController::class,
        'destroy',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:products.delete',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Product Units
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/businesses/current/products/{product}/units',
        [
            ProductController::class,
            'storeUnit',
        ]
    )->middleware([
        'business.context',
        'subscription',
        'permission:products.update',
    ]);

    Route::put(
        '/businesses/current/products/{product}/units/{unit}',
        [
            ProductController::class,
            'updateUnit',
        ]
    )->middleware([
        'business.context',
        'subscription',
        'permission:products.update',
    ]);

    Route::post(
        '/businesses/current/products/{product}/units/{unit}/base',
        [
            ProductController::class,
            'setBaseUnit',
        ]
    )->middleware([
        'business.context',
        'subscription',
        'permission:products.update',
    ]);

    Route::delete(
        '/businesses/current/products/{product}/units/{unit}',
        [
            ProductController::class,
            'destroyUnit',
        ]
    )->middleware([
        'business.context',
        'subscription',
        'permission:products.update',
    ]);

    /**
     *  PRODUCT BARCODE REGISTRATION
     */

    Route::post(
        '/businesses/current/products/{product}/barcodes',
        [ProductController::class, 'storeBarcode']
    )->middleware([
        'business.context',
        'subscription',
        'permission:products.update',
    ]);

    Route::post(
    '/businesses/current/products/barcodes/lookup',
    [ProductController::class, 'lookupBarcode']
)->middleware([
    'business.context',
    'subscription',
    'branch.context',
    'permission:sales.create',
]);
   

    /*
    |--------------------------------------------------------------------------
    | Customer Management
    |--------------------------------------------------------------------------
    */

    Route::get('/businesses/current/customers', [
        CustomerController::class,
        'index',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:customers.view',
    ]);

    Route::post('/businesses/current/customers', [
        CustomerController::class,
        'store',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:customers.create',
    ]);

    Route::get('/businesses/current/customers/{customer}', [
        CustomerController::class,
        'show',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:customers.view',
    ]);

    Route::put('/businesses/current/customers/{customer}', [
        CustomerController::class,
        'update',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:customers.update',
    ]);

    Route::delete('/businesses/current/customers/{customer}', [
        CustomerController::class,
        'destroy',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:customers.delete',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Inventory Management
    |--------------------------------------------------------------------------
    */

    Route::get('/businesses/current/inventory', [
        InventoryController::class,
        'index',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'permission:inventory.view',
    ]);

    Route::post('/businesses/current/inventory/transfer', [
        InventoryController::class,
        'transfer',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'permission:inventory.transfer',
    ]);

    Route::get('/businesses/current/inventory/analytics', [
        InventoryController::class,
        'analytics',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'permission:inventory.view',
    ]);

    Route::get('/businesses/current/inventory/{stock}', [
        InventoryController::class,
        'show',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'permission:inventory.view',
    ]);

    Route::post('/businesses/current/inventory/receive', [
        InventoryController::class,
        'receive',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'permission:inventory.receive',
    ]);

    Route::post('/businesses/current/inventory/adjust', [
        InventoryController::class,
        'adjust',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'permission:inventory.adjust',
    ]);

    Route::get('/businesses/current/inventory/{stock}/movements', [
        InventoryController::class,
        'movements',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'permission:inventory.view',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Sales
    |--------------------------------------------------------------------------
    |
    | Already inside auth:sanctum.
    | business.context is applied to this group.
    |
    */

    Route::middleware(['business.context', 'subscription'])->group(function () {

        /*
        |--------------------------------------------------------------------------
        | Sales Dashboard
        |--------------------------------------------------------------------------
        */

        Route::get('/businesses/current/sales/dashboard', [
            SaleController::class,
            'dashboard',
        ])->middleware([
            'branch.context',
            'permission:sales.view',
        ]);

        Route::get('/businesses/current/sales/advanced-analytics', [
            SaleController::class,
            'advancedAnalytics',
        ])->middleware([
            'business.context',
            'branch.context',
            'subscription',
            'subscription.capability:advanced_reports',
            'permission:sales.view',
        ]);

        Route::get('/businesses/current/sales/business-analytics', [
            SaleController::class,
            'businessAnalytics',
        ])->middleware([
            'subscription.capability:advanced_reports',
            'permission:sales.view',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Sales History
        |--------------------------------------------------------------------------
        */

        Route::get('/businesses/current/sales', [
            SaleController::class,
            'index',
        ])->middleware([
            'branch.context',
            'permission:sales.view',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Sale Details
        |--------------------------------------------------------------------------
        */

        Route::get('/businesses/current/sales/{sale}', [
            SaleController::class,
            'show',
        ])->middleware([
            'branch.context',
            'permission:sales.view',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Create Sale
        |--------------------------------------------------------------------------
        */

        Route::post('/businesses/current/sales', [
            SaleController::class,
            'store',
        ])->middleware([
            'branch.context',
            'permission:sales.create',
        ]);

        Route::post('/businesses/current/sales/{sale}/returns', [
            SaleController::class,
            'storeReturn',
        ])->middleware([
            'branch.context',
            'permission:sales.create',
        ]);
    });

    /*
    |--------------------------------------------------------------------------
    | Receipts
    |--------------------------------------------------------------------------
    */

    Route::get('/businesses/current/receipts', [
        ReceiptController::class,
        'index',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'subscription.capability:receipts',
        'permission:receipts.view',
    ]);

    Route::get('/businesses/current/receipts/{receipt}', [
        ReceiptController::class,
        'show',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'subscription.capability:receipts',
        'permission:receipts.view',
    ]);

    Route::get('/businesses/current/receipts/{receipt}/print', [
        ReceiptController::class,
        'print',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'subscription.capability:receipts',
        'permission:receipts.print',
    ]);

    Route::get('/businesses/current/receipts/{receipt}/pdf', [
        ReceiptController::class,
        'pdf',
    ])->middleware([
        'business.context',
        'subscription',
        'branch.context',
        'subscription.capability:receipts',
        'permission:receipts.print',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Current Business Subscription
    |--------------------------------------------------------------------------
    */

    Route::get('/businesses/current/subscription', [
        SubscriptionController::class,
        'current',
    ])->middleware('business.context');

    Route::post('/businesses/current/subscription/checkout', [
        SubscriptionController::class,
        'checkout',
    ])->middleware([
        'business.context',
        'permission:subscription.manage',
    ]);

    Route::get('/businesses/current/subscription/checkout-recoveries', [
        SubscriptionCheckoutRecoveryController::class,
        'index',
    ])->middleware([
        'business.context',
        'permission:subscription.manage',
    ]);

    Route::post('/businesses/current/subscription/payment-verification', [
        SubscriptionPaymentVerificationController::class,
        'verify',
    ])->middleware([
        'business.context',
        'permission:subscription.manage',
    ]);

    Route::put('/businesses/current/subscription/auto-renew', [
        SubscriptionController::class,
        'autoRenew',
    ])->middleware([
        'business.context',
        'permission:subscription.manage',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Catalog Categories
    |--------------------------------------------------------------------------
    */

    Route::get('/businesses/current/catalog/categories', [
        CategoryController::class,
        'index',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:categories.view',
    ]);

    Route::post('/businesses/current/catalog/categories', [
        CategoryController::class,
        'store',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:categories.create',
    ]);

    Route::get('/businesses/current/catalog/categories/{category}', [
        CategoryController::class,
        'show',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:categories.view',
    ]);

    Route::put('/businesses/current/catalog/categories/{category}', [
        CategoryController::class,
        'update',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:categories.update',
    ]);

    Route::delete('/businesses/current/catalog/categories/{category}', [
        CategoryController::class,
        'destroy',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:categories.delete',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Service Management
    |--------------------------------------------------------------------------
    */

    Route::get('/businesses/current/services', [
        ServiceController::class,
        'index',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:services.view',
    ]);

    Route::post('/businesses/current/services', [
        ServiceController::class,
        'store',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:services.create',
    ]);

    Route::get('/businesses/current/services/{service}', [
        ServiceController::class,
        'show',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:services.view',
    ]);

    Route::put('/businesses/current/services/{service}', [
        ServiceController::class,
        'update',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:services.update',
    ]);

    Route::delete('/businesses/current/services/{service}', [
        ServiceController::class,
        'destroy',
    ])->middleware([
        'business.context',
        'subscription',
        'permission:services.delete',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Expenses
    |--------------------------------------------------------------------------
    */

    Route::middleware(['business.context', 'subscription'])->group(function () {
        Route::get('/businesses/current/expenses', [
            ExpenseController::class,
            'index',
        ])->middleware([
            'branch.context',
            'permission:expenses.view',
        ]);

        Route::get('/businesses/current/expenses/categories', [
            ExpenseController::class,
            'categories',
        ])->middleware('permission:expenses.view');

        Route::get('/businesses/current/expenses/summary', [
            ExpenseController::class,
            'summary',
        ])->middleware([
            'branch.context',
            'permission:expenses.view',
        ]);

        Route::post('/businesses/current/expenses/categories', [
            ExpenseController::class,
            'storeCategory',
        ])->middleware('permission:expenses.create');

        Route::post('/businesses/current/expenses', [
            ExpenseController::class,
            'store',
        ])->middleware([
            'branch.context',
            'permission:expenses.create',
        ]);

        Route::put('/businesses/current/expenses/{expense}', [
            ExpenseController::class,
            'update',
        ])->middleware([
            'branch.context',
            'permission:expenses.update',
        ]);

        Route::delete('/businesses/current/expenses/{expense}', [
            ExpenseController::class,
            'destroy',
        ])->middleware([
            'branch.context',
            'permission:expenses.delete',
        ]);
    });

    /*
    |--------------------------------------------------------------------------
    | Credit / Receivables
    |--------------------------------------------------------------------------
    */

    Route::middleware(['business.context', 'subscription'])->group(function () {
        Route::get('/businesses/current/credits', [
            CreditController::class,
            'index',
        ])->middleware([
            'branch.context',
            'permission:credits.view',
        ]);

        Route::get('/businesses/current/credits/{credit}', [
            CreditController::class,
            'show',
        ])->middleware([
            'branch.context',
            'permission:credits.view',
        ]);

        Route::post('/businesses/current/credits/{credit}/payments', [
            CreditController::class,
            'recordPayment',
        ])->middleware([
            'branch.context',
            'permission:credits.update',
        ]);
    });


});

/*
|--------------------------------------------------------------------------
| Paystack Webhooks
|--------------------------------------------------------------------------
|
| Paystack must be able to reach this endpoint without MerchantOS
| authentication.
|
*/

Route::post('/webhooks/paystack', [
    PaystackWebhookController::class,
    'handle',
])->middleware('throttle:paystack-webhook');

require __DIR__.'/founder.php';
