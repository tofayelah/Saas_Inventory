<?php

namespace App\Http\Controllers;

use App\Models\PosCashMovement;
use App\Models\PosShift;
use App\Models\SalesOrder;
use App\Models\SalesOrderPayment;
use App\Models\TaxRule;
use App\Models\Warehouse;
use App\Services\PosOperationsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PosOperationsController extends Controller
{
    public function __construct(
        protected PosOperationsService $posOps
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', SalesOrder::class);

        $teamId = Auth::user()->current_team_id;
        $this->posOps->ensureDefaultTaxRules($teamId);

        $shifts = PosShift::where('team_id', $teamId)
            ->with(['warehouse:id,name', 'cashier:id,name', 'cashMovements' => fn ($q) => $q->latest('id')])
            ->latest('id')
            ->limit(30)
            ->get();

        $openShift = $shifts->firstWhere('status', 'open');
        $receipts = SalesOrderPayment::where('team_id', $teamId)
            ->with(['salesOrder:id,order_number,total_amount,customer_id', 'salesOrder.customer:id,name', 'financialAccount:id,name,type'])
            ->latest('id')
            ->limit(50)
            ->get();

        $taxRules = TaxRule::where('team_id', $teamId)->orderBy('rate_percentage')->get();
        $warehouses = Warehouse::where('team_id', $teamId)->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        $todaySales = (float) SalesOrder::where('team_id', $teamId)
            ->where('status', '!=', 'cancelled')
            ->whereDate('order_date', now()->toDateString())
            ->sum('total_amount');

        $todayReceipts = (float) SalesOrderPayment::where('team_id', $teamId)
            ->whereDate('created_at', now()->toDateString())
            ->sum('amount');

        return Inertia::render('POS/Operations', [
            'tab' => $request->input('tab', 'shifts'),
            'shifts' => $shifts,
            'openShift' => $openShift,
            'receipts' => $receipts,
            'taxRules' => $taxRules,
            'warehouses' => $warehouses,
            'dailyClosing' => [
                'today_sales' => $todaySales,
                'today_receipts' => $todayReceipts,
                'open_shifts' => $shifts->where('status', 'open')->count(),
            ],
        ]);
    }

    public function openShift(Request $request): RedirectResponse
    {
        $this->authorize('create', SalesOrder::class);

        $teamId = Auth::user()->current_team_id;
        $validated = $request->validate([
            'warehouse_id' => ['nullable', Rule::exists('warehouses', 'id')->where('team_id', $teamId)],
            'opening_cash' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $shift = $this->posOps->openShift($teamId, $validated);
            return back()->with('success', "POS Shift {$shift->shift_number} opened.");
        } catch (\Throwable $e) {
            return back()->withErrors(['shift' => $e->getMessage()]);
        }
    }

    public function storeCashMovement(Request $request, PosShift $shift): RedirectResponse
    {
        $this->authorize('create', SalesOrder::class);
        $teamId = Auth::user()->current_team_id;
        abort_if((int) $shift->team_id !== (int) $teamId, 403);

        $validated = $request->validate([
            'movement_type' => ['required', 'in:cash_in,cash_out'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $this->posOps->recordCashMovement($teamId, $shift, $validated['movement_type'], (float) $validated['amount'], $validated['reason']);

        return back()->with('success', 'Cash drawer movement logged.');
    }

    public function closeShift(Request $request, PosShift $shift): RedirectResponse
    {
        $this->authorize('create', SalesOrder::class);
        $teamId = Auth::user()->current_team_id;
        abort_if((int) $shift->team_id !== (int) $teamId, 403);

        $validated = $request->validate([
            'closing_cash' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $closed = $this->posOps->closeShift($teamId, $shift, (float) $validated['closing_cash'], $validated['notes'] ?? null);

        return back()->with('success', "POS Shift {$closed->shift_number} closed (Variance: {$closed->cash_variance}).");
    }

    public function storeTaxRule(Request $request): RedirectResponse
    {
        $this->authorize('create', SalesOrder::class);

        $teamId = Auth::user()->current_team_id;
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:40', Rule::unique('tax_rules', 'code')->where('team_id', $teamId)],
            'rate_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_inclusive' => ['nullable', 'boolean'],
            'mushak_category' => ['nullable', 'string', 'max:60'],
        ]);

        TaxRule::create([
            'team_id' => $teamId,
            'name' => $validated['name'],
            'code' => strtoupper(trim($validated['code'])),
            'rate_percentage' => (float) $validated['rate_percentage'],
            'is_inclusive' => (bool) ($validated['is_inclusive'] ?? false),
            'mushak_category' => $validated['mushak_category'] ?? null,
            'is_active' => true,
        ]);

        return back()->with('success', 'VAT / Tax rule saved.');
    }
}
