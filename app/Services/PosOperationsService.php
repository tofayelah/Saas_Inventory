<?php

namespace App\Services;

use App\Exceptions\InvalidStockOperationException;
use App\Models\FinancialAccount;
use App\Models\PosCashMovement;
use App\Models\PosShift;
use App\Models\SalesOrder;
use App\Models\SalesOrderPayment;
use App\Models\TaxRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PosOperationsService
{
    public const DEFAULT_TAX_RULES = [
        ['code' => 'VAT-0', 'name' => 'VAT Exempt (0%)', 'rate_percentage' => 0.000, 'is_inclusive' => false, 'is_default' => false, 'mushak_category' => 'Exempt Supply'],
        ['code' => 'VAT-15-EX', 'name' => 'Standard BD VAT 15% (Exclusive)', 'rate_percentage' => 15.000, 'is_inclusive' => false, 'is_default' => true, 'mushak_category' => 'Standard Rate (Mushak 6.3)'],
        ['code' => 'VAT-15-IN', 'name' => 'Standard BD VAT 15% (Inclusive)', 'rate_percentage' => 15.000, 'is_inclusive' => true, 'is_default' => false, 'mushak_category' => 'Standard Rate Inclusive'],
        ['code' => 'VAT-5-TR', 'name' => 'Trading VAT 5% (Exclusive)', 'rate_percentage' => 5.000, 'is_inclusive' => false, 'is_default' => false, 'mushak_category' => 'Commercial Trading 5%'],
        ['code' => 'VAT-7.5-SV', 'name' => 'Service VAT 7.5% (Exclusive)', 'rate_percentage' => 7.500, 'is_inclusive' => false, 'is_default' => false, 'mushak_category' => 'Specified Service'],
    ];

    public function ensureDefaultTaxRules(int $teamId): void
    {
        if (TaxRule::withoutGlobalScopes()->where('team_id', $teamId)->exists()) {
            return;
        }

        foreach (self::DEFAULT_TAX_RULES as $rule) {
            TaxRule::create([
                'team_id' => $teamId,
                'code' => $rule['code'],
                'name' => $rule['name'],
                'rate_percentage' => $rule['rate_percentage'],
                'is_inclusive' => $rule['is_inclusive'],
                'is_default' => $rule['is_default'],
                'mushak_category' => $rule['mushak_category'],
                'is_active' => true,
            ]);
        }
    }

    /**
     * Compute Bangladesh VAT breakdown for either VAT-inclusive or VAT-exclusive amounts.
     */
    public function calculateVatBreakdown(float $amount, TaxRule $rule): array
    {
        $rate = max(0, (float) $rule->rate_percentage);
        if ($rate <= 0) {
            return ['taxable_amount' => round($amount, 2), 'tax_amount' => 0.00, 'gross_total' => round($amount, 2)];
        }

        if ($rule->is_inclusive) {
            $taxable = round($amount / (1 + ($rate / 100)), 2);
            $tax = round($amount - $taxable, 2);
            return ['taxable_amount' => $taxable, 'tax_amount' => $tax, 'gross_total' => round($amount, 2)];
        }

        $tax = round($amount * ($rate / 100), 2);
        return ['taxable_amount' => round($amount, 2), 'tax_amount' => $tax, 'gross_total' => round($amount + $tax, 2)];
    }

    public function openShift(int $teamId, array $data): PosShift
    {
        $userId = (int) ($data['user_id'] ?? Auth::id());
        $existingOpen = PosShift::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->first();

        if ($existingOpen) {
            throw new InvalidStockOperationException("Cashier already has open shift {$existingOpen->shift_number}. Close it first.");
        }

        return DB::transaction(function () use ($teamId, $userId, $data) {
            $prefix = 'SHF-' . date('Ymd') . '-';
            $last = PosShift::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('shift_number', 'like', "{$prefix}%")
                ->latest('id')
                ->lockForUpdate()
                ->first();
            $next = $last && preg_match('/(\d+)$/', $last->shift_number, $m) ? ((int) $m[1]) + 1 : 1;
            $shiftNumber = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);

            $openingCash = max(0, (float) ($data['opening_cash'] ?? 0));

            $shift = PosShift::create([
                'team_id' => $teamId,
                'warehouse_id' => !empty($data['warehouse_id']) ? (int) $data['warehouse_id'] : null,
                'user_id' => $userId,
                'shift_number' => $shiftNumber,
                'opened_at' => now(),
                'opening_cash' => $openingCash,
                'expected_cash' => $openingCash,
                'status' => 'open',
                'notes' => $data['notes'] ?? null,
            ]);

            if ($openingCash > 0) {
                PosCashMovement::create([
                    'team_id' => $teamId,
                    'pos_shift_id' => $shift->id,
                    'user_id' => $userId,
                    'movement_type' => 'opening',
                    'amount' => $openingCash,
                    'reason' => 'Opening float',
                    'reference_number' => $shiftNumber,
                ]);
            }

            return $shift;
        });
    }

    public function recordCashMovement(int $teamId, PosShift $shift, string $type, float $amount, ?string $reason = null, ?string $ref = null): PosCashMovement
    {
        if ((int) $shift->team_id !== $teamId) {
            throw new \InvalidArgumentException('Shift does not belong to active tenant.');
        }

        return DB::transaction(function () use ($teamId, $shift, $type, $amount, $reason, $ref) {
            $locked = PosShift::withoutGlobalScopes()->where('team_id', $teamId)->lockForUpdate()->findOrFail($shift->id);
            if ($locked->status !== 'open') {
                throw new InvalidStockOperationException("Shift {$locked->shift_number} is already closed.");
            }

            $movement = PosCashMovement::create([
                'team_id' => $teamId,
                'pos_shift_id' => $locked->id,
                'user_id' => Auth::id(),
                'movement_type' => $type,
                'amount' => abs($amount),
                'reason' => $reason,
                'reference_number' => $ref,
            ]);

            if (in_array($type, ['sale_cash', 'cash_in'], true)) {
                $locked->increment('expected_cash', abs($amount));
            } elseif (in_array($type, ['cash_out', 'refund'], true)) {
                $locked->decrement('expected_cash', abs($amount));
            }

            return $movement;
        });
    }

    public function closeShift(int $teamId, PosShift $shift, float $closingCash, ?string $notes = null): PosShift
    {
        if ((int) $shift->team_id !== $teamId) {
            throw new \InvalidArgumentException('Shift does not belong to active tenant.');
        }

        return DB::transaction(function () use ($teamId, $shift, $closingCash, $notes) {
            $locked = PosShift::withoutGlobalScopes()->where('team_id', $teamId)->lockForUpdate()->findOrFail($shift->id);
            if ($locked->status === 'closed') {
                throw new InvalidStockOperationException("Shift {$locked->shift_number} is already closed.");
            }

            $expected = (float) $locked->expected_cash;
            $variance = round($closingCash - $expected, 2);

            $locked->update([
                'closed_at' => now(),
                'closing_cash' => round($closingCash, 2),
                'cash_variance' => $variance,
                'status' => 'closed',
                'notes' => $notes ?? $locked->notes,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Persist one or more split payment receipts and deposit to each FinancialAccount.
     */
    public function recordOrderPayments(int $teamId, SalesOrder $order, array $paymentLegs, ?PosShift $shift = null): array
    {
        $created = [];
        $cashCollected = 0.0;

        foreach ($paymentLegs as $leg) {
            $amount = round((float) ($leg['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }

            $account = null;
            if (!empty($leg['financial_account_id'])) {
                $account = FinancialAccount::where('team_id', $teamId)->find((int) $leg['financial_account_id']);
            }
            if (!$account) {
                $account = FinancialAccount::where('team_id', $teamId)->where('is_active', true)->where('is_default', true)->first()
                    ?? FinancialAccount::where('team_id', $teamId)->where('is_active', true)->first();
            }

            $method = strtolower(trim((string) ($leg['payment_method'] ?? ($account?->type ?? 'cash'))));

            $prefix = 'RCPT-' . date('Ymd') . '-';
            $last = SalesOrderPayment::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('receipt_number', 'like', "{$prefix}%")
                ->latest('id')
                ->lockForUpdate()
                ->first();
            $next = $last && preg_match('/(\d+)$/', $last->receipt_number, $m) ? ((int) $m[1]) + 1 : 1;
            $receiptNo = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);

            if ($account) {
                $account->deposit($amount, [
                    'reference_type' => SalesOrder::class,
                    'reference_id' => $order->id,
                    'reference_number' => $leg['reference'] ?? $receiptNo,
                    'description' => "POS / Sale receipt {$receiptNo} ({$method}) for {$order->order_number}",
                ]);
            }

            $payment = SalesOrderPayment::create([
                'team_id' => $teamId,
                'sales_order_id' => $order->id,
                'pos_shift_id' => $shift?->id,
                'financial_account_id' => $account?->id,
                'receipt_number' => $receiptNo,
                'payment_method' => $method,
                'amount' => $amount,
                'reference' => $leg['reference'] ?? null,
                'paid_at' => now(),
                'received_by' => Auth::id(),
            ]);

            if ($method === 'cash') {
                $cashCollected += $amount;
            }

            $created[] = $payment;
        }

        if ($shift && $shift->status === 'open') {
            $shift->increment('total_sales', (float) $order->total_amount);
            if ($cashCollected > 0) {
                $this->recordCashMovement($teamId, $shift, 'sale_cash', $cashCollected, "Cash sale {$order->order_number}", $order->order_number);
            }
        }

        return $created;
    }
}
