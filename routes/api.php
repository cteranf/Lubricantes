<?php

use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Http\Controllers\Api\V1\Admin\BranchController as AdminBranchController;
use App\Http\Controllers\Api\V1\Admin\BrandController as AdminBrandController;
use App\Http\Controllers\Api\V1\Admin\BusinessProfileController;
use App\Http\Controllers\Api\V1\Admin\BusinessTaxConfigurationController;
use App\Http\Controllers\Api\V1\Admin\BusinessTaxProfileController;
use App\Http\Controllers\Api\V1\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Api\V1\Admin\ContactInquiryController as AdminContactInquiryController;
use App\Http\Controllers\Api\V1\Admin\DashboardController;
use App\Http\Controllers\Api\V1\Admin\DeliveryDriverController as AdminDeliveryDriverController;
use App\Http\Controllers\Api\V1\Admin\DeliveryVehicleController as AdminDeliveryVehicleController;
use App\Http\Controllers\Api\V1\Admin\DepartmentController as AdminDepartmentController;
use App\Http\Controllers\Api\V1\Admin\DistrictController as AdminDistrictController;
use App\Http\Controllers\Api\V1\Admin\ElectronicInvoiceSettingsController;
use App\Http\Controllers\Api\V1\Admin\InventoryController as AdminInventoryController;
use App\Http\Controllers\Api\V1\Admin\InventoryMovementController as AdminInventoryMovementController;
use App\Http\Controllers\Api\V1\Admin\InventoryReceiptController;
use App\Http\Controllers\Api\V1\Admin\ManagementReportController;
use App\Http\Controllers\Api\V1\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\OrderDeliveryController as AdminOrderDeliveryController;
use App\Http\Controllers\Api\V1\Admin\OrderFulfillmentController as AdminOrderFulfillmentController;
use App\Http\Controllers\Api\V1\Admin\OrderPickingPackingController as AdminOrderPickingPackingController;
use App\Http\Controllers\Api\V1\Admin\PaymentReceivingAccountController as AdminPaymentReceivingAccountController;
use App\Http\Controllers\Api\V1\Admin\PaymentSettingController;
use App\Http\Controllers\Api\V1\Admin\PosRegisterController;
use App\Http\Controllers\Api\V1\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\V1\Admin\ProductImageController as AdminProductImageController;
use App\Http\Controllers\Api\V1\Admin\ProductModelController;
use App\Http\Controllers\Api\V1\Admin\ProductPromotionController;
use App\Http\Controllers\Api\V1\Admin\ProductReviewSettingsController;
use App\Http\Controllers\Api\V1\Admin\ProvinceController as AdminProvinceController;
use App\Http\Controllers\Api\V1\Admin\ServiceCatalogController;
use App\Http\Controllers\Api\V1\Admin\ShippingRateController as AdminShippingRateController;
use App\Http\Controllers\Api\V1\Admin\ShippingZoneController as AdminShippingZoneController;
use App\Http\Controllers\Api\V1\Admin\TerritoryImportController as AdminTerritoryImportController;
use App\Http\Controllers\Api\V1\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\V1\Admin\WarehouseController as AdminWarehouseController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BillingElectronicDocumentController;
use App\Http\Controllers\Api\V1\BillingOrderController;
use App\Http\Controllers\Api\V1\BillingReceiptSummaryController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CheckoutPickupBranchController;
use App\Http\Controllers\Api\V1\CheckoutShippingQuoteController;
use App\Http\Controllers\Api\V1\CommercialOrderPdfController;
use App\Http\Controllers\Api\V1\ContactInquiryController;
use App\Http\Controllers\Api\V1\CustomerPaymentSubmissionController;
use App\Http\Controllers\Api\V1\CustomerTransferPaymentOptionController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\LocationOptionController;
use App\Http\Controllers\Api\V1\NewsController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OrderTrackingController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PaymentMethodController;
use App\Http\Controllers\Api\V1\PosCashSessionController;
use App\Http\Controllers\Api\V1\PosSalesController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductReviewController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PublicServiceCatalogController;
use App\Http\Controllers\Api\V1\ServiceWorkOrderController;
use App\Http\Controllers\Api\V1\SliderController;
use App\Http\Controllers\Api\V1\TreasuryPaymentRefundController;
use App\Http\Controllers\Api\V1\TreasuryPaymentRefundReadController;
use App\Http\Controllers\Api\V1\TreasuryPaymentSubmissionController;
use App\Http\Controllers\Api\V1\UserAddressController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // Auth Public
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->name('email.verification.resend');

    Route::get('/contact-inquiries/form-context', [ContactInquiryController::class, 'context']);
    Route::post('/contact-inquiries', [ContactInquiryController::class, 'store'])->middleware('throttle:contact-submissions');

    // Public Catalog
    Route::apiResource('products', ProductController::class)->only(['index', 'show']);
    Route::get('/services', [PublicServiceCatalogController::class, 'index'])->name('services.public.index');
    Route::get('/products/{slug}/reviews/summary', [ProductReviewController::class, 'summary'])->name('products.reviews.summary');
    Route::get('/products/{slug}/reviews', [ProductReviewController::class, 'index'])->name('products.reviews.index');
    Route::get('/products/{slug}/review-eligibility', [ProductReviewController::class, 'eligibility'])->name('products.reviews.eligibility');
    Route::apiResource('categories', CategoryController::class)->only(['index', 'show']);
    Route::apiResource('brands', BrandController::class)->only(['index', 'show']);
    Route::get('/sliders', [SliderController::class, 'index']);
    Route::get('/news', [NewsController::class, 'index']);
    Route::get('/news/{slug}', [NewsController::class, 'show']);

    // Public Payment Methods
    Route::get('/payment-methods', [PaymentMethodController::class, 'index']);

    // Payment Webhook (public - no auth required)
    Route::post('/payment/webhook', [PaymentController::class, 'webhook']);

    // Protected Routes
    Route::middleware(['auth:sanctum', 'active_user'])->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/user', [AuthController::class, 'user']);
        Route::get('/profile', [ProfileController::class, 'show']);
        Route::put('/profile', [ProfileController::class, 'update']);
        Route::put('/profile/password', [ProfileController::class, 'password']);
        Route::post('/products/{slug}/reviews', [ProductReviewController::class, 'store'])->middleware('throttle:product-reviews')->name('products.reviews.store');
        Route::put('/products/{slug}/reviews/{review}', [ProductReviewController::class, 'update'])->middleware('throttle:product-reviews')->name('products.reviews.update');

        // Cart & Checkout
        Route::post('/cart', [CartController::class, 'store']); // Sync cart
        Route::get('/checkout/pickup-branches', [CheckoutPickupBranchController::class, 'index']);
        Route::post('/checkout/shipping-quote', CheckoutShippingQuoteController::class);
        Route::get('/checkout/receipt-options', [OrderController::class, 'receiptOptions']);
        Route::get('/location/departments', [LocationOptionController::class, 'departments']);
        Route::get('/location/provinces', [LocationOptionController::class, 'provinces']);
        Route::get('/location/districts', [LocationOptionController::class, 'districts']);
        Route::apiResource('addresses', UserAddressController::class)->only(['index', 'store', 'update']);
        Route::apiResource('orders', OrderController::class)->only(['index', 'store', 'show']);
        Route::get('/orders/{order}/repurchase-quote', [OrderController::class, 'repurchaseQuote']);
        Route::get('/orders/{order}/payment-options', [CustomerTransferPaymentOptionController::class, 'index']);
        Route::get('/orders/{order}/payment-options/{account}/qr', [CustomerTransferPaymentOptionController::class, 'qr']);
        Route::post('/orders/{order}/payment-submission', [CustomerPaymentSubmissionController::class, 'store']);
        Route::put('/orders/{order}/payment-submission/correction', [CustomerPaymentSubmissionController::class, 'correct']);
        Route::get('/orders/{order}/payment-submission', [CustomerPaymentSubmissionController::class, 'show']);
        Route::get('/orders/{id}/tracking', [OrderTrackingController::class, 'show']);
        Route::get('/orders/{order}/commercial-documents', [CommercialOrderPdfController::class, 'customerAvailability'])->whereNumber('order')->name('orders.commercial-documents.availability');
        Route::get('/orders/{order}/commercial-documents/{kind}', [CommercialOrderPdfController::class, 'customerDownload'])->whereNumber('order')->whereIn('kind', ['summary', 'payment-constancy'])->name('orders.commercial-documents.download');

        // Treasury review queue: deliberately separate from administrative configuration.
        Route::middleware('is_treasury')->prefix('treasury')->as('treasury.')->group(function () {
            Route::get('/orders/{order}/commercial-documents', [CommercialOrderPdfController::class, 'staffAvailability'])->whereNumber('order')->name('orders.commercial-documents.availability');
            Route::get('/orders/{order}/commercial-documents/{kind}', [CommercialOrderPdfController::class, 'staffDownload'])->whereNumber('order')->whereIn('kind', ['summary', 'payment-constancy'])->name('orders.commercial-documents.download');
            Route::get('/refund-worklist', [TreasuryPaymentRefundReadController::class, 'index'])->name('refund-worklist.index');
            Route::get('/orders/{orderId}/refund-state', [TreasuryPaymentRefundReadController::class, 'show'])->name('orders.refund-state');
            Route::post('/orders/{orderId}/refunds', [TreasuryPaymentRefundController::class, 'store'])
                ->name('orders.refunds.store');
            Route::post('/payment-refunds/{refundId}/complete', [TreasuryPaymentRefundController::class, 'complete'])
                ->name('payment-refunds.complete');
            Route::get('/payment-submissions', [TreasuryPaymentSubmissionController::class, 'index'])->name('payment-submissions.index');
            Route::get('/payment-submissions/{submission}', [TreasuryPaymentSubmissionController::class, 'show'])->name('payment-submissions.show');
            Route::get('/payment-submissions/{submission}/history', [TreasuryPaymentSubmissionController::class, 'history'])->name('payment-submissions.history');
            Route::patch('/payment-submissions/{submission}/observe', [TreasuryPaymentSubmissionController::class, 'observe'])->name('payment-submissions.observe');
            Route::patch('/payment-submissions/{submission}/reject', [TreasuryPaymentSubmissionController::class, 'reject'])->name('payment-submissions.reject');
            Route::patch('/payment-submissions/{submission}/approve', [TreasuryPaymentSubmissionController::class, 'approve'])->name('payment-submissions.approve');
            Route::post('/payment-submissions/{submission}/resolution', [TreasuryPaymentSubmissionController::class, 'openResolution'])->name('payment-submissions.resolution');
            Route::post('/payment-submissions/{submission}/resolution/reassign', [TreasuryPaymentSubmissionController::class, 'reassign'])
                ->missing(fn () => response()->json([
                    'message' => 'La presentación de pago no existe.',
                    'code' => 'payment_submission_not_found',
                ], 404)->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache'))
                ->name('payment-submissions.resolution.reassign');
        });

        Route::middleware('can_access_billing')->prefix('billing')->as('billing.')->group(function () {
            Route::get('/orders/{order}/commercial-documents', [CommercialOrderPdfController::class, 'staffAvailability'])->whereNumber('order')->name('orders.commercial-documents.availability');
            Route::get('/orders/{order}/commercial-documents/{kind}', [CommercialOrderPdfController::class, 'staffDownload'])->whereNumber('order')->whereIn('kind', ['summary', 'payment-constancy'])->name('orders.commercial-documents.download');
            Route::get('/electronic-invoicing/status', [BillingElectronicDocumentController::class, 'status'])->name('electronic-invoicing.status');
            Route::get('/orders', [BillingOrderController::class, 'index'])->name('orders.index');
            Route::get('/orders/{order}', [BillingOrderController::class, 'show'])->name('orders.show');
            Route::post('/orders/{order}/electronic-documents', [BillingElectronicDocumentController::class, 'prepare'])->name('electronic-documents.prepare');
            Route::get('/electronic-documents', [BillingElectronicDocumentController::class, 'index'])->name('electronic-documents.index');
            Route::get('/electronic-documents/{id}', [BillingElectronicDocumentController::class, 'show'])->whereNumber('id')->name('electronic-documents.show');
            Route::get('/electronic-documents/{id}/qa-email', [BillingElectronicDocumentController::class, 'qaEmailHistory'])->whereNumber('id')->name('electronic-documents.qa-email.index');
            Route::post('/electronic-documents/{id}/qa-email', [BillingElectronicDocumentController::class, 'sendQaEmail'])->whereNumber('id')->name('electronic-documents.qa-email.store');
            Route::get('/electronic-documents/{id}/readiness', [BillingElectronicDocumentController::class, 'readiness'])->whereNumber('id')->name('electronic-documents.readiness');
            Route::post('/electronic-documents/{id}/generate-local-services', [BillingElectronicDocumentController::class, 'generateLocalServices'])->whereNumber('id')->name('electronic-documents.generate-local-services');
            Route::post('/electronic-documents/{id}/generate-local-product-invoice', [BillingElectronicDocumentController::class, 'generateLocalProductInvoice'])->whereNumber('id')->name('electronic-documents.generate-local-product-invoice');
            Route::get('/electronic-documents/{id}/service-spot-assessments', [BillingElectronicDocumentController::class, 'serviceSpotAssessments'])->whereNumber('id')->name('electronic-documents.service-spot-assessments');
            Route::post('/electronic-documents/{id}/service-lines/{line}/spot-assessments', [BillingElectronicDocumentController::class, 'storeServiceSpotAssessment'])->whereNumber('id')->whereNumber('line')->name('electronic-documents.service-spot-assessments.store');
            Route::get('/electronic-documents/{id}/document-spot-assessments', [BillingElectronicDocumentController::class, 'documentSpotAssessments'])->whereNumber('id')->name('electronic-documents.document-spot-assessments');
            Route::post('/electronic-documents/{id}/document-spot-assessments', [BillingElectronicDocumentController::class, 'storeDocumentSpotAssessment'])->whereNumber('id')->name('electronic-documents.document-spot-assessments.store');
            Route::get('/electronic-documents/{id}/files/{type}', [BillingElectronicDocumentController::class, 'download'])->whereNumber('id')->whereIn('type', ['xml', 'archive', 'cdr', 'pdf'])->name('electronic-documents.files.download');
            Route::get('/receipt-summaries/eligible', [BillingReceiptSummaryController::class, 'eligible'])->name('receipt-summaries.eligible');
            Route::get('/receipt-summaries', [BillingReceiptSummaryController::class, 'index'])->name('receipt-summaries.index');
            Route::post('/receipt-summaries', [BillingReceiptSummaryController::class, 'store'])->name('receipt-summaries.store');
            Route::get('/receipt-summaries/{id}', [BillingReceiptSummaryController::class, 'show'])->whereNumber('id')->name('receipt-summaries.show');
            Route::post('/receipt-summaries/{id}/query', [BillingReceiptSummaryController::class, 'query'])->whereNumber('id')->name('receipt-summaries.query');
            Route::get('/receipt-summaries/{id}/files/{type}', [BillingReceiptSummaryController::class, 'download'])->whereNumber('id')->whereIn('type', ['xml', 'archive', 'cdr'])->name('receipt-summaries.files.download');
            Route::put('/electronic-documents/{id}', [BillingElectronicDocumentController::class, 'update'])->whereNumber('id')->name('electronic-documents.update');
            Route::post('/electronic-documents/{id}/issue', [BillingElectronicDocumentController::class, 'issue'])->whereNumber('id')->name('electronic-documents.issue');
            Route::post('/electronic-documents/{id}/query', [BillingElectronicDocumentController::class, 'query'])->whereNumber('id')->name('electronic-documents.query');
        });

        // Payment
        Route::post('/payment/create', [PaymentController::class, 'createPayment']);
        Route::get('/payment/verify/{paymentId}', [PaymentController::class, 'verifyPayment']);
        Route::get('/payment/return', [PaymentController::class, 'handleReturn']);

        // Admin Routes
        Route::middleware('is_admin')->prefix('admin')->as('admin.')->group(function () {
            Route::get('/pos/registers', [PosRegisterController::class, 'index'])->name('pos.registers.index');
            Route::post('/pos/registers', [PosRegisterController::class, 'store'])->name('pos.registers.store');
            Route::patch('/pos/registers/{register}', [PosRegisterController::class, 'update'])->name('pos.registers.update');
            Route::post('/pos/registers/{register}/cashiers/{user}', [PosRegisterController::class, 'assign'])->name('pos.registers.cashiers.assign');
            Route::delete('/pos/registers/{register}/cashiers/{user}', [PosRegisterController::class, 'revoke'])->name('pos.registers.cashiers.revoke');
            Route::get('/pos/sessions', [PosRegisterController::class, 'sessions'])->name('pos.sessions.index');
            Route::get('/pos/sessions/{session}', [PosRegisterController::class, 'showSession'])->name('pos.sessions.show');
            Route::get('/orders/{order}/commercial-documents', [CommercialOrderPdfController::class, 'staffAvailability'])->whereNumber('order')->name('orders.commercial-documents.availability');
            Route::get('/orders/{order}/commercial-documents/{kind}', [CommercialOrderPdfController::class, 'staffDownload'])->whereNumber('order')->whereIn('kind', ['summary', 'payment-constancy'])->name('orders.commercial-documents.download');
            Route::get('/product-reviews/settings', [ProductReviewSettingsController::class, 'show'])->name('product-reviews.settings.show');
            Route::put('/product-reviews/settings', [ProductReviewSettingsController::class, 'update'])->name('product-reviews.settings.update');
            Route::get('/product-reviews', [App\Http\Controllers\Api\V1\Admin\ProductReviewController::class, 'index'])->name('product-reviews.index');
            Route::patch('/product-reviews/{review}/moderation', [App\Http\Controllers\Api\V1\Admin\ProductReviewController::class, 'moderate'])->name('product-reviews.moderate');
            Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
            Route::get('/audit-logs/{auditLog}', [AuditLogController::class, 'show'])->name('audit-logs.show');
            Route::patch('/users/{user}/status', [AdminUserController::class, 'status'])->name('users.status');
            Route::put('/users/{user}/password', [AdminUserController::class, 'password'])->name('users.password');
            Route::apiResource('users', AdminUserController::class)->only(['index', 'store', 'show', 'update']);
            Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
            Route::get('/reports/management/{section}', [ManagementReportController::class, 'show'])->name('reports.management.show');
            Route::get('/reports/management/{section}/export', [ManagementReportController::class, 'export'])->name('reports.management.export');
            Route::get('/territories/import/template', [AdminTerritoryImportController::class, 'template'])->name('territories.import.template');
            Route::post('/territories/import/preview', [AdminTerritoryImportController::class, 'preview'])->middleware('throttle:10,1')->name('territories.import.preview');
            Route::post('/territories/import/confirm', [AdminTerritoryImportController::class, 'confirm'])->middleware('throttle:5,1')->name('territories.import.confirm');
            Route::get('/territories/import/report', [AdminTerritoryImportController::class, 'report'])->name('territories.import.report');
            Route::get('/territories/imports', [AdminTerritoryImportController::class, 'index'])->name('territories.imports.index');
            Route::get('/territories/imports/{territoryImport}', [AdminTerritoryImportController::class, 'show'])->name('territories.imports.show');
            Route::patch('/departments/{department}/status', [AdminDepartmentController::class, 'status'])->name('departments.status');
            Route::apiResource('departments', AdminDepartmentController::class)->only(['index', 'store', 'update', 'destroy']);
            Route::patch('/provinces/{province}/status', [AdminProvinceController::class, 'status'])->name('provinces.status');
            Route::apiResource('provinces', AdminProvinceController::class)->only(['index', 'store', 'update', 'destroy']);
            Route::patch('/districts/{district}/status', [AdminDistrictController::class, 'status'])->name('districts.status');
            Route::apiResource('districts', AdminDistrictController::class)->only(['index', 'store', 'update', 'destroy']);
            Route::get('/contact-inquiries/pending-count', [AdminContactInquiryController::class, 'pendingCount'])->name('contact-inquiries.pending-count');
            Route::get('/contact-inquiries/assignable-admins', [AdminContactInquiryController::class, 'assignableAdmins'])->name('contact-inquiries.assignable-admins');
            Route::get('/contact-inquiries', [AdminContactInquiryController::class, 'index'])->name('contact-inquiries.index');
            Route::get('/contact-inquiries/{contactInquiry}', [AdminContactInquiryController::class, 'show'])->name('contact-inquiries.show');
            Route::patch('/contact-inquiries/{contactInquiry}/status', [AdminContactInquiryController::class, 'status'])->name('contact-inquiries.status');
            Route::patch('/contact-inquiries/{contactInquiry}/assignment', [AdminContactInquiryController::class, 'assign'])->name('contact-inquiries.assign');
            Route::post('/contact-inquiries/{contactInquiry}/notes', [AdminContactInquiryController::class, 'note'])->name('contact-inquiries.notes.store');
            Route::post('/contact-inquiries/{contactInquiry}/archive', [AdminContactInquiryController::class, 'archive'])->name('contact-inquiries.archive');
            Route::post('/contact-inquiries/{contactInquiry}/restore', [AdminContactInquiryController::class, 'restore'])->name('contact-inquiries.restore');
            Route::post('/contact-inquiries/{contactInquiry}/actions/email', [AdminContactInquiryController::class, 'email'])->name('contact-inquiries.actions.email');
            Route::post('/contact-inquiries/{contactInquiry}/actions/whatsapp', [AdminContactInquiryController::class, 'whatsapp'])->name('contact-inquiries.actions.whatsapp');
            Route::patch('/products/{product}/status', [AdminProductController::class, 'status'])->name('products.status');
            Route::get('/product-promotions/products', [ProductPromotionController::class, 'productOptions'])->name('product-promotions.products');
            Route::patch('/product-promotions/{productPromotion}/status', [ProductPromotionController::class, 'status'])->name('product-promotions.status');
            Route::get('/product-promotions', [ProductPromotionController::class, 'index'])->name('product-promotions.index');
            Route::post('/product-promotions', [ProductPromotionController::class, 'store'])->name('product-promotions.store');
            Route::put('/product-promotions/{productPromotion}', [ProductPromotionController::class, 'update'])->name('product-promotions.update');
            Route::post('/products/{product}/images', [AdminProductImageController::class, 'store'])->middleware('throttle:10,1')->name('products.images.store');
            Route::post('/products/{product}/images/reorder', [AdminProductImageController::class, 'reorder'])->name('products.images.reorder');
            Route::post('/products/{product}/images/{image}/replace', [AdminProductImageController::class, 'replace'])->middleware('throttle:10,1')->name('products.images.replace');
            Route::post('/products/{product}/images/{image}/regenerate', [AdminProductImageController::class, 'regenerate'])->middleware('throttle:5,1')->name('products.images.regenerate');
            Route::put('/products/{product}/images/{image}/primary', [AdminProductImageController::class, 'primary'])->name('products.images.primary');
            Route::get('/products/{product}/images/{image}/status', [AdminProductImageController::class, 'status'])->middleware('throttle:30,1')->name('products.images.status');
            Route::delete('/products/{product}/images/{image}', [AdminProductImageController::class, 'destroy'])->name('products.images.destroy');
            // Compatibility endpoints operate only on the current primary logical image.
            Route::post('/products/{product}/image/regenerate', [AdminProductImageController::class, 'regeneratePrimary'])->middleware('throttle:5,1')->name('products.image.regenerate');
            Route::get('/products/{product}/image/status', [AdminProductImageController::class, 'primaryStatus'])->middleware('throttle:30,1')->name('products.image.status');
            Route::apiResource('products', AdminProductController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
            Route::get('/branches/options', [AdminBranchController::class, 'options'])->name('branches.options');
            Route::patch('/branches/{branch}/main', [AdminBranchController::class, 'setMain'])->name('branches.main');
            Route::patch('/branches/{branch}/status', [AdminBranchController::class, 'status'])->name('branches.status');
            Route::apiResource('branches', AdminBranchController::class)->only(['index', 'store', 'update', 'destroy']);
            Route::get('/warehouses/options', [AdminWarehouseController::class, 'options'])->name('warehouses.options');
            Route::apiResource('warehouses', AdminWarehouseController::class)->only(['index', 'store', 'update']);
            Route::patch('/warehouses/{warehouse}/status', [AdminWarehouseController::class, 'status'])->name('warehouses.status');
            Route::patch('/shipping-zones/{shippingZone}/status', [AdminShippingZoneController::class, 'status'])->name('shipping-zones.status');
            Route::apiResource('shipping-zones', AdminShippingZoneController::class)->parameters(['shipping-zones' => 'shippingZone'])->only(['index', 'store', 'update', 'destroy']);
            Route::patch('/shipping-rates/{shippingRate}/status', [AdminShippingRateController::class, 'status'])->name('shipping-rates.status');
            Route::apiResource('shipping-rates', AdminShippingRateController::class)->parameters(['shipping-rates' => 'shippingRate'])->only(['index', 'store', 'update', 'destroy']);
            Route::get('/inventories', [AdminInventoryController::class, 'index'])->name('inventories.index');
            Route::get('/inventories/{product}', [AdminInventoryController::class, 'show'])->name('inventories.show');
            Route::post('/inventories/adjustments', [AdminInventoryController::class, 'adjustment'])->name('inventories.adjustments');
            Route::post('/inventories/transfers', [AdminInventoryController::class, 'transfer'])->name('inventories.transfers');
            Route::get('/inventory-receipts', [InventoryReceiptController::class, 'index'])->name('inventory-receipts.index');
            Route::get('/inventory-receipts/import-template', [InventoryReceiptController::class, 'importTemplate'])->name('inventory-receipts.import-template');
            Route::post('/inventory-receipts/import-preview', [InventoryReceiptController::class, 'importPreview'])->name('inventory-receipts.import-preview');
            Route::post('/inventory-receipts/resolve-product-code', [InventoryReceiptController::class, 'resolveProductCode'])->middleware('throttle:60,1')->name('inventory-receipts.resolve-product-code');
            Route::post('/inventory-receipts', [InventoryReceiptController::class, 'store'])->name('inventory-receipts.store');
            Route::get('/inventory-receipts/{receipt}', [InventoryReceiptController::class, 'show'])->name('inventory-receipts.show');
            Route::put('/inventory-receipts/{receipt}', [InventoryReceiptController::class, 'update'])->name('inventory-receipts.update');
            Route::post('/inventory-receipts/{receipt}/confirm', [InventoryReceiptController::class, 'confirm'])->name('inventory-receipts.confirm');
            Route::post('/inventory-receipts/{receipt}/cancel', [InventoryReceiptController::class, 'cancel'])->name('inventory-receipts.cancel');
            Route::get('/inventory-movements', [AdminInventoryMovementController::class, 'index'])->name('inventory-movements.index');
            Route::apiResource('orders', AdminOrderController::class)->only(['index']);
            Route::put('/orders/{order}', [AdminOrderController::class, 'update'])->middleware('deny_pos_order_mutation')->name('orders.update');
            Route::put('/orders/{id}/tracking', [AdminOrderController::class, 'updateTracking'])->middleware('deny_pos_order_mutation')->name('orders.tracking.update');
            Route::get('/orders/{order}/fulfillment', [AdminOrderFulfillmentController::class, 'show'])->name('orders.fulfillment.show');
            Route::post('/orders/{order}/fulfillment/approve-transfer', [AdminOrderFulfillmentController::class, 'approveTransfer'])->middleware('deny_pos_order_mutation')->name('orders.fulfillment.approve-transfer');
            Route::post('/orders/{order}/fulfillment/start-preparation', [AdminOrderFulfillmentController::class, 'startPreparation'])->middleware('deny_pos_order_mutation')->name('orders.fulfillment.start');
            Route::post('/orders/{order}/fulfillment/ready', [AdminOrderFulfillmentController::class, 'ready'])->middleware('deny_pos_order_mutation')->name('orders.fulfillment.ready');
            Route::post('/orders/{order}/fulfillment/ready-for-pickup', [AdminOrderFulfillmentController::class, 'readyForPickup'])->middleware('deny_pos_order_mutation')->name('orders.fulfillment.ready-for-pickup');
            Route::post('/orders/{order}/fulfillment/picked-up', [AdminOrderFulfillmentController::class, 'pickedUp'])->middleware('deny_pos_order_mutation')->name('orders.fulfillment.picked-up');
            Route::post('/orders/{order}/fulfillment/delivered', [AdminOrderFulfillmentController::class, 'delivered'])->middleware('deny_pos_order_mutation')->name('orders.fulfillment.delivered');
            Route::post('/orders/{order}/fulfillment/cancel', [AdminOrderFulfillmentController::class, 'cancel'])->middleware('deny_pos_order_mutation')->name('orders.fulfillment.cancel');
            Route::post('/orders/{order}/service-lines/{orderItem}/start', [AdminOrderFulfillmentController::class, 'startService'])->middleware('deny_pos_order_mutation')->name('orders.service-lines.start');
            Route::post('/orders/{order}/service-lines/{orderItem}/complete', [AdminOrderFulfillmentController::class, 'completeService'])->middleware('deny_pos_order_mutation')->name('orders.service-lines.complete');
            Route::get('/orders/{order}/picking-packing', [AdminOrderPickingPackingController::class, 'show'])->name('orders.handling.show');
            Route::post('/orders/{order}/picking/start', [AdminOrderPickingPackingController::class, 'startPicking'])->middleware('deny_pos_order_mutation')->name('orders.picking.start');
            Route::patch('/orders/{order}/picking/items/{orderItem}', [AdminOrderPickingPackingController::class, 'updatePicked'])->middleware('deny_pos_order_mutation')->name('orders.picking.items.update');
            Route::post('/orders/{order}/picking/complete', [AdminOrderPickingPackingController::class, 'completePicking'])->middleware('deny_pos_order_mutation')->name('orders.picking.complete');
            Route::post('/orders/{order}/packing/start', [AdminOrderPickingPackingController::class, 'startPacking'])->middleware('deny_pos_order_mutation')->name('orders.packing.start');
            Route::patch('/orders/{order}/packing/items/{orderItem}', [AdminOrderPickingPackingController::class, 'updatePacked'])->middleware('deny_pos_order_mutation')->name('orders.packing.items.update');
            Route::post('/orders/{order}/packing/complete', [AdminOrderPickingPackingController::class, 'completePacking'])->middleware('deny_pos_order_mutation')->name('orders.packing.complete');
            Route::post('/orders/{order}/incidents', [AdminOrderPickingPackingController::class, 'reportIncident'])->middleware('deny_pos_order_mutation')->name('orders.incidents.store');
            Route::patch('/orders/{order}/incidents/{incident}/resolve', [AdminOrderPickingPackingController::class, 'resolveIncident'])->middleware('deny_pos_order_mutation')->name('orders.incidents.resolve');
            Route::get('/delivery/options', [AdminOrderDeliveryController::class, 'options'])->name('delivery.options');
            Route::apiResource('delivery-drivers', AdminDeliveryDriverController::class)->only(['index', 'show', 'store', 'update']);
            Route::patch('/delivery-drivers/{deliveryDriver}/status', [AdminDeliveryDriverController::class, 'status'])->name('delivery-drivers.status');
            Route::patch('/delivery-drivers/{deliveryDriver}/availability', [AdminDeliveryDriverController::class, 'availability'])->name('delivery-drivers.availability');
            Route::apiResource('delivery-vehicles', AdminDeliveryVehicleController::class)->only(['index', 'show', 'store', 'update']);
            Route::patch('/delivery-vehicles/{deliveryVehicle}/status', [AdminDeliveryVehicleController::class, 'status'])->name('delivery-vehicles.status');
            Route::patch('/delivery-vehicles/{deliveryVehicle}/availability', [AdminDeliveryVehicleController::class, 'availability'])->name('delivery-vehicles.availability');
            Route::get('/orders/{order}/delivery', [AdminOrderDeliveryController::class, 'show'])->name('orders.delivery.show');
            Route::post('/orders/{order}/delivery/initialize', [AdminOrderDeliveryController::class, 'initialize'])->middleware('deny_pos_order_mutation')->name('orders.delivery.initialize');
            Route::patch('/orders/{order}/delivery/method', [AdminOrderDeliveryController::class, 'method'])->middleware('deny_pos_order_mutation')->name('orders.delivery.method');
            Route::post('/orders/{order}/delivery/schedule-pickup', [AdminOrderDeliveryController::class, 'schedulePickup'])->middleware('deny_pos_order_mutation')->name('orders.delivery.schedule-pickup');
            Route::post('/orders/{order}/delivery/assign-driver', [AdminOrderDeliveryController::class, 'assignDriver'])->middleware('deny_pos_order_mutation')->name('orders.delivery.assign-driver');
            Route::post('/orders/{order}/delivery/assign-courier', [AdminOrderDeliveryController::class, 'assignCourier'])->middleware('deny_pos_order_mutation')->name('orders.delivery.assign-courier');
            Route::patch('/orders/{order}/delivery/courier-tracking', [AdminOrderDeliveryController::class, 'courierTracking'])->middleware('deny_pos_order_mutation')->name('orders.delivery.courier-tracking');
            Route::post('/orders/{order}/delivery/dispatch', [AdminOrderDeliveryController::class, 'registerDispatch'])->middleware('deny_pos_order_mutation')->name('orders.delivery.dispatch');
            Route::post('/orders/{order}/delivery/attempts', [AdminOrderDeliveryController::class, 'startAttempt'])->middleware('deny_pos_order_mutation')->name('orders.delivery.attempts.store');
            Route::patch('/orders/{order}/delivery/attempts/{attempt}/fail', [AdminOrderDeliveryController::class, 'failAttempt'])->middleware('deny_pos_order_mutation')->name('orders.delivery.attempts.fail');
            Route::post('/orders/{order}/delivery/out-for-delivery', [AdminOrderDeliveryController::class, 'outForDelivery'])->middleware('deny_pos_order_mutation')->name('orders.delivery.out');
            Route::post('/orders/{order}/delivery/reschedule', [AdminOrderDeliveryController::class, 'reschedule'])->middleware('deny_pos_order_mutation')->name('orders.delivery.reschedule');
            Route::post('/orders/{order}/delivery/confirm', [AdminOrderDeliveryController::class, 'confirm'])->middleware('deny_pos_order_mutation')->name('orders.delivery.confirm');
            Route::post('/orders/{order}/delivery/cancel', [AdminOrderDeliveryController::class, 'cancel'])->middleware('deny_pos_order_mutation')->name('orders.delivery.cancel');
            Route::get('/orders/{order}/delivery/evidence/{type}', [AdminOrderDeliveryController::class, 'evidence'])->name('orders.delivery.evidence');
            Route::apiResource('sliders', App\Http\Controllers\Api\V1\Admin\SliderController::class)->only(['index', 'store', 'update', 'destroy']);
            Route::get('/categories/options', [AdminCategoryController::class, 'options'])->name('categories.options');
            Route::delete('/categories/{category}/image', [AdminCategoryController::class, 'removeImage'])->name('categories.image.destroy');
            Route::patch('/categories/{category}/status', [AdminCategoryController::class, 'status'])->name('categories.status');
            Route::apiResource('categories', AdminCategoryController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
            Route::get('/brands/options', [AdminBrandController::class, 'options'])->name('brands.options');
            Route::get('/product-models/options', [ProductModelController::class, 'options'])->name('product-models.options');
            Route::get('/brands/{brand}/product-models', [ProductModelController::class, 'index'])->name('brands.product-models.index');
            Route::get('/brands/{brand}/product-models/options', [ProductModelController::class, 'brandOptions'])->name('brands.product-models.options');
            Route::post('/brands/{brand}/product-models', [ProductModelController::class, 'store'])->name('brands.product-models.store');
            Route::put('/product-models/{productModel}', [ProductModelController::class, 'update'])->name('product-models.update');
            Route::patch('/product-models/{productModel}/status', [ProductModelController::class, 'status'])->name('product-models.status');
            Route::delete('/brands/{brand}/image', [AdminBrandController::class, 'removeImage'])->name('brands.image.destroy');
            Route::patch('/brands/{brand}/status', [AdminBrandController::class, 'status'])->name('brands.status');
            Route::apiResource('brands', AdminBrandController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
            Route::patch('/services/{service}/status', [ServiceCatalogController::class, 'status'])->name('services.status');
            Route::apiResource('services', ServiceCatalogController::class)->only(['index', 'show', 'store', 'update']);
            Route::get('/payment-settings', [PaymentSettingController::class, 'show'])->name('payment-settings.show');
            Route::put('/payment-settings', [PaymentSettingController::class, 'update'])->name('payment-settings.update');
            Route::get('/business-profile', [BusinessProfileController::class, 'show'])->name('business-profile.show');
            Route::put('/business-profile', [BusinessProfileController::class, 'update'])->name('business-profile.update');
            Route::get('/business-tax-profile', [BusinessTaxProfileController::class, 'show'])->name('business-tax-profile.show');
            Route::post('/business-tax-profile/versions', [BusinessTaxProfileController::class, 'store'])->name('business-tax-profile.versions.store');
            Route::get('/electronic-invoicing/settings', [ElectronicInvoiceSettingsController::class, 'show'])->name('electronic-invoicing.settings.show');
            Route::put('/electronic-invoicing/settings', [ElectronicInvoiceSettingsController::class, 'update'])->name('electronic-invoicing.settings.update');
            Route::put('/electronic-invoicing/series', [ElectronicInvoiceSettingsController::class, 'updateSeries'])->name('electronic-invoicing.series.update');
            Route::get('/electronic-invoicing/tax-configuration', [BusinessTaxConfigurationController::class, 'show'])->name('electronic-invoicing.tax-configuration.show');
            Route::put('/electronic-invoicing/tax-configuration', [BusinessTaxConfigurationController::class, 'update'])->name('electronic-invoicing.tax-configuration.update');
            Route::get('/treasury/receiving-accounts', [AdminPaymentReceivingAccountController::class, 'index'])->name('treasury.receiving-accounts.index');
            Route::post('/treasury/receiving-accounts', [AdminPaymentReceivingAccountController::class, 'store'])->name('treasury.receiving-accounts.store');
            Route::get('/treasury/receiving-accounts/{account}', [AdminPaymentReceivingAccountController::class, 'show'])->name('treasury.receiving-accounts.show');
            Route::put('/treasury/receiving-accounts/{account}', [AdminPaymentReceivingAccountController::class, 'update'])->name('treasury.receiving-accounts.update');
            Route::patch('/treasury/receiving-accounts/{account}/status', [AdminPaymentReceivingAccountController::class, 'status'])->name('treasury.receiving-accounts.status');
            Route::patch('/treasury/receiving-accounts/{account}/default', [AdminPaymentReceivingAccountController::class, 'makeDefault'])->name('treasury.receiving-accounts.default');
            Route::post('/treasury/receiving-accounts/{account}/qr', [AdminPaymentReceivingAccountController::class, 'replaceQr'])->name('treasury.receiving-accounts.qr.replace');
            Route::get('/treasury/receiving-accounts/{account}/qr', [AdminPaymentReceivingAccountController::class, 'qr'])->name('treasury.receiving-accounts.qr.show');
            Route::apiResource('news', App\Http\Controllers\Api\V1\Admin\NewsController::class)->only(['index', 'store', 'update', 'destroy']);
        });

        Route::prefix('service-work-orders')->as('service-work-orders.')->group(function () {
            Route::get('/', [ServiceWorkOrderController::class, 'index'])->name('index');
            Route::get('/options', [ServiceWorkOrderController::class, 'options'])->name('options');
            Route::post('/branch-assignments', [ServiceWorkOrderController::class, 'grant'])->name('branch-assignments.store');
            Route::patch('/branch-assignments/{assignment}/revoke', [ServiceWorkOrderController::class, 'revoke'])->name('branch-assignments.revoke');
            Route::get('/{workOrder}', [ServiceWorkOrderController::class, 'show'])->whereNumber('workOrder')->name('show');
            Route::post('/{workOrder}/assign', [ServiceWorkOrderController::class, 'assign'])->whereNumber('workOrder')->name('assign');
            Route::put('/{workOrder}/details', [ServiceWorkOrderController::class, 'updateDetails'])->whereNumber('workOrder')->name('details.update');
            Route::post('/orders/{order}/lines/{orderItem}/start', [ServiceWorkOrderController::class, 'start'])->name('lines.start');
            Route::post('/orders/{order}/lines/{orderItem}/complete', [ServiceWorkOrderController::class, 'complete'])->name('lines.complete');
        });

        Route::middleware('pos_cashier')->prefix('pos')->as('pos.')->group(function () {
            Route::get('/registers', [PosCashSessionController::class, 'registers'])->name('registers.index');
            Route::get('/registers/{register}/session', [PosCashSessionController::class, 'showRegisterSession'])->name('registers.session');
            Route::post('/registers/{register}/sessions', [PosCashSessionController::class, 'open'])->name('sessions.open');
            Route::post('/sessions/{session}/close', [PosCashSessionController::class, 'close'])->name('sessions.close');
            Route::get('/receipt-options', [PosSalesController::class, 'receiptOptions'])->name('receipt-options');
            Route::get('/sessions/{session}/products', [PosSalesController::class, 'products'])->name('products.index');
            Route::get('/sessions/{session}/sales', [PosSalesController::class, 'drafts'])->name('sales.index');
            Route::post('/sessions/{session}/sales', [PosSalesController::class, 'store'])->name('sales.store');
            Route::get('/sales/{draft}', [PosSalesController::class, 'show'])->name('sales.show');
            Route::put('/sales/{draft}', [PosSalesController::class, 'update'])->name('sales.update');
            Route::post('/sales/{draft}/cancel', [PosSalesController::class, 'cancel'])->name('sales.cancel');
            Route::post('/sales/{draft}/confirm', [PosSalesController::class, 'confirm'])->name('sales.confirm');
            Route::get('/sales/{draft}/proformas', [PosSalesController::class, 'proformas'])->name('sales.proformas.index');
            Route::post('/sales/{draft}/proformas', [PosSalesController::class, 'createProforma'])->name('sales.proformas.store');
            Route::get('/proformas/{proforma}/preview', [PosSalesController::class, 'proformaPreview'])->name('proformas.preview');
            Route::get('/proformas/{proforma}/pdf', [PosSalesController::class, 'proformaPdf'])->name('proformas.pdf');
            Route::get('/orders/{order}/commercial-documents/{kind}', [PosSalesController::class, 'document'])->whereNumber('order')->whereIn('kind', ['summary', 'payment-constancy'])->name('orders.commercial-documents.download');
        });
    });
});
