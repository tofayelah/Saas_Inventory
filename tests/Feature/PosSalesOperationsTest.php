<?php

namespace Tests\Feature;

use App\Models\FinancialAccount;
use App\Models\Module;
use App\Models\Plan;
use App\Models\PlanModule;
use App\Models\PosShift;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesOrderPayment;
use App\Models\StockLevel;
use App\Models\TaxRule;
use App\Models\Team;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosOperationsService;
use App\Services\StockService;
use App\Services\TenantContext;
use Database\Seeders\ModuleRegistrySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosSalesOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected Team $tenantA;
    protected Team $tenantB;
    protected User $ownerA;
    protected User $viewerA;
    protected User $ownerB;
    protected Warehouse $warehouseA;
    protected Product $productA;
    protected FinancialAccount $cashAccountA;
    protected FinancialAccount $bkashAccountA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ModuleRegistrySeeder::class);

        $this->ownerA = User::factory()->create();
        $this->tenantA = Team::forceCreate(['user_id' => $this->ownerA->id, 'name' => 'Alpha POS', 'personal_team' => false, 'status' => 'active']);
        $this->ownerA->forceFill(['current_team_id' => $this->tenantA->id])->save();
        RolesAndPermissionsSeeder::seedRolesForTeam($this->tenantA->id);

        $this->viewerA = User::factory()->create();
        $this->tenantA->users()->attach($this->viewerA, ['role' => 'viewer']);
        $this->viewerA->forceFill(['current_team_id' => $this->tenantA->id])->save();
        setPermissionsTeamId($this->tenantA->id);
        $this->viewerA->assignRole('viewer');

        $this->ownerB = User::factory()->create();
        $this->tenantB = Team::forceCreate(['user_id' => $this->ownerB->id, 'name' => 'Beta POS', 'personal_team' => false, 'status' => 'active']);
        $this->ownerB->forceFill(['current_team_id' => $this->tenantB->id])->save();
        RolesAndPermissionsSeeder::seedRolesForTeam($this->tenantB->id);

        $plan = Plan::create([
            'name' => 'POS Retail',
            'slug' => 'pos-ret-' . uniqid(),
            'description' => 'POS + Inventory plan',
            'price_bdt' => 2499,
            'annual_price_bdt' => 24990,
            'max_products' => 500,
            'max_warehouses' => 5,
            'max_users' => 10,
            'is_active' => true,
        ]);
        foreach (['pos', 'inventory'] as $code) {
            $m = Module::where('code', $code)->firstOrFail();
            PlanModule::create(['plan_id' => $plan->id, 'module_id' => $m->id, 'is_enabled' => true]);
        }
        foreach ([$this->tenantA, $this->tenantB] as $t) {
            TenantSubscription::create([
                'team_id' => $t->id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonth(),
            ]);
        }

        app(TenantContext::class)->executeAsTenant($this->tenantA, function () {
            $this->warehouseA = Warehouse::create(['name' => 'Retail Shop', 'code' => 'SHP-1', 'is_active' => true, 'is_default' => true]);
            $cat = ProductCategory::create(['name' => 'Gadgets']);
            $this->productA = Product::create(['name' => 'Mechanical Keyboard', 'sku' => 'KEY-1', 'category_id' => $cat->id, 'unit_price' => 3000, 'cost_price' => 2200, 'is_active' => true]);
            app(StockService::class)->stockIn($this->warehouseA->id, $this->productA->id, 20, 2200);

            $this->cashAccountA = FinancialAccount::create(['team_id' => $this->tenantA->id, 'name' => 'Counter Cash Drawer', 'type' => 'cash', 'current_balance' => 0, 'is_active' => true, 'is_default' => true]);
            $this->bkashAccountA = FinancialAccount::create(['team_id' => $this->tenantA->id, 'name' => 'Merchant bKash', 'type' => 'mobile_banking', 'current_balance' => 0, 'is_active' => true]);
        });
    }

    public function test_pos_shift_split_payments_cash_drawer_and_bd_vat_calculation(): void
    {
        // Auto-seeds 5 BD VAT rules on first access
        $this->actingAs($this->ownerA)->get(route('pos.operations'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('taxRules', 5));

        $vatInclusive = TaxRule::withoutGlobalScopes()->where('team_id', $this->tenantA->id)->where('code', 'VAT-15-IN')->firstOrFail();
        $breakdown = app(PosOperationsService::class)->calculateVatBreakdown(1150.00, $vatInclusive);
        $this->assertEquals(1000.00, $breakdown['taxable_amount']);
        $this->assertEquals(150.00, $breakdown['tax_amount']);

        // Open Cashier Shift with 1,000 BDT float
        $this->actingAs($this->ownerA)->post(route('pos.shifts.open'), [
            'warehouse_id' => $this->warehouseA->id,
            'opening_cash' => 1000,
        ])->assertRedirect();

        $shift = PosShift::withoutGlobalScopes()->where('team_id', $this->tenantA->id)->firstOrFail();
        $this->assertEquals(1000.00, (float) $shift->expected_cash);

        // POS Sale: 2x Keyboard = 6000 BDT, Split Payment (3500 Cash + 2500 bKash)
        $res = $this->actingAs($this->ownerA)->postJson(route('pos.store'), [
            'warehouse_id' => $this->warehouseA->id,
            'pos_shift_id' => $shift->id,
            'tax_rule_id' => $vatInclusive->id,
            'items' => [
                ['product_id' => $this->productA->id, 'quantity' => 2, 'unit_price' => 3000],
            ],
            'subtotal' => 6000,
            'total_amount' => 6000,
            'split_payments' => [
                ['financial_account_id' => $this->cashAccountA->id, 'payment_method' => 'cash', 'amount' => 3500],
                ['financial_account_id' => $this->bkashAccountA->id, 'payment_method' => 'bkash', 'amount' => 2500, 'reference' => 'TRX9901'],
            ],
        ]);
        $res->assertOk()->assertJsonPath('success', true);

        // Verify split receipts and financial account balances
        $this->assertCount(2, SalesOrderPayment::withoutGlobalScopes()->where('team_id', $this->tenantA->id)->get());
        $this->cashAccountA->refresh();
        $this->bkashAccountA->refresh();
        $this->assertEquals(3500.00, (float) $this->cashAccountA->current_balance);
        $this->assertEquals(2500.00, (float) $this->bkashAccountA->current_balance);

        // Verify stock deducted cleanly (20 -> 18)
        $level = StockLevel::withoutGlobalScopes()->where('team_id', $this->tenantA->id)->firstOrFail();
        $this->assertEquals(18.0, (float) $level->quantity);

        // Verify shift expected cash = 1000 opening + 3500 cash sale = 4500
        $shift->refresh();
        $this->assertEquals(4500.00, (float) $shift->expected_cash);
        $this->assertEquals(6000.00, (float) $shift->total_sales);

        // Cash Drop 500 -> Expected becomes 4000; Close Shift with 3950 -> Variance -50
        $this->actingAs($this->ownerA)->post(route('pos.shifts.movement', $shift->id), [
            'movement_type' => 'cash_out',
            'amount' => 500,
            'reason' => 'Safe drop',
        ])->assertRedirect();

        $this->actingAs($this->ownerA)->post(route('pos.shifts.close', $shift->id), [
            'closing_cash' => 3950,
        ])->assertRedirect();

        $shift->refresh();
        $this->assertEquals('closed', $shift->status);
        $this->assertEquals(4000.00, (float) $shift->expected_cash);
        $this->assertEquals(-50.00, (float) $shift->cash_variance);
    }

    public function test_pos_operations_rbac_and_cross_tenant_isolation(): void
    {
        $this->actingAs($this->viewerA)->post(route('pos.shifts.open'), ['opening_cash' => 500])->assertStatus(403);

        $shiftA = PosShift::forceCreate([
            'team_id' => $this->tenantA->id,
            'user_id' => $this->ownerA->id,
            'shift_number' => 'SHF-LOCKED-1',
            'opened_at' => now(),
            'opening_cash' => 500,
            'expected_cash' => 500,
            'status' => 'open',
        ]);

        $this->actingAs($this->ownerB)->post(route('pos.shifts.close', $shiftA->id), ['closing_cash' => 500])->assertStatus(404);

        $posMod = Module::where('code', 'pos')->firstOrFail();
        $posMod->update(['is_active' => false]);
        $this->actingAs($this->ownerA)->get(route('pos.operations'))->assertStatus(403);
    }
}
