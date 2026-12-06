<?php

namespace Database\Seeders;

use App\Models\Module;
use Illuminate\Database\Seeder;

class ModuleRegistrySeeder extends Seeder
{
    /**
     * Canonical InoManage ERP module definitions.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            [
                'code' => 'core',
                'name' => 'Core Platform',
                'description' => 'Essential workspace administration, company settings, billing, team roles, and profile services.',
                'category' => 'platform',
                'is_core' => true,
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'code' => 'pos',
                'name' => 'Point of Sale',
                'description' => 'POS billing, sales orders, quotations, delivery challans, returns, and customer due collection.',
                'category' => 'commerce',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'code' => 'crm',
                'name' => 'Customer Relationship Management',
                'description' => 'Lead pipeline, contacts, deals, customer communications, campaigns, and support cases.',
                'category' => 'commerce',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 3,
            ],
            [
                'code' => 'inventory',
                'name' => 'Inventory Management',
                'description' => 'Product catalog, categories, brands, multi-warehouse stock control, stock audits, and barcode lookups.',
                'category' => 'operations',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 4,
            ],
            [
                'code' => 'purchase',
                'name' => 'Purchase Management',
                'description' => 'Suppliers, purchase orders, inbound stock receiving, and vendor due settlements.',
                'category' => 'operations',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 5,
            ],
            [
                'code' => 'accounting',
                'name' => 'Accounting',
                'description' => 'Chart of accounts, journal entries, bank/MFS accounts, daily expenses, and financial statements.',
                'category' => 'finance',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 6,
            ],
            [
                'code' => 'hrm',
                'name' => 'Human Resource Management',
                'description' => 'Staff directory, employee management, payroll cycles, and salary disbursements.',
                'category' => 'operations',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 7,
            ],
            [
                'code' => 'warranties',
                'name' => 'Warranty & RMA',
                'description' => 'Product serial tracking, warranty registration, and RMA claim workflows.',
                'category' => 'after_sales',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 8,
            ],
            [
                'code' => 'services',
                'name' => 'Service Workshop',
                'description' => 'Repair job tickets, diagnostics, technician assignment, and workshop billing.',
                'category' => 'after_sales',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 9,
            ],
            [
                'code' => 'projects',
                'name' => 'Project Management',
                'description' => 'Project tracking, resource allocation, milestones, and job costing.',
                'category' => 'operations',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 10,
            ],
            [
                'code' => 'reports',
                'name' => 'Reports & Analytics',
                'description' => 'Operational valuation, aging, profitability, and cross-module business analytics.',
                'category' => 'analytics',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 11,
            ],
        ];
    }

    /**
     * Seed the canonical module catalog without resetting deliberate kill-switch states.
     */
    public function run(): void
    {
        foreach (static::definitions() as $definition) {
            $existing = Module::where('code', $definition['code'])->first();

            if (!$existing) {
                Module::create($definition);
                continue;
            }

            // Preserve manually toggled is_active kill-switch state; sync descriptive metadata only.
            $existing->update([
                'name' => $definition['name'],
                'description' => $definition['description'],
                'category' => $definition['category'],
                'is_core' => $definition['is_core'],
                'sort_order' => $definition['sort_order'],
            ]);
        }
    }
}
