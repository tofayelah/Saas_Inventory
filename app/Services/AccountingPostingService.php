<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\FinancialAccount;
use App\Models\IncomeRecord;
use App\Models\JournalEntry;
use App\Models\Payroll;
use App\Models\Product;
use App\Models\ProductReturn;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\SalesOrder;
use App\Models\ServiceTicket;
use App\Models\StockMovement;
use App\Models\Supplier;

class AccountingPostingService
{
    public function __construct(
        protected AccountingService $accountingService
    ) {}

    /**
     * Resolve default COA map keyed by account_code, auto-provisioning missing default accounts safely.
     *
     * @return array<string, int>
     */
    protected function resolveAccountMap(int $teamId): array
    {
        $this->accountingService->ensureDefaultAccounts($teamId);

        $map = ChartOfAccount::where('team_id', $teamId)
            ->pluck('id', 'account_code')
            ->toArray();

        // Ensure essential default codes exist even if tenant created custom accounts earlier
        foreach (AccountingService::DEFAULT_ACCOUNTS as $def) {
            if (!isset($map[$def['code']])) {
                $created = ChartOfAccount::create([
                    'team_id' => $teamId,
                    'account_code' => $def['code'],
                    'name' => $def['name'],
                    'type' => $def['type'],
                    'subtype' => $def['subtype'],
                    'is_system' => true,
                    'is_active' => true,
                ]);
                $map[$def['code']] = $created->id;
            }
        }

        return $map;
    }

    protected function liquidityCode(?FinancialAccount $account): string
    {
        return ($account && $account->type === 'cash') ? '1010' : '1020';
    }

    /**
     * Idempotently post a Sales Order / POS Sale into GL (Cash/Bank + AR + Discounts vs Sales Revenue + VAT + COGS/Inventory).
     */
    public function postSalesOrderSale(SalesOrder $order, ?FinancialAccount $primaryAccount = null, ?array $splitPayments = null): ?JournalEntry
    {
        $teamId = (int) $order->team_id;
        $order->loadMissing(['items.product', 'customer']);

        $grossRevenue = round((float) $order->subtotal + (float) $order->shipping_cost, 2);
        $taxAmount = round((float) $order->tax_amount, 2);
        $rawDiscount = round((float) $order->discount_amount, 2);
        $effectiveDiscount = min($rawDiscount, round($grossRevenue + $taxAmount, 2));
        $totalAmount = round(max(0, $grossRevenue + $taxAmount - $effectiveDiscount), 2);

        if ($totalAmount <= 0 && $grossRevenue <= 0) {
            return null;
        }

        $map = $this->resolveAccountMap($teamId);
        $lines = [];

        $paidAmount = round(min($totalAmount, (float) $order->paid_amount), 2);
        $dueAmount = round(max(0, $totalAmount - $paidAmount), 2);

        if ($paidAmount > 0) {
            if (!empty($splitPayments)) {
                $byCode = [];
                foreach ($splitPayments as $sp) {
                    $amt = round((float) ($sp['amount'] ?? 0), 2);
                    if ($amt <= 0) {
                        continue;
                    }
                    $acc = $sp['account'] ?? null;
                    $code = $this->liquidityCode($acc instanceof FinancialAccount ? $acc : null);
                    $byCode[$code] = round(($byCode[$code] ?? 0) + $amt, 2);
                }
                foreach ($byCode as $code => $amt) {
                    $lines[] = [
                        'chart_of_account_id' => $map[$code],
                        'debit' => $amt,
                        'credit' => 0,
                        'memo' => "POS/Sales receipt ({$order->order_number})",
                    ];
                }
            } else {
                $liqCode = $this->liquidityCode($primaryAccount);
                $lines[] = [
                    'chart_of_account_id' => $map[$liqCode],
                    'debit' => $paidAmount,
                    'credit' => 0,
                    'memo' => "Payment received ({$order->order_number})",
                ];
            }
        }

        if ($dueAmount > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['1030'],
                'debit' => $dueAmount,
                'credit' => 0,
                'memo' => "Customer AR ({$order->order_number})",
            ];
        }

        if ($effectiveDiscount > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['4040'],
                'debit' => $effectiveDiscount,
                'credit' => 0,
                'memo' => "Sales discount ({$order->order_number})",
            ];
        }

        if ($grossRevenue > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['4010'],
                'debit' => 0,
                'credit' => $grossRevenue,
                'memo' => "Sales revenue ({$order->order_number})",
            ];
        }

        if ($taxAmount > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['2030'],
                'debit' => 0,
                'credit' => $taxAmount,
                'memo' => "Output VAT payable ({$order->order_number})",
            ];
        }

        // Perpetual COGS vs Inventory valuation
        $cogsTotal = 0.0;
        foreach ($order->items as $item) {
            $unitCost = (float) ($item->product?->cost_price ?? 0);
            if ($unitCost > 0) {
                $cogsTotal += round((float) $item->quantity * $unitCost, 2);
            }
        }
        $cogsTotal = round($cogsTotal, 2);
        if ($cogsTotal > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['5010'],
                'debit' => $cogsTotal,
                'credit' => 0,
                'memo' => "COGS ({$order->order_number})",
            ];
            $lines[] = [
                'chart_of_account_id' => $map['1040'],
                'debit' => 0,
                'credit' => $cogsTotal,
                'memo' => "Inventory reduction ({$order->order_number})",
            ];
        }

        return $this->accountingService->postIdempotent(
            $teamId,
            SalesOrder::class,
            $order->id,
            'sale_recognition',
            [
                'entry_date' => optional($order->order_date)->toDateString() ?? now()->toDateString(),
                'narration' => "Sales recognition for {$order->order_number}",
                'party_type' => $order->customer_id ? 'customer' : null,
                'party_id' => $order->customer_id ?: null,
            ],
            $lines
        );
    }

    /**
     * Post Customer Due Collection into GL (DR Cash/Bank, CR AR 1030).
     */
    public function postCustomerDuePayment(
        int $teamId,
        ?int $customerId,
        FinancialAccount $account,
        float $amount,
        string $eventKey,
        int $refId,
        string $refClass = Customer::class,
        ?string $narration = null
    ): ?JournalEntry {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $map = $this->resolveAccountMap($teamId);
        $liqCode = $this->liquidityCode($account);

        return $this->accountingService->postIdempotent(
            $teamId,
            $refClass,
            $refId,
            $eventKey,
            [
                'entry_date' => now()->toDateString(),
                'narration' => $narration ?: 'Customer due collection',
                'party_type' => $customerId ? 'customer' : null,
                'party_id' => $customerId,
            ],
            [
                ['chart_of_account_id' => $map[$liqCode], 'debit' => $amount, 'credit' => 0, 'memo' => "Receipt via {$account->name}"],
                ['chart_of_account_id' => $map['1030'], 'debit' => 0, 'credit' => $amount, 'memo' => 'Customer AR settled'],
            ]
        );
    }

    /**
     * Post Purchase Receipt into GL (DR Inventory 1040, CR Accounts Payable 2010).
     */
    public function postPurchaseReceipt(PurchaseOrder $order, float $receiptAmount, string $eventKey): ?JournalEntry
    {
        $receiptAmount = round($receiptAmount, 2);
        if ($receiptAmount <= 0) {
            return null;
        }

        $teamId = (int) $order->team_id;
        $map = $this->resolveAccountMap($teamId);

        return $this->accountingService->postIdempotent(
            $teamId,
            PurchaseOrder::class,
            $order->id,
            $eventKey,
            [
                'entry_date' => now()->toDateString(),
                'narration' => "Inventory receipt for {$order->order_number}",
                'party_type' => $order->supplier_id ? 'supplier' : null,
                'party_id' => $order->supplier_id,
            ],
            [
                ['chart_of_account_id' => $map['1040'], 'debit' => $receiptAmount, 'credit' => 0, 'memo' => "Stock receipt ({$order->order_number})"],
                ['chart_of_account_id' => $map['2010'], 'debit' => 0, 'credit' => $receiptAmount, 'memo' => "Vendor AP ({$order->order_number})"],
            ]
        );
    }

    /**
     * Post Vendor Payment into GL (DR AP 2010, CR Cash/Bank).
     */
    public function postVendorDuePayment(
        int $teamId,
        ?int $supplierId,
        FinancialAccount $account,
        float $amount,
        string $eventKey,
        int $refId,
        string $refClass = Supplier::class,
        ?string $narration = null
    ): ?JournalEntry {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $map = $this->resolveAccountMap($teamId);
        $liqCode = $this->liquidityCode($account);

        return $this->accountingService->postIdempotent(
            $teamId,
            $refClass,
            $refId,
            $eventKey,
            [
                'entry_date' => now()->toDateString(),
                'narration' => $narration ?: 'Vendor due settlement',
                'party_type' => $supplierId ? 'supplier' : null,
                'party_id' => $supplierId,
            ],
            [
                ['chart_of_account_id' => $map['2010'], 'debit' => $amount, 'credit' => 0, 'memo' => 'Vendor AP settlement'],
                ['chart_of_account_id' => $map[$liqCode], 'debit' => 0, 'credit' => $amount, 'memo' => "Disbursement via {$account->name}"],
            ]
        );
    }

    /**
     * Post Daily Operating Expense into GL (DR Operating Expense 5030/5040/5050/5070, CR Cash/Bank).
     */
    public function postExpenseRecorded(Expense $expense): ?JournalEntry
    {
        $amount = round((float) $expense->amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $teamId = (int) $expense->team_id;
        $map = $this->resolveAccountMap($teamId);
        $expense->loadMissing(['financialAccount', 'category']);

        $liqCode = $this->liquidityCode($expense->financialAccount);
        $catName = strtolower((string) ($expense->category?->name ?? $expense->title));

        $expCode = match (true) {
            str_contains($catName, 'rent') => '5040',
            str_contains($catName, 'utilit') || str_contains($catName, 'internet') || str_contains($catName, 'electric') => '5050',
            str_contains($catName, 'ta/da') || str_contains($catName, 'convey') || str_contains($catName, 'travel') => '5030',
            str_contains($catName, 'salar') || str_contains($catName, 'wage') => '5020',
            default => '5070',
        };

        return $this->accountingService->postIdempotent(
            $teamId,
            Expense::class,
            $expense->id,
            'expense_recorded',
            [
                'entry_date' => optional($expense->expense_date)->toDateString() ?? now()->toDateString(),
                'narration' => "Expense {$expense->expense_number}: {$expense->title}",
                'party_type' => $expense->employee_id ? 'employee' : null,
                'party_id' => $expense->employee_id ?: null,
            ],
            [
                ['chart_of_account_id' => $map[$expCode], 'debit' => $amount, 'credit' => 0, 'memo' => $expense->title],
                ['chart_of_account_id' => $map[$liqCode], 'debit' => 0, 'credit' => $amount, 'memo' => "Paid via " . ($expense->financialAccount?->name ?? 'Cash')],
            ]
        );
    }

    /**
     * Post Paid Payroll into GL (DR Staff Salaries 5020, CR Cash/Bank).
     */
    public function postPayrollPaid(Payroll $payroll): ?JournalEntry
    {
        $amount = round((float) $payroll->net_salary, 2);
        if ($amount <= 0) {
            return null;
        }

        $teamId = (int) $payroll->team_id;
        $map = $this->resolveAccountMap($teamId);
        $payroll->loadMissing(['financialAccount', 'employee']);
        $liqCode = $this->liquidityCode($payroll->financialAccount);

        return $this->accountingService->postIdempotent(
            $teamId,
            Payroll::class,
            $payroll->id,
            'payroll_paid',
            [
                'entry_date' => $payroll->payment_date ?? now()->toDateString(),
                'narration' => "Payroll {$payroll->payroll_number} ({$payroll->month_year})",
                'party_type' => $payroll->employee_id ? 'employee' : null,
                'party_id' => $payroll->employee_id ?: null,
            ],
            [
                ['chart_of_account_id' => $map['5020'], 'debit' => $amount, 'credit' => 0, 'memo' => "Salary disbursement {$payroll->month_year}"],
                ['chart_of_account_id' => $map[$liqCode], 'debit' => 0, 'credit' => $amount, 'memo' => "Payroll payment ({$payroll->payroll_number})"],
            ]
        );
    }

    /**
     * Post Service Ticket Payment into GL (DR Cash/Bank, CR Service Revenue 4020).
     */
    public function postServicePayment(ServiceTicket $ticket, ?FinancialAccount $account, float $amount, string $eventKey): ?JournalEntry
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $teamId = (int) $ticket->team_id;
        $map = $this->resolveAccountMap($teamId);
        $liqCode = $this->liquidityCode($account);

        return $this->accountingService->postIdempotent(
            $teamId,
            ServiceTicket::class,
            $ticket->id,
            $eventKey,
            [
                'entry_date' => now()->toDateString(),
                'narration' => "Service revenue for ticket {$ticket->ticket_number}",
                'party_type' => $ticket->customer_id ? 'customer' : null,
                'party_id' => $ticket->customer_id ?: null,
            ],
            [
                ['chart_of_account_id' => $map[$liqCode], 'debit' => $amount, 'credit' => 0, 'memo' => "Service payment ({$ticket->ticket_number})"],
                ['chart_of_account_id' => $map['4020'], 'debit' => 0, 'credit' => $amount, 'memo' => "Workshop/service revenue ({$ticket->ticket_number})"],
            ]
        );
    }

    /**
     * Post Project Payment into GL (DR Cash/Bank, CR Project Revenue 4030).
     */
    public function postProjectPayment(Project $project, ?FinancialAccount $account, float $amount, string $eventKey): ?JournalEntry
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $teamId = (int) $project->team_id;
        $map = $this->resolveAccountMap($teamId);
        $liqCode = $this->liquidityCode($account);

        return $this->accountingService->postIdempotent(
            $teamId,
            Project::class,
            $project->id,
            $eventKey,
            [
                'entry_date' => now()->toDateString(),
                'narration' => "Project billing receipt for {$project->project_code}",
            ],
            [
                ['chart_of_account_id' => $map[$liqCode], 'debit' => $amount, 'credit' => 0, 'memo' => "Project collection ({$project->project_code})"],
                ['chart_of_account_id' => $map['4030'], 'debit' => 0, 'credit' => $amount, 'memo' => "Project contracting revenue ({$project->project_code})"],
            ]
        );
    }

    /**
     * Post an Accounting Voucher (Payment / Receipt / Contra) into GL idempotently.
     */
    public function postVoucher(AccountingVoucher $voucher): JournalEntry
    {
        $teamId = (int) $voucher->team_id;
        $map = $this->resolveAccountMap($teamId);
        $voucher->loadMissing(['financialAccount', 'targetFinancialAccount']);

        $amount = round((float) $voucher->amount, 2);
        $primaryCoaId = $map[$this->liquidityCode($voucher->financialAccount)];

        if ($voucher->voucher_type === 'contra') {
            $targetCoaId = $map[$this->liquidityCode($voucher->targetFinancialAccount)];
            if ($targetCoaId === $primaryCoaId && isset($map['1020'], $map['1010'])) {
                $targetCoaId = $voucher->targetFinancialAccount?->type === 'cash' ? $map['1010'] : $map['1020'];
            }
            $lines = [
                ['chart_of_account_id' => $targetCoaId, 'debit' => $amount, 'credit' => 0, 'memo' => "Transfer into " . ($voucher->targetFinancialAccount?->name ?? 'Target')],
                ['chart_of_account_id' => $primaryCoaId, 'debit' => 0, 'credit' => $amount, 'memo' => "Transfer from " . ($voucher->financialAccount?->name ?? 'Source')],
            ];
        } elseif ($voucher->voucher_type === 'receipt') {
            $offsetCoaId = $voucher->chart_of_account_id ?: $map['1030'];
            $lines = [
                ['chart_of_account_id' => $primaryCoaId, 'debit' => $amount, 'credit' => 0, 'memo' => "Receipt ({$voucher->voucher_number})"],
                ['chart_of_account_id' => $offsetCoaId, 'debit' => 0, 'credit' => $amount, 'memo' => $voucher->narration ?: "Receipt offset ({$voucher->voucher_number})"],
            ];
        } else {
            // Payment voucher — enforce explicit classification & AP control integrity (C-01)
            $classification = $voucher->payment_classification;
            if ($classification === null) {
                $classification = ($voucher->counterparty_type === 'supplier' && !empty($voucher->counterparty_id))
                    || !empty($voucher->purchase_order_id)
                    ? AccountingVoucher::CLASS_SUPPLIER_PAYMENT
                    : AccountingVoucher::CLASS_GENERAL_PAYMENT;
            }

            if ($classification === AccountingVoucher::CLASS_SUPPLIER_PAYMENT) {
                if ($voucher->counterparty_type !== 'supplier' || empty($voucher->counterparty_id)) {
                    throw new \InvalidArgumentException('Supplier payment voucher requires valid supplier linkage.');
                }

                $supplierExists = Supplier::where('team_id', $teamId)
                    ->where('id', (int) $voucher->counterparty_id)
                    ->exists();
                if (!$supplierExists) {
                    throw new \InvalidArgumentException('Selected supplier does not belong to this tenant.');
                }

                if (!empty($voucher->purchase_order_id)) {
                    $po = PurchaseOrder::where('team_id', $teamId)
                        ->where('id', (int) $voucher->purchase_order_id)
                        ->first();
                    if (!$po || (int) $po->supplier_id !== (int) $voucher->counterparty_id) {
                        throw new \InvalidArgumentException('Linked purchase order does not match the specified supplier.');
                    }
                }

                $apCoaId = $map['2010'] ?? null;
                if (!$apCoaId) {
                    throw new \InvalidArgumentException('Accounts Payable (2010) control account is missing.');
                }

                if ($voucher->chart_of_account_id && (int) $voucher->chart_of_account_id !== (int) $apCoaId) {
                    throw new \InvalidArgumentException('Supplier payment voucher must post to Accounts Payable (2010).');
                }

                $offsetCoaId = (int) $apCoaId;
                $partyType = 'supplier';
                $partyId = (int) $voucher->counterparty_id;
            } elseif ($classification === AccountingVoucher::CLASS_EXPENSE_PAYMENT) {
                if (empty($voucher->chart_of_account_id)) {
                    throw new \InvalidArgumentException('Expense payment voucher requires an expense GL account.');
                }

                $expenseCoa = ChartOfAccount::where('team_id', $teamId)
                    ->where('id', (int) $voucher->chart_of_account_id)
                    ->first();
                if (!$expenseCoa || $expenseCoa->type !== 'expense' || $expenseCoa->account_code === '2010') {
                    throw new \InvalidArgumentException('Expense payment voucher must use a valid tenant expense GL account.');
                }

                $offsetCoaId = (int) $expenseCoa->id;
                $partyType = in_array($voucher->counterparty_type, ['customer', 'employee']) ? $voucher->counterparty_type : null;
                $partyId = $partyType ? $voucher->counterparty_id : null;
            } else {
                // General payment: NEVER debit Accounts Payable (2010)
                $apCoaId = $map['2010'] ?? null;
                $defaultGeneralCoaId = $map['1050'] ?? ($map['5070'] ?? null);

                if (!empty($voucher->chart_of_account_id)) {
                    $coa = ChartOfAccount::where('team_id', $teamId)
                        ->where('id', (int) $voucher->chart_of_account_id)
                        ->first();
                    if (!$coa) {
                        throw new \InvalidArgumentException('Selected GL account does not belong to this tenant.');
                    }
                    if ($coa->account_code === '2010' || ($apCoaId && (int) $coa->id === (int) $apCoaId)) {
                        throw new \InvalidArgumentException('General payment voucher cannot debit Accounts Payable (2010) without Supplier Payment classification.');
                    }
                    $offsetCoaId = (int) $coa->id;
                } elseif ($defaultGeneralCoaId) {
                    $offsetCoaId = (int) $defaultGeneralCoaId;
                } else {
                    throw new \InvalidArgumentException('General payment voucher requires a non-AP offset GL account.');
                }

                $partyType = in_array($voucher->counterparty_type, ['customer', 'employee']) ? $voucher->counterparty_type : null;
                $partyId = $partyType ? $voucher->counterparty_id : null;
            }

            $lines = [
                ['chart_of_account_id' => $offsetCoaId, 'debit' => $amount, 'credit' => 0, 'memo' => $voucher->narration ?: "Payment offset ({$voucher->voucher_number})"],
                ['chart_of_account_id' => $primaryCoaId, 'debit' => 0, 'credit' => $amount, 'memo' => "Payment ({$voucher->voucher_number})"],
            ];
        }

        return $this->accountingService->postIdempotent(
            $teamId,
            AccountingVoucher::class,
            $voucher->id,
            'voucher_posted',
            [
                'entry_date' => optional($voucher->voucher_date)->toDateString() ?? now()->toDateString(),
                'narration' => $voucher->narration ?: ucfirst($voucher->voucher_type) . " Voucher {$voucher->voucher_number}",
                'party_type' => $voucher->voucher_type === 'payment'
                    ? ($partyType ?? null)
                    : (in_array($voucher->counterparty_type, ['customer', 'supplier', 'employee']) ? $voucher->counterparty_type : null),
                'party_id' => $voucher->voucher_type === 'payment'
                    ? ($partyId ?? null)
                    : $voucher->counterparty_id,
            ],
            $lines
        );
    }

    /**
     * Post an Income Record into GL idempotently (DR Cash/Bank, CR Revenue Account).
     */
    public function postIncome(IncomeRecord $income): JournalEntry
    {
        $teamId = (int) $income->team_id;
        $map = $this->resolveAccountMap($teamId);
        $income->loadMissing('financialAccount');

        $amount = round((float) $income->amount, 2);
        $liqCoaId = $map[$this->liquidityCode($income->financialAccount)];
        $revCoaId = $income->chart_of_account_id ?: $map['4010'];

        return $this->accountingService->postIdempotent(
            $teamId,
            IncomeRecord::class,
            $income->id,
            'income_recorded',
            [
                'entry_date' => optional($income->income_date)->toDateString() ?? now()->toDateString(),
                'narration' => "Other income {$income->income_number}: {$income->title}",
            ],
            [
                ['chart_of_account_id' => $liqCoaId, 'debit' => $amount, 'credit' => 0, 'memo' => "Income deposit ({$income->income_number})"],
                ['chart_of_account_id' => $revCoaId, 'debit' => 0, 'credit' => $amount, 'memo' => $income->title],
            ]
        );
    }

    /**
     * Post a Purchase Return / Supplier Debit Note into GL idempotently
     * (DR Accounts Payable 2010 / Prepaid Supplier Credit 1050, CR Inventory 1040).
     */
    public function postPurchaseReturn(PurchaseReturn $return, float $apReductionAmount, float $excessCreditAmount = 0.0): ?JournalEntry
    {
        $apReduction = round(max(0, $apReductionAmount), 2);
        $excessCredit = round(max(0, $excessCreditAmount), 2);
        $totalAmount = round($apReduction + $excessCredit, 2);

        if ($totalAmount <= 0) {
            return null;
        }

        $teamId = (int) $return->team_id;
        $map = $this->resolveAccountMap($teamId);
        $lines = [];

        if ($apReduction > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['2010'],
                'debit' => $apReduction,
                'credit' => 0,
                'memo' => "AP reduction for Purchase Return {$return->return_number}",
            ];
        }

        if ($excessCredit > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['1050'],
                'debit' => $excessCredit,
                'credit' => 0,
                'memo' => "Supplier credit receivable ({$return->return_number})",
            ];
        }

        $lines[] = [
            'chart_of_account_id' => $map['1040'],
            'debit' => 0,
            'credit' => $totalAmount,
            'memo' => "Inventory returned ({$return->return_number})",
        ];

        return $this->accountingService->postIdempotent(
            $teamId,
            PurchaseReturn::class,
            $return->id,
            'purchase_return',
            [
                'entry_date' => optional($return->return_date)->toDateString() ?? now()->toDateString(),
                'narration' => "Purchase Return {$return->return_number}: {$return->reason}",
                'party_type' => $return->supplier_id ? 'supplier' : null,
                'party_id' => $return->supplier_id,
            ],
            $lines
        );
    }

    /**
     * Post Completed Sales Return & Refund/Restocking into GL idempotently
     * (DR Sales Revenue 4010, CR AR 1030 / Cash-Bank 1010-1020 / Customer Advances 2020; DR Inventory 1040, CR COGS 5010).
     */
    public function postSalesReturn(
        ProductReturn $return,
        float $dueOffsetAmount,
        float $cashOrBankRefundAmount,
        float $creditNoteAmount,
        float $restockCostAmount,
        ?FinancialAccount $refundAccount = null,
        ?string $fallbackLiquidityCode = null
    ): ?JournalEntry {
        $dueOffset = round(max(0, $dueOffsetAmount), 2);
        $cashBank = round(max(0, $cashOrBankRefundAmount), 2);
        $creditNote = round(max(0, $creditNoteAmount), 2);
        $restockCost = round(max(0, $restockCostAmount), 2);
        $refundTotal = round($dueOffset + $cashBank + $creditNote, 2);

        if ($refundTotal <= 0 && $restockCost <= 0) {
            return null;
        }

        $teamId = (int) $return->team_id;
        $map = $this->resolveAccountMap($teamId);
        $lines = [];

        if ($refundTotal > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['4010'],
                'debit' => $refundTotal,
                'credit' => 0,
                'memo' => "Sales return reversal ({$return->return_number})",
            ];
        }

        if ($dueOffset > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['1030'],
                'debit' => 0,
                'credit' => $dueOffset,
                'memo' => "Customer AR offset ({$return->return_number})",
            ];
        }

        if ($cashBank > 0) {
            $liqCode = $refundAccount ? $this->liquidityCode($refundAccount) : ($fallbackLiquidityCode ?: '1010');
            $lines[] = [
                'chart_of_account_id' => $map[$liqCode],
                'debit' => 0,
                'credit' => $cashBank,
                'memo' => $refundAccount
                    ? "Refund paid from {$refundAccount->name} ({$return->return_number})"
                    : "Customer refund ({$return->return_number})",
            ];
        }

        if ($creditNote > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['2020'],
                'debit' => 0,
                'credit' => $creditNote,
                'memo' => "Customer store credit / replacement ({$return->return_number})",
            ];
        }

        if ($restockCost > 0) {
            $lines[] = [
                'chart_of_account_id' => $map['1040'],
                'debit' => $restockCost,
                'credit' => 0,
                'memo' => "Restocked return inventory ({$return->return_number})",
            ];
            $lines[] = [
                'chart_of_account_id' => $map['5010'],
                'debit' => 0,
                'credit' => $restockCost,
                'memo' => "COGS reversal on restocked return ({$return->return_number})",
            ];
        }

        return $this->accountingService->postIdempotent(
            $teamId,
            ProductReturn::class,
            $return->id,
            'sales_return_complete',
            [
                'entry_date' => optional($return->processed_at)->toDateString() ?? now()->toDateString(),
                'narration' => "Sales Return {$return->return_number}: {$return->reason}",
                'party_type' => $return->customer_id ? 'customer' : null,
                'party_id' => $return->customer_id,
            ],
            $lines
        );
    }

    /**
     * Post Initial Opening Stock Allocation into GL idempotently (DR Inventory 1040, CR Retained Earnings 3020).
     */
    public function postInventoryOpeningStock(Product $product, StockMovement $movement, float $openingValue): ?JournalEntry
    {
        $openingValue = round($openingValue, 2);
        if ($openingValue <= 0) {
            return null;
        }

        $teamId = (int) $product->team_id;
        $map = $this->resolveAccountMap($teamId);

        return $this->accountingService->postIdempotent(
            $teamId,
            StockMovement::class,
            $movement->id,
            'opening_stock',
            [
                'entry_date' => optional($movement->created_at)->toDateString() ?? now()->toDateString(),
                'narration' => "Opening stock allocation for {$product->sku} ({$product->name})",
            ],
            [
                ['chart_of_account_id' => $map['1040'], 'debit' => $openingValue, 'credit' => 0, 'memo' => "Opening inventory ({$product->sku})"],
                ['chart_of_account_id' => $map['3020'], 'debit' => 0, 'credit' => $openingValue, 'memo' => "Opening inventory equity ({$product->sku})"],
            ]
        );
    }

    /**
     * Post Manual / Cycle-Count Stock Adjustment into GL idempotently (Inventory 1040 <-> Overheads/Shrinkage 5070).
     */
    public function postStockAdjustment(StockMovement $movement, Product $product, float $deltaQty, float $unitCost): ?JournalEntry
    {
        $adjValue = round(abs($deltaQty) * max(0, $unitCost), 2);
        if ($adjValue <= 0 || $deltaQty == 0.0) {
            return null;
        }

        $teamId = (int) $product->team_id;
        $map = $this->resolveAccountMap($teamId);

        $lines = $deltaQty < 0
            ? [
                ['chart_of_account_id' => $map['5070'], 'debit' => $adjValue, 'credit' => 0, 'memo' => "Inventory write-off ({$product->sku}): {$movement->reason}"],
                ['chart_of_account_id' => $map['1040'], 'debit' => 0, 'credit' => $adjValue, 'memo' => "Stock reduction ({$product->sku})"],
            ]
            : [
                ['chart_of_account_id' => $map['1040'], 'debit' => $adjValue, 'credit' => 0, 'memo' => "Stock surplus count ({$product->sku}): {$movement->reason}"],
                ['chart_of_account_id' => $map['5070'], 'debit' => 0, 'credit' => $adjValue, 'memo' => "Inventory count variance recovery ({$product->sku})"],
            ];

        return $this->accountingService->postIdempotent(
            $teamId,
            StockMovement::class,
            $movement->id,
            'stock_adjustment',
            [
                'entry_date' => optional($movement->created_at)->toDateString() ?? now()->toDateString(),
                'narration' => "Stock adjustment for {$product->sku}: {$movement->reason}",
            ],
            $lines
        );
    }
}
