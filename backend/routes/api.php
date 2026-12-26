<?php

use App\Http\Controllers\AdministrationController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BankController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\InstallmentController;
use App\Http\Controllers\InstrumentController;
use App\Http\Controllers\LocalizationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OwnerController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\TreasuryController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\ReportingController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| /api/v1 — same contract as the previous DRF backend.
| RBAC matrix (docs/ARCHITECTURE.md §3) is expressed in the route groups:
|   role:admin                → users module
|   role:admin,manager        → catalog/stock/supplier/purchase writes
|   any authenticated         → reads; customers & sales POST (employees too)
*/

Route::prefix('v1')->group(function () {

    // --- auth ---
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    // Refresh was unthrottled: a stolen refresh token could be exercised in a
    // tight loop, and the endpoint is an oracle for guessing valid tokens.
    Route::post('auth/refresh', [AuthController::class, 'refresh'])->middleware('throttle:30,1');
    Route::post('auth/logout', [AuthController::class, 'logout'])->middleware('throttle:30,1');
    // Second login step when two-factor login is on.
    Route::post('auth/two-factor-challenge', [AuthController::class, 'twoFactorChallenge'])->middleware('throttle:10,1');
    // Public password-reset flow. Tight throttle: these are unauthenticated and
    // a target for abuse (enumeration, token guessing).
    Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

    // Public customer portal: view a shared sale by its unguessable token,
    // and pay it online through the configured gateway (sandbox by default).
    Route::get('portal/sales/{token}', [\App\Http\Controllers\PortalController::class, 'sale'])
        ->middleware('throttle:60,1');
    Route::post('portal/sales/{token}/pay', [\App\Http\Controllers\PortalController::class, 'pay'])
        ->middleware('throttle:20,1');
    // The customer answers a quote: accept and sign, or refuse.
    Route::post('portal/sales/{token}/accept', [\App\Http\Controllers\PortalController::class, 'accept'])
        ->middleware('throttle:10,1');
    Route::post('portal/sales/{token}/refuse', [\App\Http\Controllers\PortalController::class, 'refuse'])
        ->middleware('throttle:10,1');
    Route::get('portal/sales/{token}/pdf', [\App\Http\Controllers\PortalController::class, 'pdf'])
        ->middleware('throttle:20,1');
    Route::get('portal/pay/{payToken}', [\App\Http\Controllers\PortalController::class, 'payIntent'])
        ->middleware('throttle:60,1');
    Route::post('portal/pay/{payToken}/confirm', [\App\Http\Controllers\PortalController::class, 'confirmPay'])
        ->middleware('throttle:20,1');

    /*
    | `active` runs on every authenticated request: deactivating an account has
    | to revoke access immediately, not whenever the current token happens to
    | expire. `throttle:api` is a blanket ceiling so no endpoint is unbounded.
    */
    Route::middleware(['auth:api', 'active', 'throttle:api', 'module.access'])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        // Self-service profile edit (name, email). Role/active stay admin-only.
        Route::match(['put', 'patch'], 'auth/profile', [AuthController::class, 'updateProfile'])
            ->middleware('throttle:20,1');
        // Brute-forcing current_password was previously unbounded.
        Route::post('auth/change-password', [AuthController::class, 'changePassword'])
            ->middleware('throttle:10,1');
        Route::get('auth/two-factor', [\App\Http\Controllers\TwoFactorController::class, 'status']);
        Route::middleware('throttle:10,1')->group(function () {
            Route::post('auth/two-factor/setup', [\App\Http\Controllers\TwoFactorController::class, 'setup']);
            Route::post('auth/two-factor/confirm', [\App\Http\Controllers\TwoFactorController::class, 'confirm']);
            Route::post('auth/two-factor/recovery-codes', [\App\Http\Controllers\TwoFactorController::class, 'recoveryCodes']);
            Route::post('auth/two-factor/disable', [\App\Http\Controllers\TwoFactorController::class, 'disable']);
        });

        // --- catalog & stock: everyone reads, managers/admins write ---
        Route::get('categories', [CategoryController::class, 'index']);
        Route::get('categories/{category}', [CategoryController::class, 'show']);
        Route::get('products', [ProductController::class, 'index']);
        Route::get('products/lookup', [\App\Http\Controllers\BarcodeController::class, 'lookup']);
        Route::get('products/labels', [\App\Http\Controllers\BarcodeController::class, 'labels'])->middleware('role:admin,manager');
        Route::get('products/pricing', [ProductController::class, 'pricing']);
        Route::get('products/{product}/image', [ProductController::class, 'image']);
        Route::get('products/{product}', [ProductController::class, 'show']);
        Route::get('stock/movements', [StockMovementController::class, 'index']);
        Route::get('stock/movements/{movement}', [StockMovementController::class, 'show']);

        // --- warehouse operations: anyone prepares; managers decide about rejects ---
        Route::get('stock-tasks', [\App\Http\Controllers\StockTaskController::class, 'index']);
        Route::get('stock-tasks/rejects', [\App\Http\Controllers\StockTaskController::class, 'rejects']);
        Route::post('stock-tasks/{task}/complete', [\App\Http\Controllers\StockTaskController::class, 'complete']);
        Route::post('stock-tasks/rejects/{line}/settle', [\App\Http\Controllers\StockTaskController::class, 'settle'])->middleware('role:admin,manager');

        // --- warehouses: everyone reads; managers/admins manage & transfer ---
        Route::get('warehouses', [\App\Http\Controllers\WarehouseController::class, 'index']);
        Route::get('warehouses/stock', [\App\Http\Controllers\WarehouseController::class, 'stock']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('warehouses', [\App\Http\Controllers\WarehouseController::class, 'store']);
            Route::match(['put', 'patch'], 'warehouses/{warehouse}', [\App\Http\Controllers\WarehouseController::class, 'update']);
            Route::post('warehouses/transfer', [\App\Http\Controllers\WarehouseController::class, 'transfer']);
        });

        Route::middleware('role:admin,manager')->group(function () {
            Route::post('categories', [CategoryController::class, 'store']);
            Route::match(['put', 'patch'], 'categories/{category}', [CategoryController::class, 'update']);
            Route::delete('categories/{category}', [CategoryController::class, 'destroy']);
            Route::post('products', [ProductController::class, 'store']);
            Route::post('products/barcodes', [\App\Http\Controllers\BarcodeController::class, 'generate']);
            Route::match(['put', 'patch'], 'products/{product}', [ProductController::class, 'update']);
            Route::delete('products/{product}', [ProductController::class, 'destroy']);
            Route::post('products/{product}/image', [ProductController::class, 'storeImage']);
            Route::delete('products/{product}/image', [ProductController::class, 'destroyImage']);
            Route::post('stock/movements', [StockMovementController::class, 'store']);
        });

        // --- customers: everyone reads & creates; managers/admins modify ---
        Route::get('customers', [CustomerController::class, 'index']);
        Route::post('customers', [CustomerController::class, 'store']);
        Route::get('customers/{id}/history', [CustomerController::class, 'history']);
        Route::get('customers/{id}', [CustomerController::class, 'showById']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::match(['put', 'patch'], 'customers/{id}', [CustomerController::class, 'updateById']);
            Route::delete('customers/{id}', [CustomerController::class, 'destroyById']);
        });

        // --- suppliers: everyone reads; managers/admins write ---
        Route::get('suppliers', [SupplierController::class, 'index']);
        Route::get('suppliers/{id}/history', [SupplierController::class, 'history']);
        Route::get('suppliers/{id}', [SupplierController::class, 'showById']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('suppliers', [SupplierController::class, 'store']);
            Route::match(['put', 'patch'], 'suppliers/{id}', [SupplierController::class, 'updateById']);
            Route::delete('suppliers/{id}', [SupplierController::class, 'destroyById']);
        });

        // --- purchases: everyone reads; managers/admins write ---
        Route::get('purchases', [PurchaseOrderController::class, 'index']);
        Route::get('purchases/{purchase}', [PurchaseOrderController::class, 'show']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('purchases', [PurchaseOrderController::class, 'store']);
            Route::match(['put', 'patch'], 'purchases/{purchase}', [PurchaseOrderController::class, 'update']);
            Route::delete('purchases/{purchase}', [PurchaseOrderController::class, 'destroy']);
            Route::patch('purchases/{purchase}/expected', [PurchaseOrderController::class, 'expected']);
            Route::post('purchases/{purchase}/confirm', [PurchaseOrderController::class, 'confirm']);
            Route::post('purchases/{purchase}/receive', [PurchaseOrderController::class, 'receive']);
            Route::post('purchases/{purchase}/close', [PurchaseOrderController::class, 'close']);
            Route::post('purchases/{purchase}/cancel', [PurchaseOrderController::class, 'cancel']);
        });
        // Hierarchical approval of large orders: admin only.
        Route::middleware('role:admin')->group(function () {
            Route::post('purchases/{purchase}/approve', [PurchaseOrderController::class, 'approve']);
            Route::post('purchases/{purchase}/reject', [PurchaseOrderController::class, 'reject']);
        });

        // --- vendor bills (3-way match): managers/admins record and clear ---
        Route::middleware('feature:vendor_bills')->group(function () {
            // Imports: customs declaration and landed cost of a received order.
            Route::middleware('role:admin,manager')->prefix('import-files')->controller(\App\Http\Controllers\ImportFileController::class)->group(function () {
                Route::get('/', 'index');
                Route::get('candidates', 'candidates');
                Route::post('/', 'store');
                Route::get('{importFile}', 'show');
                Route::match(['put', 'patch'], '{importFile}', 'update');
                Route::delete('{importFile}', 'destroy');
                Route::post('{importFile}/validate', 'confirm');
                Route::post('{importFile}/pay-customs', 'payCustoms');
            });
            Route::get('vendor-bills', [\App\Http\Controllers\VendorBillController::class, 'index']);
            Route::get('vendor-bills/{vendorBill}', [\App\Http\Controllers\VendorBillController::class, 'show']);
            Route::middleware('role:admin,manager')->group(function () {
                Route::post('vendor-bills', [\App\Http\Controllers\VendorBillController::class, 'store']);
                Route::post('vendor-bills/{vendorBill}/approve', [\App\Http\Controllers\VendorBillController::class, 'approve']);
            });
        });

        // --- CRM: whole sales team works leads; deletion manager/admin ---
        Route::get('leads', [\App\Http\Controllers\LeadController::class, 'index']);
        Route::post('leads', [\App\Http\Controllers\LeadController::class, 'store']);
        Route::get('leads/{lead}', [\App\Http\Controllers\LeadController::class, 'show']);
        Route::match(['put', 'patch'], 'leads/{lead}', [\App\Http\Controllers\LeadController::class, 'update']);
        Route::post('leads/{lead}/activities', [\App\Http\Controllers\LeadController::class, 'addActivity']);
        Route::post('leads/{lead}/convert', [\App\Http\Controllers\LeadController::class, 'convert']);
        Route::delete('leads/{lead}', [\App\Http\Controllers\LeadController::class, 'destroy'])
            ->middleware('role:admin,manager');

        // --- sales: everyone reads & creates/confirms (employees sell) ---
        Route::get('sales', [SaleController::class, 'index']);
        Route::post('sales', [SaleController::class, 'store']);
        Route::get('sales/agents', [SaleController::class, 'agents']);
        Route::get('sales/{sale}', [SaleController::class, 'show']);
        Route::delete('sales/{sale}', [SaleController::class, 'destroy']);
        Route::post('sales/{sale}/confirm', [SaleController::class, 'confirm']);
        Route::post('sales/{sale}/cancel', [SaleController::class, 'cancel']);
        Route::get('sales/{sale}/deliveries', [SaleController::class, 'deliveries']);
        Route::post('sales/{sale}/close-remainder', [SaleController::class, 'closeRemainder'])->middleware('role:admin,manager');
        Route::match(['get', 'post'], 'sales/{sale}/invoice', [SaleController::class, 'invoice']);
        Route::post('sales/{sale}/share', [SaleController::class, 'share']);
        Route::get('sales/{sale}/quote', [SaleController::class, 'quotePdf']);
        Route::post('sales/{sale}/email', [SaleController::class, 'email'])->middleware('throttle:20,1');

        // --- point of sale: cashiers (any authenticated) run the till ---
        Route::get('pos/session', [\App\Http\Controllers\PosController::class, 'session']);
        Route::post('pos/session/open', [\App\Http\Controllers\PosController::class, 'open']);
        Route::post('pos/session/{session}/close', [\App\Http\Controllers\PosController::class, 'close']);
        Route::get('pos/orders', [\App\Http\Controllers\PosController::class, 'index']);
        Route::post('pos/orders', [\App\Http\Controllers\PosController::class, 'checkout']);
        Route::get('pos/orders/{order}', [\App\Http\Controllers\PosController::class, 'show']);
        // Register journal (décret 2019-1126): cashiers print and copy their tickets, managers do the rest.
        $reg = \App\Http\Controllers\PosRegisterController::class;
        Route::get('pos/tickets', [$reg, 'tickets']);
        Route::post('pos/tickets/{ticket}/print', [$reg, 'printTicket']);
        Route::post('pos/tickets/{ticket}/copy', [$reg, 'copy']);
        Route::middleware('role:admin,manager')->group(function () use ($reg) {
            Route::post('pos/orders/{order}/refund', [$reg, 'refund']);
            Route::get('pos/register', [$reg, 'status']);
            Route::get('pos/closures', [$reg, 'closures']);
            Route::post('pos/closures', [$reg, 'close']);
            Route::get('pos/closures/{closure}/pdf', [$reg, 'closurePdf']);
            Route::get('pos/journal/verify', [$reg, 'verify']);
            Route::get('pos/journal/export', [$reg, 'export']);
            Route::get('pos/incidents', [$reg, 'incidents']);
            Route::post('pos/incidents', [$reg, 'storeIncident']);
            Route::patch('pos/incidents/{incident}', [$reg, 'updateIncident']);
        });

        // --- pricelists & discounts: everyone reads and resolves prices;
        //     managers/admins manage the lists and rules ---
        Route::middleware('feature:pricelists')->group(function () {
            Route::get('pricing/resolve', [\App\Http\Controllers\PricelistController::class, 'resolve']);
            Route::get('pricelists', [\App\Http\Controllers\PricelistController::class, 'index']);
            Route::get('pricelists/{pricelist}', [\App\Http\Controllers\PricelistController::class, 'show']);
            Route::middleware('role:admin,manager')->group(function () {
                Route::post('pricelists', [\App\Http\Controllers\PricelistController::class, 'store']);
                Route::match(['put', 'patch'], 'pricelists/{pricelist}', [\App\Http\Controllers\PricelistController::class, 'update']);
                Route::delete('pricelists/{pricelist}', [\App\Http\Controllers\PricelistController::class, 'destroy']);
                Route::post('pricelists/{pricelist}/rules', [\App\Http\Controllers\PricelistController::class, 'addRule']);
                Route::delete('pricelist-rules/{rule}', [\App\Http\Controllers\PricelistController::class, 'removeRule']);
            });
        });

        // --- sales returns / credit notes: everyone reads; managers/admins issue ---
        Route::get('credit-notes', [\App\Http\Controllers\CreditNoteController::class, 'index']);
        Route::get('credit-notes/{creditNote}', [\App\Http\Controllers\CreditNoteController::class, 'show']);
        Route::get('sales/{sale}/returnable', [\App\Http\Controllers\CreditNoteController::class, 'returnable']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('sales/{sale}/credit-notes', [\App\Http\Controllers\CreditNoteController::class, 'store']);
        });

        // --- lot / batch & expiry tracking: everyone reads; managers/admins move ---
        Route::get('lots', [\App\Http\Controllers\LotController::class, 'index']);
        Route::get('lots/alerts', [\App\Http\Controllers\LotController::class, 'alerts']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('lots', [\App\Http\Controllers\LotController::class, 'store']);
            Route::post('lots/consume', [\App\Http\Controllers\LotController::class, 'consume']);
        });

        // --- reordering rules / auto-replenishment: managers/admins ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('reorder-rules', [\App\Http\Controllers\ReorderController::class, 'index']);
            Route::post('reorder-rules', [\App\Http\Controllers\ReorderController::class, 'store']);
            Route::match(['put', 'patch'], 'reorder-rules/{reorderRule}', [\App\Http\Controllers\ReorderController::class, 'update']);
            Route::delete('reorder-rules/{reorderRule}', [\App\Http\Controllers\ReorderController::class, 'destroy']);
            Route::get('reorder-suggestions', [\App\Http\Controllers\ReorderController::class, 'suggestions']);
            Route::post('reorder-run', [\App\Http\Controllers\ReorderController::class, 'run']);
        });

        // --- currencies & exchange rates: everyone reads/converts; admins configure ---
        Route::get('currencies', [\App\Http\Controllers\CurrencyController::class, 'index']);
        Route::get('currencies/convert', [\App\Http\Controllers\CurrencyController::class, 'convert']);
        Route::get('currencies/{currency}/rates', [\App\Http\Controllers\CurrencyController::class, 'rates']);
        Route::middleware('role:admin')->group(function () {
            Route::post('currencies', [\App\Http\Controllers\CurrencyController::class, 'store']);
            Route::match(['put', 'patch'], 'currencies/{currency}', [\App\Http\Controllers\CurrencyController::class, 'update']);
            Route::post('currencies/{currency}/rates', [\App\Http\Controllers\CurrencyController::class, 'setRate']);
        });

        // --- BI / report builder: managers/admins ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('bi/run', [\App\Http\Controllers\BiController::class, 'run']);
            Route::get('bi/reports', [\App\Http\Controllers\BiController::class, 'index']);
            Route::post('bi/reports', [\App\Http\Controllers\BiController::class, 'store']);
            Route::get('bi/reports/{report}/run', [\App\Http\Controllers\BiController::class, 'runSaved']);
            Route::delete('bi/reports/{report}', [\App\Http\Controllers\BiController::class, 'destroy']);
        });

        // --- shipping / delivery orders: everyone reads & creates; managers/admins move ---
        Route::get('shipments', [\App\Http\Controllers\ShipmentController::class, 'index']);
        Route::get('shipments/{shipment}', [\App\Http\Controllers\ShipmentController::class, 'show']);
        Route::get('shipments/{shipment}/note', [\App\Http\Controllers\ShipmentController::class, 'note']);
        Route::get('shipments/{shipment}/picking', [\App\Http\Controllers\ShipmentController::class, 'picking']);
        Route::post('shipments', [\App\Http\Controllers\ShipmentController::class, 'store']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('shipments/{shipment}/ship', [\App\Http\Controllers\ShipmentController::class, 'ship']);
            Route::post('shipments/{shipment}/deliver', [\App\Http\Controllers\ShipmentController::class, 'deliver']);
            Route::post('shipments/{shipment}/cancel', [\App\Http\Controllers\ShipmentController::class, 'cancel']);
        });

        // --- marketing campaigns (email/SMS, stubbed sender): managers/admins ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('campaigns', [\App\Http\Controllers\MarketingController::class, 'index']);
            Route::get('campaigns/{campaign}', [\App\Http\Controllers\MarketingController::class, 'show']);
            Route::post('campaigns', [\App\Http\Controllers\MarketingController::class, 'store']);
            Route::post('campaigns/{campaign}/send', [\App\Http\Controllers\MarketingController::class, 'send']);
        });

        // --- subscriptions / recurring billing: managers/admins ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('subscriptions', [\App\Http\Controllers\SubscriptionController::class, 'index']);
            Route::get('subscriptions/{subscription}', [\App\Http\Controllers\SubscriptionController::class, 'show']);
            Route::post('subscriptions', [\App\Http\Controllers\SubscriptionController::class, 'store']);
            Route::post('subscriptions/run-billing', [\App\Http\Controllers\SubscriptionController::class, 'runBilling']);
            Route::post('subscriptions/{subscription}/status/{status}', [\App\Http\Controllers\SubscriptionController::class, 'setStatus'])
                ->whereIn('status', ['active', 'paused', 'cancelled']);
        });

        // --- helpdesk: support tickets. Anyone reads/creates/replies; managers assign & change status ---
        Route::get('tickets', [\App\Http\Controllers\HelpdeskController::class, 'index']);
        Route::get('tickets/{ticket}', [\App\Http\Controllers\HelpdeskController::class, 'show']);
        Route::post('tickets', [\App\Http\Controllers\HelpdeskController::class, 'store']);
        Route::post('tickets/{ticket}/reply', [\App\Http\Controllers\HelpdeskController::class, 'reply']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('tickets/{ticket}/assign', [\App\Http\Controllers\HelpdeskController::class, 'assign']);
            Route::post('tickets/{ticket}/status/{status}', [\App\Http\Controllers\HelpdeskController::class, 'transition'])
                ->whereIn('status', ['open', 'in_progress', 'resolved', 'closed']);
        });

        // --- remarks and complaints ---
        Route::middleware('feature:remarks')->controller(\App\Http\Controllers\RemarkController::class)->prefix('remarks')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('subjects', 'subjects');
            Route::get('people', 'people')->middleware('role:admin,manager');
            Route::get('pdf', 'pdf');
            Route::patch('{remark}', 'update')->whereNumber('remark');
            Route::post('{remark}/status', 'status')->whereNumber('remark');
            Route::delete('{remark}', 'destroy')->whereNumber('remark');
        });

        // --- purchase requests: anyone asks, managers decide ---
        Route::controller(\App\Http\Controllers\PurchaseRequestController::class)->prefix('purchase-requests')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::post('{purchaseRequest}/cancel', 'cancel');
            Route::get('{purchaseRequest}/pdf', 'pdf');
            Route::middleware('role:admin,manager')->group(function () {
                Route::post('{purchaseRequest}/decide', 'decide');
                Route::post('{purchaseRequest}/order', 'order');
                Route::post('{purchaseRequest}/rfq', 'rfq');
            });
        });
        Route::middleware('role:admin,manager')->controller(\App\Http\Controllers\SupplierReturnController::class)->prefix('supplier-returns')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('orders', 'orders');
            Route::patch('{supplierReturn}', 'update');
            Route::get('{supplierReturn}/pdf', 'pdf');
        });

        // --- maintenance: everyone sees equipment and reports breakdowns; managers run the rest ---
        Route::middleware('feature:maintenance')->group(function () {
            $m = \App\Http\Controllers\MaintenanceController::class;
            Route::get('equipment', [$m, 'equipment']);
            Route::get('equipment/{equipment}', [$m, 'showEquipment']);
            Route::get('maintenance', [$m, 'index']);
            Route::post('maintenance', [$m, 'store']);
            Route::post('maintenance/{maintenance}/start', [$m, 'start']);
            Route::post('maintenance/{maintenance}/finish', [$m, 'finish']);
            Route::middleware('role:admin,manager')->group(function () use ($m) {
                Route::post('equipment', [$m, 'storeEquipment']);
                Route::patch('equipment/{equipment}', [$m, 'updateEquipment']);
                Route::post('equipment/{equipment}/retire', [$m, 'retire']);
                Route::post('equipment/{equipment}/plans', [$m, 'storePlan']);
                Route::patch('maintenance/plans/{plan}', [$m, 'updatePlan']);
                Route::get('maintenance/options', [$m, 'options']);
                Route::post('maintenance/{maintenance}/assign', [$m, 'assign']);
                Route::post('maintenance/{maintenance}/cancel', [$m, 'cancel']);
                Route::post('maintenance/{maintenance}/costs', [$m, 'addCost']);
                Route::delete('maintenance/costs/{cost}', [$m, 'removeCost']);
            });
        });

        // --- procurement: RFQ & vendor bids. Managers/admins only ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('rfqs', [\App\Http\Controllers\RfqController::class, 'index']);
            Route::get('rfqs/{rfq}', [\App\Http\Controllers\RfqController::class, 'show']);
            Route::get('rfqs/{rfq}/comparison', [\App\Http\Controllers\RfqController::class, 'compare']);
            Route::post('rfqs', [\App\Http\Controllers\RfqController::class, 'store']);
            Route::post('rfqs/{rfq}/bids', [\App\Http\Controllers\RfqController::class, 'submitBid']);
            Route::post('rfqs/{rfq}/award/{bid}', [\App\Http\Controllers\RfqController::class, 'award']);
        });

        // --- projects & timesheets: everyone reads and logs their time; managers manage projects ---
        Route::get('projects', [\App\Http\Controllers\ProjectController::class, 'index']);
        Route::get('projects/{project}', [\App\Http\Controllers\ProjectController::class, 'show']);
        Route::get('projects/{project}/summary', [\App\Http\Controllers\ProjectController::class, 'summary']);
        Route::get('projects/{project}/timesheets', [\App\Http\Controllers\ProjectController::class, 'timesheets']);
        Route::post('projects/{project}/timesheets', [\App\Http\Controllers\ProjectController::class, 'logTime']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('projects', [\App\Http\Controllers\ProjectController::class, 'store']);
            Route::post('projects/{project}/close', [\App\Http\Controllers\ProjectController::class, 'close']);
            Route::post('projects/{project}/tasks', [\App\Http\Controllers\ProjectController::class, 'addTask']);
        });

        // --- manufacturing: BOMs & work orders. Everyone reads; managers/admins manage ---
        Route::get('boms', [\App\Http\Controllers\ManufacturingController::class, 'bomIndex']);
        Route::get('boms/{bom}', [\App\Http\Controllers\ManufacturingController::class, 'bomShow']);
        Route::get('work-orders', [\App\Http\Controllers\ManufacturingController::class, 'woIndex']);
        Route::get('work-orders/{workOrder}', [\App\Http\Controllers\ManufacturingController::class, 'woShow']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('boms', [\App\Http\Controllers\ManufacturingController::class, 'bomStore']);
            Route::put('boms/{bom}', [\App\Http\Controllers\ManufacturingController::class, 'bomUpdate']);
            Route::patch('work-orders/{workOrder}', [\App\Http\Controllers\ManufacturingController::class, 'woUpdate']);
            Route::get('work-orders/{workOrder}/pdf', [\App\Http\Controllers\ManufacturingController::class, 'woPdf']);
            Route::post('work-orders/{workOrder}/produce', [\App\Http\Controllers\ManufacturingController::class, 'woProduce']);
            Route::post('work-orders/{workOrder}/steps/{index}', [\App\Http\Controllers\ManufacturingController::class, 'woStep'])->whereNumber('index');
            Route::get('production/needs', [\App\Http\Controllers\ManufacturingController::class, 'needs']);
            Route::get('production/options', [\App\Http\Controllers\ManufacturingController::class, 'options']);
            Route::get('production/report', [\App\Http\Controllers\ActivityReportController::class, 'production']);
            Route::post('work-orders', [\App\Http\Controllers\ManufacturingController::class, 'woStore']);
            Route::post('work-orders/{workOrder}/{action}', [\App\Http\Controllers\ManufacturingController::class, 'woAction'])
                ->whereIn('action', ['start', 'complete', 'close', 'cancel']);
        });

        // --- fixed assets & depreciation: everyone reads; managers/admins manage ---
        Route::get('assets', [\App\Http\Controllers\AssetController::class, 'index']);
        Route::get('assets/{asset}', [\App\Http\Controllers\AssetController::class, 'show']);
        Route::get('assets/{asset}/schedule', [\App\Http\Controllers\AssetController::class, 'schedule']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('assets', [\App\Http\Controllers\AssetController::class, 'store']);
            Route::post('assets/{asset}/depreciate', [\App\Http\Controllers\AssetController::class, 'depreciate']);
            Route::post('assets/{asset}/dispose', [\App\Http\Controllers\AssetController::class, 'dispose']);
        });

        // --- HR: attendance, leave, expense claims ---
        Route::prefix('hr')->group(function () {
            $hr = \App\Http\Controllers\HrController::class;
            // attendance & self-service creation: any authenticated employee
            Route::get('attendance', [$hr, 'attendance']);
            Route::post('attendance/clock-in', [$hr, 'clockIn']);
            Route::post('attendance/clock-out', [$hr, 'clockOut']);
            Route::get('leave', [$hr, 'leaveIndex']);
            Route::post('leave', [$hr, 'requestLeave']);
            Route::get('leave/balance', [$hr, 'leaveBalance']);
            Route::get('holidays', [\App\Http\Controllers\LabourLawController::class, 'holidays']);
            Route::get('expenses', [$hr, 'expenseIndex']);
            Route::post('expenses', [$hr, 'submitClaim']);
            // approvals: managers/admins only
            Route::middleware('role:admin,manager')->group(function () use ($hr) {
                Route::get('leave/overview', [$hr, 'leaveOverview']);
                Route::get('leave/{leaveRequest}/slip', [$hr, 'leaveSlip']);
                Route::post('leave/{leaveRequest}/{decision}', [$hr, 'decideLeave'])->whereIn('decision', ['approve', 'reject']);
                Route::post('expenses/{expenseClaim}/{decision}', [$hr, 'decideClaim'])->whereIn('decision', ['approve', 'reject', 'reimburse']);
                $ll = \App\Http\Controllers\LabourLawController::class;
                Route::post('holidays', [$ll, 'storeHoliday']);
                Route::match(['put', 'patch'], 'holidays/{holiday}', [$ll, 'updateHoliday']);
                Route::delete('holidays/{holiday}', [$ll, 'destroyHoliday']);
            });
        });

        // --- accounting: everyone reads; managers/admins write ---
        Route::get('accounting/accounts', [\App\Http\Controllers\AccountingController::class, 'accounts']);
        Route::get('accounting/entries', [\App\Http\Controllers\AccountingController::class, 'entries']);
        Route::get('accounting/entries/{entry}', [\App\Http\Controllers\AccountingController::class, 'showEntry']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('accounting/accounts', [\App\Http\Controllers\AccountingController::class, 'storeAccount']);
            Route::post('accounting/entries', [\App\Http\Controllers\AccountingController::class, 'storeEntry']);
            Route::get('accounting/trial-balance', [\App\Http\Controllers\AccountingController::class, 'trialBalance']);
            Route::get('accounting/income-statement', [\App\Http\Controllers\AccountingController::class, 'incomeStatement']);
        });

        /*
        |--------------------------------------------------------------------
        | Tunisia localization layer
        |--------------------------------------------------------------------
        | Same RBAC shape as the rest of the API: everyone reads, managers and
        | admins write. Anything that posts to the ledger (instrument
        | lifecycle, payments, matching) is manager/admin only — an employee
        | can look up a cheque but cannot clear or bounce one.
        */

        // --- localization settings: everyone reads, admins configure ---
        Route::get('localization/profile', [LocalizationController::class, 'profile']);
        Route::get('localization/journals', [LocalizationController::class, 'journals']);
        Route::get('localization/mappings', [LocalizationController::class, 'mappings']);
        Route::middleware('role:admin')->group(function () {
            Route::match(['put', 'patch'], 'localization/profile', [LocalizationController::class, 'updateProfile']);
            Route::post('localization/journals', [LocalizationController::class, 'storeJournal']);
            Route::match(['put', 'patch'], 'localization/mappings', [LocalizationController::class, 'updateMappings']);
            Route::post('localization/chart-template', [LocalizationController::class, 'applyChartTemplate']);
        });

        // --- banks & bank accounts ---
        Route::get('banks', [BankController::class, 'banks']);
        // Balances are treasury data: admins and managers only (as in the sidebar).
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('bank-accounts', [BankController::class, 'accounts']);
            Route::get('bank-accounts/{bankAccount}', [BankController::class, 'showAccount']);
        });
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('banks', [BankController::class, 'storeBank']);
            Route::match(['put', 'patch'], 'banks/{bank}', [BankController::class, 'updateBank']);
            Route::post('bank-accounts', [BankController::class, 'storeAccount']);
            Route::match(['put', 'patch'], 'bank-accounts/{bankAccount}', [BankController::class, 'updateAccount']);
        });

        // --- bank statement lines ---
        // Statement lines: admins and managers only.
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('bank-transactions', [BankController::class, 'transactions']);
            Route::get('bank-transactions/{bankTransaction}', [BankController::class, 'showTransaction']);
        });
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('bank-transactions', [BankController::class, 'storeTransaction']);
            Route::post('bank-transactions/import', [BankController::class, 'importTransactions']);
            Route::post('bank-transactions/preview', [BankController::class, 'previewImport']);
        });

        // --- reconciliation ---
        Route::get('reconciliation/report', [ReconciliationController::class, 'report'])
            ->middleware('role:admin,manager');
        // Reconciliation reads: admins and managers only.
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('reconciliation/pending', [ReconciliationController::class, 'pending']);
            Route::get('reconciliation/proposals', [ReconciliationController::class, 'proposals']);
            Route::post('reconciliation/proposals', [ReconciliationController::class, 'acceptProposals']);
            Route::get('reconciliation/{bankTransaction}/suggestions', [ReconciliationController::class, 'suggestions']);
        });
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('reconciliation/{bankTransaction}/match', [ReconciliationController::class, 'match']);
            Route::post('reconciliation/{bankTransaction}/dispute', [ReconciliationController::class, 'dispute']);
            Route::delete('reconciliation/matches/{match}', [ReconciliationController::class, 'unmatch']);
        });

        // --- banking tools: bordereaux, bank forms, transfer format ---
        Route::middleware('role:admin,manager')->group(function () {
            $bt = \App\Http\Controllers\BankingToolsController::class;
            Route::get('bank-accounts/{bankAccount}/tools', [$bt, 'settings']);
            Route::put('bank-accounts/{bankAccount}/print-layouts/{kind}', [$bt, 'updateLayout']);
            Route::get('bank-accounts/{bankAccount}/print-layouts/{kind}/test', [$bt, 'printTest']);
            Route::put('bank-accounts/{bankAccount}/transfer-format', [$bt, 'updateTransferFormat']);
            Route::get('bank-remittances', [$bt, 'remittances']);
            Route::get('bank-remittances/candidates', [$bt, 'candidates']);
            Route::post('bank-remittances', [$bt, 'storeRemittance']);
            Route::get('bank-remittances/{remittance}/pdf', [$bt, 'remittancePdf']);
            Route::get('instruments/{instrument}/print', [$bt, 'printInstrument']);
        });

        // --- cheques & effets de commerce (traites) ---
        // Cheques and traites: admins and managers only.
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('instruments', [InstrumentController::class, 'index']);
            Route::get('instruments/summary', [InstrumentController::class, 'summary']);
            Route::get('instruments/{instrument}', [InstrumentController::class, 'show']);
            Route::get('attachments/{attachment}', [InstrumentController::class, 'downloadAttachment']);
        });
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('instruments', [InstrumentController::class, 'store']);
            Route::match(['put', 'patch'], 'instruments/{instrument}', [InstrumentController::class, 'update']);
            Route::post('instruments/{instrument}/receive', [InstrumentController::class, 'receive']);
            Route::post('instruments/{instrument}/issue', [InstrumentController::class, 'issue']);
            Route::post('instruments/{instrument}/deposit', [InstrumentController::class, 'deposit']);
            Route::post('instruments/{instrument}/pending', [InstrumentController::class, 'markPending']);
            Route::post('instruments/{instrument}/clear', [InstrumentController::class, 'clear']);
            Route::post('instruments/{instrument}/bounce', [InstrumentController::class, 'bounce']);
            Route::post('instruments/{instrument}/settle', [InstrumentController::class, 'settle']);
            Route::post('instruments/{instrument}/cancel', [InstrumentController::class, 'cancel']);
            Route::post('instruments/{instrument}/attachments', [InstrumentController::class, 'attach']);
        });

        // --- installment plans (vente par facilités) ---
        // Instalment plans: admins and managers only. The customer credit check below stays open to sales staff.
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('installment-plans', [InstallmentController::class, 'index']);
            Route::get('installment-plans/{plan}', [InstallmentController::class, 'show']);
            Route::get('installment-plans/{plan}/history', [InstallmentController::class, 'history']);
            Route::get('installments/overdue', [InstallmentController::class, 'overdue']);
        });
        Route::get('customers/{customerId}/credit', [InstallmentController::class, 'customerCredit'])
            ->whereNumber('customerId');
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('installment-plans', [InstallmentController::class, 'store']);
            Route::post('installment-plans/{plan}/cancel', [InstallmentController::class, 'cancel']);
            Route::post('installments/{installment}/pay', [InstallmentController::class, 'pay']);
            Route::post('installments/refresh-overdue', [InstallmentController::class, 'refreshOverdue']);
        });

        // --- payments ---
        // Payments: admins and managers only.
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('payments', [PaymentController::class, 'index']);
            Route::get('payments/summary', [PaymentController::class, 'summary']);
            Route::get('payments/{payment}', [PaymentController::class, 'show']);
        });
        Route::post('payments', [PaymentController::class, 'store'])->middleware('role:admin,manager');

        // --- retenue à la source ---
        // Rates are read by anyone paying; the listing, export and
        // certificates are managers'; only admins change the rate table.
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('withholding-rates', [\App\Http\Controllers\WithholdingController::class, 'rates']);
            Route::get('withholdings', [\App\Http\Controllers\WithholdingController::class, 'index']);
            Route::get('withholdings/export', [\App\Http\Controllers\WithholdingController::class, 'export']);
            Route::get('payments/{payment}/certificate', [\App\Http\Controllers\WithholdingController::class, 'certificate']);
            Route::get('payments/{payment}/certificate/official', [\App\Http\Controllers\OfficialFormController::class, 'withholding']);
        });

        // --- cash payments from 5 000 TND (managers and admins) ---
        Route::get('cash-payments', [\App\Http\Controllers\CashPaymentController::class, 'index'])->middleware('role:admin,manager');

        // --- year-end filings: NCT statements, notes, liasse fiscale, RNE pack (managers and admins) ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('year-end', [\App\Http\Controllers\YearEndController::class, 'show']);
            Route::get('year-end/income-statement', [\App\Http\Controllers\YearEndController::class, 'incomeStatementPdf']);
            Route::get('year-end/notes', [\App\Http\Controllers\YearEndController::class, 'notes']);
            Route::put('year-end/notes', [\App\Http\Controllers\YearEndController::class, 'saveNote']);
            Route::get('year-end/notes/pdf', [\App\Http\Controllers\YearEndController::class, 'notesPdf']);
            Route::get('year-end/liasse', [\App\Http\Controllers\YearEndController::class, 'liasse']);
            Route::get('year-end/pack', [\App\Http\Controllers\YearEndController::class, 'pack']);
        });

        // --- physical inventory and livre d'inventaire (managers and admins) ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('inventory-counts', [\App\Http\Controllers\InventoryCountController::class, 'index']);
            Route::post('inventory-counts', [\App\Http\Controllers\InventoryCountController::class, 'store']);
            Route::get('inventory-counts/{count}', [\App\Http\Controllers\InventoryCountController::class, 'show']);
            Route::post('inventory-counts/{count}/lines', [\App\Http\Controllers\InventoryCountController::class, 'record']);
            Route::post('inventory-counts/{count}/validate', [\App\Http\Controllers\InventoryCountController::class, 'validateCount']);
            Route::post('inventory-counts/{count}/cancel', [\App\Http\Controllers\InventoryCountController::class, 'cancel']);
            Route::get('inventory-counts/{count}/sheet', [\App\Http\Controllers\InventoryCountController::class, 'sheet']);
            Route::get('inventory-book', [\App\Http\Controllers\InventoryCountController::class, 'book']);
        });

        // --- TEJ: retenue certificates on tej.finances.gov.tn (managers and admins) ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('tej', [\App\Http\Controllers\TejController::class, 'year']);
            Route::get('tej/{year}/{month}', [\App\Http\Controllers\TejController::class, 'month'])->whereNumber(['year', 'month']);
            Route::post('tej/declarations', [\App\Http\Controllers\TejController::class, 'store']);
            Route::get('tej/declarations/{declaration}/xml', [\App\Http\Controllers\TejController::class, 'download']);
            Route::post('tej/declarations/{declaration}/file', [\App\Http\Controllers\TejController::class, 'file']);
            Route::delete('tej/declarations/{declaration}', [\App\Http\Controllers\TejController::class, 'destroy']);
            Route::patch('payments/{payment}/tej-number', [\App\Http\Controllers\TejController::class, 'number']);
        });
        // --- calendrier fiscal & attestations ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('fiscal-calendar', [\App\Http\Controllers\FiscalCalendarController::class, 'index']);
            Route::get('fiscal-calendar/penalty', [\App\Http\Controllers\FiscalCalendarController::class, 'penalty']);
            Route::post('fiscal-calendar/{code}/{dueMonth}/done', [\App\Http\Controllers\FiscalCalendarController::class, 'markDone'])->where('dueMonth', '\d{4}-\d{2}');
            Route::delete('fiscal-calendar/{code}/{dueMonth}/done', [\App\Http\Controllers\FiscalCalendarController::class, 'undo'])->where('dueMonth', '\d{4}-\d{2}');
            Route::get('fiscal-obligations', [\App\Http\Controllers\FiscalCalendarController::class, 'obligations']);
            Route::get('fiscal-certificates', [\App\Http\Controllers\FiscalCalendarController::class, 'certificates']);
            Route::post('fiscal-certificates', [\App\Http\Controllers\FiscalCalendarController::class, 'storeCertificate']);
            Route::get('fiscal-certificates/{certificate}/file', [\App\Http\Controllers\FiscalCalendarController::class, 'downloadCertificate']);
            Route::delete('fiscal-certificates/{certificate}', [\App\Http\Controllers\FiscalCalendarController::class, 'destroyCertificate']);
        });
        Route::patch('fiscal-obligations/{obligation}', [\App\Http\Controllers\FiscalCalendarController::class, 'updateObligation'])->middleware('role:admin');

        // --- impôt sur les sociétés & acomptes provisionnels ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('corporate-tax/{year}', [\App\Http\Controllers\CorporateTaxController::class, 'show'])->whereNumber('year');
            Route::post('corporate-tax', [\App\Http\Controllers\CorporateTaxController::class, 'store']);
            Route::post('corporate-tax/returns/{return}/refresh', [\App\Http\Controllers\CorporateTaxController::class, 'refresh']);
            Route::post('corporate-tax/returns/{return}/lock', [\App\Http\Controllers\CorporateTaxController::class, 'lock']);
            Route::post('corporate-tax/returns/{return}/file', [\App\Http\Controllers\CorporateTaxController::class, 'file']);
            Route::post('corporate-tax/returns/{return}/pay', [\App\Http\Controllers\CorporateTaxController::class, 'pay']);
            Route::get('corporate-tax/returns/{return}/pdf', [\App\Http\Controllers\CorporateTaxController::class, 'pdf']);
            Route::get('corporate-tax/returns/{return}/official', [\App\Http\Controllers\OfficialFormController::class, 'corporateTax']);
            Route::get('corporate-tax/installments/{installment}/official', [\App\Http\Controllers\OfficialFormController::class, 'installment']);
            Route::post('corporate-tax/installments', [\App\Http\Controllers\CorporateTaxController::class, 'generateInstallments']);
            Route::post('corporate-tax/installments/{installment}/pay', [\App\Http\Controllers\CorporateTaxController::class, 'payInstallment']);
        });

        // --- déclarations sociales (CNSS, déclaration de l'employeur) ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('cnss-declarations', [\App\Http\Controllers\PayrollDeclarationController::class, 'cnssIndex']);
            Route::post('cnss-declarations', [\App\Http\Controllers\PayrollDeclarationController::class, 'cnssStore']);
            Route::post('cnss-declarations/{declaration}/refresh', [\App\Http\Controllers\PayrollDeclarationController::class, 'cnssRefresh']);
            Route::post('cnss-declarations/{declaration}/file', [\App\Http\Controllers\PayrollDeclarationController::class, 'cnssFileAction']);
            Route::post('cnss-declarations/{declaration}/pay', [\App\Http\Controllers\PayrollDeclarationController::class, 'cnssPay']);
            Route::get('cnss-declarations/{declaration}/download', [\App\Http\Controllers\PayrollDeclarationController::class, 'cnssDownload']);
            Route::get('employer-declaration/{year}', [\App\Http\Controllers\PayrollDeclarationController::class, 'employer'])->whereNumber('year');
            Route::get('employer-declaration/{year}/files', [\App\Http\Controllers\PayrollDeclarationController::class, 'employerFiles'])->whereNumber('year');
            Route::get('employer-declaration/{year}/certificates/{employee}', [\App\Http\Controllers\PayrollDeclarationController::class, 'certificate'])->whereNumber('year');
            Route::get('employer-declaration/{year}/certificates/{employee}/official', [\App\Http\Controllers\OfficialFormController::class, 'salary'])->whereNumber('year');
            Route::get('employer-declaration/{year}/official', [\App\Http\Controllers\OfficialFormController::class, 'employer'])->whereNumber('year');
        });

        // --- recouvrement (credit control & collections) ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('collections/aging', [\App\Http\Controllers\CollectionController::class, 'aging']);
            Route::get('collections/customers/{customer}', [\App\Http\Controllers\CollectionController::class, 'customerStatus']);
            Route::post('collections/plans/{plan}/interest', [\App\Http\Controllers\CollectionController::class, 'chargeInterest']);
            Route::get('collections/interest-notes/{charge}/pdf', [\App\Http\Controllers\CollectionController::class, 'debitNote']);
            Route::get('collections/dunning', [\App\Http\Controllers\CollectionController::class, 'dunning']);
            Route::post('collections/customers/{customer}/reminders', [\App\Http\Controllers\CollectionController::class, 'createReminder']);
            Route::post('collections/reminders/{reminder}/send', [\App\Http\Controllers\CollectionController::class, 'sendReminder']);
            Route::get('collections/reminders/{reminder}/letter', [\App\Http\Controllers\CollectionController::class, 'reminderLetter']);
            Route::post('collections/customers/{customer}/doubtful', [\App\Http\Controllers\CollectionController::class, 'markDoubtful']);
            Route::post('collections/customers/{customer}/provision', [\App\Http\Controllers\CollectionController::class, 'setProvision']);
            Route::post('collections/customers/{customer}/write-off', [\App\Http\Controllers\CollectionController::class, 'writeOff']);
            Route::get('collections/bounced', [\App\Http\Controllers\CollectionController::class, 'bounced']);
            Route::post('collections/instruments/{instrument}/followup', [\App\Http\Controllers\CollectionController::class, 'followup']);
        });

        // --- crédits bancaires: emprunts, leasing, escompte ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('loans', [\App\Http\Controllers\LoanController::class, 'index']);
            Route::post('loans/preview', [\App\Http\Controllers\LoanController::class, 'preview']);
            Route::post('loans', [\App\Http\Controllers\LoanController::class, 'store']);
            Route::get('loans/{loan}', [\App\Http\Controllers\LoanController::class, 'show']);
            Route::patch('loans/{loan}', [\App\Http\Controllers\LoanController::class, 'update']);
            Route::post('loans/{loan}/activate', [\App\Http\Controllers\LoanController::class, 'activate']);
            Route::post('loans/{loan}/repayment-quote', [\App\Http\Controllers\LoanController::class, 'repaymentQuote']);
            Route::post('loans/{loan}/repay', [\App\Http\Controllers\LoanController::class, 'repay']);
            Route::post('loan-installments/{installment}/pay', [\App\Http\Controllers\LoanController::class, 'pay']);
            Route::post('instruments/{instrument}/discount', [\App\Http\Controllers\LoanController::class, 'discount']);
        });

        // --- budgets, charges et produits constatés d'avance ---
        Route::middleware('role:admin,manager')->group(function () {
            $bg = \App\Http\Controllers\BudgetController::class;
            Route::get('budgets', [$bg, 'index']);
            Route::post('budgets', [$bg, 'store']);
            Route::get('budgets/{budget}', [$bg, 'show']);
            Route::put('budgets/{budget}', [$bg, 'update']);
            Route::delete('budgets/{budget}', [$bg, 'destroy']);
            Route::get('budgets/{budget}/previous-year', [$bg, 'previousYear']);
            Route::post('budgets/{budget}/approve', [$bg, 'approve'])->middleware('role:admin');
            Route::post('budgets/{budget}/reopen', [$bg, 'reopen'])->middleware('role:admin');

            $df = \App\Http\Controllers\DeferralController::class;
            Route::get('deferrals', [$df, 'index']);
            Route::post('deferrals', [$df, 'store']);
            Route::post('deferrals/preview', [$df, 'preview']);
            Route::post('deferrals/post-due', [$df, 'postDue']);
            Route::post('deferrals/{deferral}/stop', [$df, 'stop']);
            Route::get('delivery-cutoffs/preview', [$df, 'cutoffPreview']);
            Route::post('delivery-cutoffs', [$df, 'cutoffStore']);
            Route::post('delivery-cutoffs/{cutoff}/cancel', [$df, 'cutoffCancel']);
        });

        // --- El Fatoora (facturation électronique TTN) ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('einvoices', [\App\Http\Controllers\EInvoiceController::class, 'index']);
            Route::post('einvoices', [\App\Http\Controllers\EInvoiceController::class, 'store']);
            Route::post('einvoices/import', [\App\Http\Controllers\EInvoiceController::class, 'import']);
            Route::post('einvoices/{einvoice}/rebuild', [\App\Http\Controllers\EInvoiceController::class, 'rebuild']);
            Route::post('einvoices/{einvoice}/sign', [\App\Http\Controllers\EInvoiceController::class, 'sign']);
            Route::post('einvoices/{einvoice}/send', [\App\Http\Controllers\EInvoiceController::class, 'send']);
            Route::post('einvoices/{einvoice}/refresh', [\App\Http\Controllers\EInvoiceController::class, 'refresh']);
            Route::get('einvoices/{einvoice}/xml', [\App\Http\Controllers\EInvoiceController::class, 'download']);
        });

        // --- états financiers, grand livre, journaux, lettrage ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('statements/balance-sheet', [\App\Http\Controllers\FinancialStatementController::class, 'balanceSheet']);
            Route::get('statements/cash-flow', [\App\Http\Controllers\FinancialStatementController::class, 'cashFlow']);
            Route::get('statements/general-ledger', [\App\Http\Controllers\FinancialStatementController::class, 'generalLedger']);
            Route::get('statements/journals', [\App\Http\Controllers\FinancialStatementController::class, 'journals']);
            Route::get('lettering/partners', [\App\Http\Controllers\FinancialStatementController::class, 'letteringPartners']);
            Route::get('lettering/{type}/{id}/lines', [\App\Http\Controllers\FinancialStatementController::class, 'letteringLines'])->whereNumber('id');
            Route::post('lettering/letter', [\App\Http\Controllers\FinancialStatementController::class, 'letter']);
            Route::post('lettering/{type}/{id}/auto', [\App\Http\Controllers\FinancialStatementController::class, 'autoLetter'])->whereNumber('id');
            Route::delete('lettering/{type}/{id}/{code}', [\App\Http\Controllers\FinancialStatementController::class, 'unletter'])->whereNumber('id');
            Route::get('fiscal-years/{fiscalYear}/result', [\App\Http\Controllers\FinancialStatementController::class, 'yearResult']);
        });
        Route::post('fiscal-years/{fiscalYear}/allocate', [\App\Http\Controllers\FinancialStatementController::class, 'allocate'])->middleware('role:admin');

        // --- déclaration mensuelle ---
        // Managers prepare, lock, file and pay; only an admin reopens a locked month.
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('tax-declarations', [\App\Http\Controllers\TaxDeclarationController::class, 'index']);
            Route::get('tax-declarations/preview', [\App\Http\Controllers\TaxDeclarationController::class, 'preview']);
            Route::get('tax-declarations/{declaration}', [\App\Http\Controllers\TaxDeclarationController::class, 'show'])->whereNumber('declaration');
            Route::get('tax-declarations/{declaration}/pdf', [\App\Http\Controllers\TaxDeclarationController::class, 'pdf']);
            Route::get('tax-declarations/{declaration}/official', [\App\Http\Controllers\OfficialFormController::class, 'monthly']);
            Route::get('official-forms', [\App\Http\Controllers\OfficialFormController::class, 'index']);
            Route::get('official-forms/{form}', [\App\Http\Controllers\OfficialFormController::class, 'blank']);
            Route::get('tax-declarations/{declaration}/receipt', [\App\Http\Controllers\TaxDeclarationController::class, 'downloadReceipt']);
            Route::post('tax-declarations', [\App\Http\Controllers\TaxDeclarationController::class, 'store']);
            Route::post('tax-declarations/{declaration}/refresh', [\App\Http\Controllers\TaxDeclarationController::class, 'refresh']);
            Route::post('tax-declarations/{declaration}/lock', [\App\Http\Controllers\TaxDeclarationController::class, 'lock']);
            Route::post('tax-declarations/{declaration}/file', [\App\Http\Controllers\TaxDeclarationController::class, 'file']);
            Route::post('tax-declarations/{declaration}/pay', [\App\Http\Controllers\TaxDeclarationController::class, 'pay']);
            Route::post('tax-declarations/{declaration}/receipt', [\App\Http\Controllers\TaxDeclarationController::class, 'uploadReceipt']);
        });
        Route::post('tax-declarations/{declaration}/unlock', [\App\Http\Controllers\TaxDeclarationController::class, 'unlock'])->middleware('role:admin');

        Route::middleware('role:admin')->group(function () {
            Route::post('withholding-rates', [\App\Http\Controllers\WithholdingController::class, 'storeRate']);
            Route::patch('withholding-rates/{rate}', [\App\Http\Controllers\WithholdingController::class, 'updateRate']);
        });

        // --- treasury dashboard ---
        // Company cash position: admins and managers only.
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('dashboard/treasury', [TreasuryController::class, 'dashboard']);
        });

        /*
        |--------------------------------------------------------------------
        | Notifications — behind the notifications feature flag.
        | Everyone reads and manages their OWN; a scan (which generates the
        | time-based ones) is a manager/admin action.
        */
        Route::middleware('feature:notifications')->group(function () {
            Route::get('notifications', [NotificationController::class, 'index']);
            Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
            Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
            Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);
            Route::post('notifications/scan', [NotificationController::class, 'scan'])
                ->middleware('role:admin,manager');
        });

        /*
        |--------------------------------------------------------------------
        | Payroll ("gestion de paie") — behind the payroll feature flag.
        | Everyone with access reads; managers/admins run payroll and pay
        | advances, since both post to the ledger.
        */
        Route::middleware('feature:payroll')->group(function () {
            Route::get('employees', [PayrollController::class, 'employees']);
            Route::get('employees/{employee}', [PayrollController::class, 'showEmployee']);
            Route::get('advances', [PayrollController::class, 'advances']);
            Route::get('payroll/runs', [PayrollController::class, 'runs']);
            Route::get('payroll/runs/{run}', [PayrollController::class, 'showRun']);
            Route::get('payroll/settings', [PayrollController::class, 'settings']);

            // hours, lateness and absences; social cover; pay items
            $wt = \App\Http\Controllers\WorkTimeController::class;
            Route::get('payroll/time', [$wt, 'index']);
            Route::get('payroll/time/summary', [$wt, 'summary']);
            Route::get('payroll/time/suggest-rate', [$wt, 'suggestRate']);
            Route::get('payroll/schemes', [$wt, 'schemes']);
            Route::get('payroll/items', [$wt, 'items']);
            Route::post('payroll/simulate', [$wt, 'simulate']);

            Route::middleware('role:admin,manager')->group(function () use ($wt) {
                Route::post('employees', [PayrollController::class, 'storeEmployee']);
                Route::match(['put', 'patch'], 'payroll/settings', [PayrollController::class, 'updateSettings']);
                Route::match(['put', 'patch'], 'employees/{employee}', [PayrollController::class, 'updateEmployee']);

                Route::post('advances', [PayrollController::class, 'requestAdvance']);
                // repeating bonuses, raises and back pay, tax details, payroll documents
                $pa = \App\Http\Controllers\PayAutomationController::class;
                Route::get('payroll/employee-items', [$pa, 'items']);
                Route::post('payroll/employee-items', [$pa, 'storeItem']);
                Route::match(['put', 'patch'], 'payroll/employee-items/{payItem}', [$pa, 'updateItem']);
                Route::delete('payroll/employee-items/{payItem}', [$pa, 'destroyItem']);
                Route::post('payroll/raise', [$pa, 'raise']);
                Route::get('payroll/back-pay', [$pa, 'backPay']);
                Route::post('payroll/payslips/{payslip}/advances', [$pa, 'recoverAdvances']);
                Route::get('payroll/taxes', [$pa, 'taxes']);
                Route::get('payroll/taxes/{employee}', [$pa, 'taxSteps']);
                Route::get('payroll/payslips/{payslip}/pdf', [$pa, 'payslip']);
                Route::get('payroll/runs/{run}/payslips', [$pa, 'runPayslips']);
                Route::get('payroll/journal', [$pa, 'journal']);
                Route::get('employees/{employee}/pay-record/{year}', [$pa, 'record'])->whereNumber('year');

                Route::post('advances/{advance}/pay', [PayrollController::class, 'payAdvance']);
                Route::post('advances/{advance}/cancel', [PayrollController::class, 'cancelAdvance']);

                Route::post('payroll/runs', [PayrollController::class, 'createRun']);
                Route::post('payroll/time', [$wt, 'store']);
                Route::match(['put', 'patch'], 'payroll/time/{entry}', [$wt, 'update']);
                Route::delete('payroll/time/{entry}', [$wt, 'destroy']);
                Route::post('payroll/schemes', [$wt, 'storeScheme']);
                Route::match(['put', 'patch'], 'payroll/schemes/{scheme}', [$wt, 'updateScheme']);
                Route::post('payroll/items', [$wt, 'storeItem']);
                Route::match(['put', 'patch'], 'payroll/items/{item}', [$wt, 'updateItem']);
                Route::post('payroll/payslips/{payslip}/items', [$wt, 'addItem']);
                Route::post('payroll/payslips/{payslip}/lines', [PayrollController::class, 'addLine']);
                Route::delete('payroll/lines/{line}', [PayrollController::class, 'removeLine']);
                Route::post('payroll/runs/{run}/approve', [PayrollController::class, 'approveRun']);
                Route::post('payroll/runs/{run}/pay', [PayrollController::class, 'payRun']);
                Route::get('payroll/runs/{run}/transfer', [\App\Http\Controllers\BankingToolsController::class, 'salaryTransfer']);

                // labour law: grids, seniority steps, overtime, attestations
                $ll = \App\Http\Controllers\LabourLawController::class;
                Route::post('payroll/payslips/{payslip}/overtime', [$ll, 'addOvertime']);
                Route::get('payroll/grids', [$ll, 'grids']);
                Route::post('payroll/grids', [$ll, 'storeGrid']);
                Route::match(['put', 'patch'], 'payroll/grids/{grid}', [$ll, 'updateGrid']);
                Route::delete('payroll/grids/{grid}', [$ll, 'destroyGrid']);
                Route::get('payroll/steps-due', [$ll, 'stepsDue']);
                Route::post('employees/{employee}/step', [$ll, 'applyStep']);
                Route::post('employees/{employee}/grid', [$ll, 'assignGrid']);
                Route::get('employees/{employee}/salary-history', [$ll, 'salaryHistory']);
                Route::get('employees/{employee}/attestation-travail', [$ll, 'workAttestation']);
                Route::get('employees/{employee}/attestation-salaire', [$ll, 'salaryAttestation']);
            });
        });

        // --- owner's profit view (managers/admins) ---
        Route::get('owner/profit', [OwnerController::class, 'profit'])
            ->middleware('role:admin,manager');

        // --- dashboard & reports ---
        Route::get('dashboard/stats', [ReportingController::class, 'dashboard']);
        Route::get('dashboard/forecast', [ReportingController::class, 'forecast']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::get('reports/sales', [ReportingController::class, 'salesReport']);
            Route::get('reports/purchases', [ReportingController::class, 'purchasesReport']);
            Route::get('reports/activity/{kind}', [\App\Http\Controllers\ActivityReportController::class, 'show']);
            Route::get('supply-chain/{kind}', [\App\Http\Controllers\ActivityReportController::class, 'supply'])->whereIn('kind', ['demand', 'tracking', 'suppliers']);
            Route::get('reports/stock', [ReportingController::class, 'stockReport']);
            Route::get('reports/vat', [ReportingController::class, 'vatReturn']);
        });

        // --- Any scanned paper: read, then booked in the accounts ---
        Route::middleware('role:admin,manager')->controller(\App\Http\Controllers\DocumentScanController::class)->prefix('scans')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('options', 'options');
            Route::put('settings', 'settings')->middleware('role:admin');
            Route::get('links/{supplier}', 'links');
            Route::get('{scan}', 'show');
            Route::get('{scan}/file', 'file');
            Route::post('{scan}/book', 'book');
            Route::post('{scan}/undo', 'undo');
            Route::post('{scan}/read-again', 'readAgain');
            Route::delete('{scan}', 'destroy');
        });

        // --- OCR: invoice image → structured data (managers/admins) ---
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('ocr/invoice', [\App\Http\Controllers\OcrController::class, 'invoice']);
        });

        // --- chatter: comments & follow-up activities on any record ---
        Route::middleware('feature:chatter')->group(function () {
            Route::get('activities/mine', [\App\Http\Controllers\ChatterController::class, 'mine']);
            Route::post('activities/{activity}/toggle', [\App\Http\Controllers\ChatterController::class, 'toggleActivity']);
            Route::get('chatter/{type}/{id}', [\App\Http\Controllers\ChatterController::class, 'index'])->whereNumber('id');
            Route::post('chatter/{type}/{id}/messages', [\App\Http\Controllers\ChatterController::class, 'storeMessage'])->whereNumber('id');
            Route::post('chatter/{type}/{id}/activities', [\App\Http\Controllers\ChatterController::class, 'storeActivity'])->whereNumber('id');
        });

        // --- documents (RAG): all read/search; managers/admins manage ---
        Route::get('documents', [\App\Http\Controllers\DocumentController::class, 'index']);
        Route::get('documents/search', [\App\Http\Controllers\DocumentController::class, 'search']);
        Route::middleware('role:admin,manager')->group(function () {
            Route::post('documents', [\App\Http\Controllers\DocumentController::class, 'store']);
            Route::delete('documents/{title}', [\App\Http\Controllers\DocumentController::class, 'destroy']);
        });

        // --- AI assistant ---
        Route::post('agent/chat', [AssistantController::class, 'chat'])->middleware('throttle:30,1');
        Route::post('agent/chat/stream', [AssistantController::class, 'chatStream'])->middleware('throttle:30,1');
        Route::get('agent/conversations', [AssistantController::class, 'conversations']);
        Route::delete('agent/conversations/{id}', [AssistantController::class, 'destroyConversation']);

        /*
        |--------------------------------------------------------------------
        | Administration (Phase 1) — admin only
        |--------------------------------------------------------------------
        | Organisation structure, the permission engine, the audit trail and
        | feature flags. `me/context` is the one exception: every signed-in
        | user needs their own effective permissions and the enabled modules
        | in order to render the correct UI.
        */
        Route::get('me/context', function (Request $request) {
            // A custom role narrows what the holder may see to its module
            // allowlist; built-in roles resolve to null (no restriction).
            $role = \App\Models\Role::where('key', $request->user()->role)->first();
            $modules = $role?->moduleAllowlist();

            return response()->json([
                'permissions' => \App\Services\PermissionService::keysFor($request->user()),
                'features' => \App\Models\FeatureFlag::map(),
                'modules' => $modules,   // null = unrestricted, else allowlist
                'company' => \App\Models\Company::current()?->toApi(),
            ]);
        });

        Route::middleware('role:admin')->prefix('admin')->group(function () {
            // organisation
            Route::get('companies', [AdministrationController::class, 'companies']);
            Route::post('companies', [AdministrationController::class, 'storeCompany']);
            Route::match(['put', 'patch'], 'companies/{company}', [AdministrationController::class, 'updateCompany']);
            Route::get('branches', [AdministrationController::class, 'branches']);
            Route::post('branches', [AdministrationController::class, 'storeBranch']);
            Route::get('business-units', [AdministrationController::class, 'businessUnits']);
            Route::post('business-units', [AdministrationController::class, 'storeBusinessUnit']);

            // fiscal years & numbering
            Route::get('fiscal-years', [AdministrationController::class, 'fiscalYears']);
            Route::post('fiscal-years', [AdministrationController::class, 'storeFiscalYear']);
            Route::match(['put', 'patch'], 'fiscal-years/{fiscalYear}', [AdministrationController::class, 'updateFiscalYearStatus']);
            Route::get('sequences', [AdministrationController::class, 'sequences']);
            Route::match(['put', 'patch'], 'sequences/{sequence}', [AdministrationController::class, 'updateSequence']);

            // permissions
            Route::get('permissions', [AdministrationController::class, 'permissions']);
            Route::get('roles', [AdministrationController::class, 'roles']);
            Route::post('roles', [AdministrationController::class, 'storeRole']);
            Route::match(['put', 'patch'], 'roles/{role}/permissions', [AdministrationController::class, 'updateRolePermissions']);
            Route::delete('roles/{role}', [AdministrationController::class, 'destroyRole']);
            Route::get('users/{user}/permissions', [AdministrationController::class, 'userPermissions']);
            Route::post('users/{user}/permissions', [AdministrationController::class, 'grantPermission']);
            Route::delete('users/{user}/permissions', [AdministrationController::class, 'revokePermission']);
            Route::post('field-permissions', [AdministrationController::class, 'storeFieldPermission']);
            Route::get('permission-audit', [AdministrationController::class, 'permissionAudit']);

            // audit trail
            Route::get('audit', [AdministrationController::class, 'audit']);
            Route::get('audit/export', [AdministrationController::class, 'exportAudit']);

            // feature flags
            Route::get('features', [AdministrationController::class, 'features']);
            Route::match(['put', 'patch'], 'features/{feature}', [AdministrationController::class, 'updateFeature']);
        });

        // Activity timeline for a single record — any authenticated user may
        // read the history of something they can already see.
        Route::get('timeline/{type}/{id}', [AdministrationController::class, 'timeline'])
            ->whereNumber('id');

        // --- users: admin only ---
        Route::middleware('role:admin')->group(function () {
            Route::get('users', [UserController::class, 'index']);
            Route::post('users', [UserController::class, 'store']);
            Route::get('users/{user}', [UserController::class, 'show']);
            Route::match(['put', 'patch'], 'users/{user}', [UserController::class, 'update']);
            Route::delete('users/{user}', [UserController::class, 'destroy']);
            Route::post('users/{user}/two-factor/reset', [\App\Http\Controllers\TwoFactorController::class, 'reset']);
            Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword']);
        });

        // --- custom roles & their module access ---
        // Admins may read the list (the users screen assigns from it); only a
        // super admin may create, edit or delete a custom role.
        Route::middleware('role:admin')->group(function () {
            Route::get('roles', [\App\Http\Controllers\RoleController::class, 'index']);
            Route::get('roles/modules', [\App\Http\Controllers\RoleController::class, 'modules']);
        });
        Route::middleware('role:super_admin')->group(function () {
            Route::post('roles', [\App\Http\Controllers\RoleController::class, 'store']);
            Route::match(['put', 'patch'], 'roles/{role}', [\App\Http\Controllers\RoleController::class, 'update']);
            Route::delete('roles/{role}', [\App\Http\Controllers\RoleController::class, 'destroy']);
        });
    });
});
