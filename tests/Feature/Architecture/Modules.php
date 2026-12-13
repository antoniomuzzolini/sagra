<?php

namespace Tests\Feature\Architecture;

use App\Actions\ChangeOrderPayment;
use App\Actions\RegisterOrder;
use App\Console\Commands\ReportOrphanedAttachments;
use App\Enums\PaymentMethod;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\Manage\ShiftManagementController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderSummaryController;
use App\Http\Controllers\PosTelemetryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplyAttachmentController;
use App\Http\Controllers\SupplyController;
use App\Http\Controllers\TillController;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPaymentChange;
use App\Models\PosTelemetryReport;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Till;
use App\Policies\OrderItemPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ProductPolicy;
use App\Policies\SupplierPolicy;
use App\Policies\SupplyAttachmentPolicy;
use App\Policies\SupplyPolicy;
use App\Policies\TillPolicy;
use App\Providers\OrdersServiceProvider;
use App\Providers\SuppliesServiceProvider;

/**
 * Which code belongs to which module (ADR-006, D42). There is no module
 * namespace yet: this map is the one place that says it, for
 * ModuleRoutesTest and CoreModuleBoundaryTest. A new class of a module goes
 * here.
 */
final class Modules
{
    /**
     * The vertical modules: the core must not depend on them, and their
     * routes sit behind `module:<key>`.
     *
     * @var array<string, list<class-string>>
     */
    public const VERTICAL = [
        'supplies' => [
            Supplier::class,
            Supply::class,
            SupplyAttachment::class,
            SupplierController::class,
            SupplyController::class,
            SupplyAttachmentController::class,
            ReportOrphanedAttachments::class,
            SuppliesServiceProvider::class,
            SupplierPolicy::class,
            SupplyPolicy::class,
            SupplyAttachmentPolicy::class,
        ],
        'orders' => [
            Order::class,
            OrderItem::class,
            Product::class,
            Till::class,
            KitchenController::class,
            OrderController::class,
            ProductController::class,
            TillController::class,
            OrdersServiceProvider::class,
            RegisterOrder::class,
            ChangeOrderPayment::class,
            OrderPaymentChange::class,
            OrderSummaryController::class,
            PaymentMethod::class,
            PosTelemetryController::class,
            PosTelemetryReport::class,
            OrderPolicy::class,
            OrderItemPolicy::class,
            ProductPolicy::class,
            TillPolicy::class,
        ],
    ];

    /**
     * Shifts is a base module (D24): the core may depend on it, and its flag
     * only hides its interface. These are the pages the flag hides.
     *
     * @var array<class-string, string>
     */
    public const BASE_MODULE_PAGES = [
        ShiftManagementController::class => 'shifts',
    ];
}
