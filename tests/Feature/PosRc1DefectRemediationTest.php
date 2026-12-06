<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Module;
use App\Models\Plan;
use App\Models\PlanModule;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesOrderPayment;
use App\Models\Team;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\ModuleRegistrySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PosRc1DefectRemediationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Team $team;
    private Warehouse $warehouse;
    private Customer $customer;
    private Product $product;
    private FinancialAccount $cashAccount;
    private FinancialAccount $cardAccount;
    private FinancialAccount $mfsAccount;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(ModuleRegistrySeeder::class);

        $this->owner = User::factory()->create();
        $this->team = Team::forceCreate([
            'user_id' => $this->owner->id,
            'name' => 'POS Defect Verify Co',
            'personal_team' => false,
            'status' => 'active',
        ]);
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();
        RolesAndPermissionsSeeder::seedRolesForTeam($this->team->id);
        setPermissionsTeamId($this->team->id);
        $this->owner->assignRole('owner');

        $plan = Plan::create([
            'name' => 'POS Verify Plan',
            'slug' => 'pos-verify-' . uniqid(),
            'description' => 'POS verification plan',
            'price' => 1000,
            'billing_cycle' => 'monthly',
            'features' => ['pos_billing'],
            'max_users' => 10,
            'max_products' => 1000,
            'max_warehouses' => 10,
            'max_sales_per_month' => 5000,
            'is_active' => true,
        ]);

        foreach (['core', 'pos', 'inventory', 'accounting'] as $code) {
            if ($module = Module::where('code', $code)->first()) {
                PlanModule::create(['plan_id' => $plan->id, 'module_id' => $module->id, 'is_enabled' => true]);
            }
        }

        TenantSubscription::create([
            'team_id' => $this->team->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);

        $this->actingAs($this->owner);

        $this->warehouse = Warehouse::create([
            'team_id' => $this->team->id,
            'name' => 'Flagship Hub',
            'code' => 'FLG-01',
            'is_default' => true,
            'is_active' => true,
        ]);

        $cat = ProductCategory::create([
            'team_id' => $this->team->id,
            'name' => 'Retail',
            'slug' => 'retail-' . uniqid(),
        ]);

        $this->product = Product::create([
            'team_id' => $this->team->id,
            'category_id' => $cat->id,
            'name' => 'Barcode Scanner Gun',
            'sku' => 'SCN-01',
            'cost_price' => 800,
            'unit_price' => 1500,
            'is_active' => true,
        ]);

        $this->customer = Customer::create([
            'team_id' => $this->team->id,
            'name' => 'Test Buyer',
            'phone' => '01710000001',
            'is_active' => true,
        ]);

        $this->cashAccount = FinancialAccount::create([
            'team_id' => $this->team->id,
            'name' => 'Counter Cash',
            'type' => 'cash',
            'account_type' => 'cash',
            'opening_balance' => 1000,
            'current_balance' => 1000,
            'is_default' => true,
            'is_active' => true,
        ]);

        $this->cardAccount = FinancialAccount::create([
            'team_id' => $this->team->id,
            'name' => 'City POS Card',
            'type' => 'bank',
            'account_type' => 'bank',
            'opening_balance' => 1000,
            'current_balance' => 1000,
            'is_active' => true,
        ]);

        $this->mfsAccount = FinancialAccount::create([
            'team_id' => $this->team->id,
            'name' => 'bKash Merchant',
            'type' => 'mfs',
            'account_type' => 'mfs',
            'opening_balance' => 500,
            'current_balance' => 500,
            'is_active' => true,
        ]);
    }

    private function createOrderWithPayments(array $overrides, array $paymentRows): SalesOrder
    {
        $order = SalesOrder::create(array_merge([
            'team_id' => $this->team->id,
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'order_number' => 'POS-TEST-' . uniqid(),
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_date' => now()->toDateString(),
            'subtotal' => 1500.00,
            'discount_amount' => 0.00,
            'tax_amount' => 0.00,
            'shipping_cost' => 0.00,
            'total_amount' => 1500.00,
            'paid_amount' => 1500.00,
            'tendered_amount' => 1500.00,
            'change_amount' => 0.00,
            'due_amount' => 0.00,
            'created_by' => $this->owner->id,
        ], $overrides));

        SalesOrderItem::create([
            'team_id' => $this->team->id,
            'sales_order_id' => $order->id,
            'product_id' => $this->product->id,
            'quantity' => 1,
            'unit_price' => 1500.00,
            'subtotal' => 1500.00,
        ]);

        foreach ($paymentRows as $idx => $row) {
            SalesOrderPayment::create(array_merge([
                'team_id' => $this->team->id,
                'sales_order_id' => $order->id,
                'receipt_number' => 'RCPT-TEST-' . uniqid() . '-' . $idx,
                'paid_at' => now(),
                'received_by' => $this->owner->id,
            ], $row));
        }

        return $order;
    }

    /** POS-UAT-BLK-02: Permissions-Policy allows same-origin camera while preserving restrictive directives. */
    public function test_pos_route_allows_self_camera_permissions_policy_and_preserves_other_security_headers(): void
    {
        $response = $this->get(route('pos.index'));

        $response->assertOk();
        $response->assertHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=(self)');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    /** POS-UAT-DEF-01: Both 'partially_paid' and legacy 'partial' statuses render PARTIALLY PAID consistently. */
    public function test_receipt_preview_and_invoice_handle_partially_paid_and_legacy_partial_statuses(): void
    {
        $orderCanonical = $this->createOrderWithPayments([
            'payment_status' => 'partially_paid',
            'paid_amount' => 600.00,
            'tendered_amount' => 600.00,
            'due_amount' => 900.00,
        ], [
            [
                'financial_account_id' => $this->cashAccount->id,
                'payment_method' => 'cash',
                'amount' => 600.00,
            ],
        ]);

        $preview = $this->get(route('sales.pos', ['order' => $orderCanonical->id, 'preview' => 1]));
        $preview->assertOk();
        $preview->assertSee('PARTIALLY PAID');
        $preview->assertSee('Due Remaining:');
        $preview->assertSee('900.00');

        $pdf = $this->get(route('sales.pos', $orderCanonical->id));
        $pdf->assertOk();
        $this->assertEquals('application/pdf', $pdf->headers->get('Content-Type'));

        $invoice = $this->get(route('pos.invoice', $orderCanonical->id));
        $invoice->assertOk();
        $invoice->assertSee('PARTIAL');
        $invoice->assertSee('Due Balance:');

        $orderLegacy = $this->createOrderWithPayments([
            'payment_status' => 'partial',
            'paid_amount' => 500.00,
            'tendered_amount' => 500.00,
            'due_amount' => 1000.00,
        ], []);

        $legacyPreview = $this->get(route('sales.pos', ['order' => $orderLegacy->id, 'preview' => 1]));
        $legacyPreview->assertOk();
        $legacyPreview->assertSee('PARTIALLY PAID');
        $legacyPreview->assertDontSee('Cash Tendered:');
        $legacyPreview->assertSee('Tendered Amount:');
    }

    /** POS-UAT-DEF-02: Split-tender & non-cash receipts display exact methods/amounts without hardcoded Cash Tendered. */
    public function test_split_tender_and_card_receipts_display_accurate_tender_methods_without_cash_tendered(): void
    {
        $splitOrder = $this->createOrderWithPayments([
            'payment_status' => 'partially_paid',
            'total_amount' => 1500.00,
            'paid_amount' => 1250.00,
            'tendered_amount' => 1250.00,
            'change_amount' => 0.00,
            'due_amount' => 250.00,
        ], [
            [
                'financial_account_id' => $this->cashAccount->id,
                'payment_method' => 'cash',
                'amount' => 500.00,
            ],
            [
                'financial_account_id' => $this->cardAccount->id,
                'payment_method' => 'card',
                'amount' => 500.00,
                'reference' => 'VISA-4421',
            ],
            [
                'financial_account_id' => $this->mfsAccount->id,
                'payment_method' => 'mfs',
                'amount' => 250.00,
                'reference' => 'BK-9981',
            ],
        ]);

        $preview = $this->get(route('sales.pos', ['order' => $splitOrder->id, 'preview' => 1]));
        $preview->assertOk();
        $preview->assertDontSee('Cash Tendered:');
        $preview->assertSee('Total Tendered:');
        $preview->assertSee('Cash:');
        $preview->assertSee('500.00');
        $preview->assertSee('Card / Bank (VISA-4421):');
        $preview->assertSee('MFS (BK-9981):');
        $preview->assertSee('250.00');

        $invoice = $this->get(route('pos.invoice', $splitOrder->id));
        $invoice->assertOk();
        $invoice->assertSee('Total Tendered:');
        $invoice->assertSee('Card / Bank (VISA-4421):');
        $invoice->assertSee('MFS (BK-9981):');

        $cardOnlyOrder = $this->createOrderWithPayments([
            'payment_status' => 'paid',
            'total_amount' => 1500.00,
            'paid_amount' => 1500.00,
            'tendered_amount' => 1500.00,
        ], [
            [
                'financial_account_id' => $this->cardAccount->id,
                'payment_method' => 'bank',
                'amount' => 1500.00,
                'reference' => 'POS-CARD-77',
            ],
        ]);

        $cardPreview = $this->get(route('sales.pos', ['order' => $cardOnlyOrder->id, 'preview' => 1]));
        $cardPreview->assertOk();
        $cardPreview->assertDontSee('Cash Tendered:');
        $cardPreview->assertSee('Card / Bank (POS-CARD-77):');
        $cardPreview->assertSee('1,500.00');
    }

    /** Single cash tender with change preserves Cash Tendered & Change / Return accurately. */
    public function test_cash_receipt_with_change_preserves_cash_tendered_and_change_return(): void
    {
        $cashOrder = $this->createOrderWithPayments([
            'payment_status' => 'paid',
            'total_amount' => 1500.00,
            'paid_amount' => 1500.00,
            'tendered_amount' => 2000.00,
            'change_amount' => 500.00,
            'due_amount' => 0.00,
        ], [
            [
                'financial_account_id' => $this->cashAccount->id,
                'payment_method' => 'cash',
                'amount' => 1500.00,
            ],
        ]);

        $preview = $this->get(route('sales.pos', ['order' => $cashOrder->id, 'preview' => 1]));
        $preview->assertOk();
        $preview->assertSee('Cash Tendered:');
        $preview->assertSee('2,000.00');
        $preview->assertSee('Change / Return:');
        $preview->assertSee('500.00');
    }
}
