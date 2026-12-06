@php
    $currency = $team->currency_symbol ?? '৳';
    $payments = $order->relationLoaded('payments') ? $order->payments : collect();
    $tendered = $order->tendered_amount !== null ? (float) $order->tendered_amount : (float) $order->paid_amount;
    $change = $order->change_amount !== null ? (float) $order->change_amount : max(0, $tendered - (float) $order->paid_amount);
    $due = max(0, (float) $order->total_amount - (float) $order->paid_amount);
    $formatMethod = static function (?string $method): string {
        $norm = strtolower(trim((string) $method));
        return match ($norm) {
            'cash' => 'Cash',
            'bank', 'card' => 'Card / Bank',
            'mfs', 'mobile_banking', 'bkash', 'nagad', 'rocket' => 'MFS',
            '' => 'Payment',
            default => strtoupper(str_replace('_', ' ', $norm)),
        };
    };
    $singleCashOnly = $payments->count() === 1
        && strtolower(trim((string) ($payments->first()->payment_method ?? ''))) === 'cash';
@endphp
<table class="sw-tot-table">
    <tr>
        <td class="text-left">Payment Status:</td>
        <td class="text-right font-bold">
            @if($order->payment_status === 'paid')
                <span style="color: #15803d;">PAID</span>
            @elseif(in_array($order->payment_status, ['partially_paid', 'partial'], true))
                <span style="color: #b45309;">PARTIALLY PAID</span>
            @else
                <span style="color: #dc2626;">DUE / UNPAID</span>
            @endif
        </td>
    </tr>
    @if($payments->isNotEmpty())
        @foreach($payments as $leg)
        <tr>
            <td class="text-left">
                {{ $formatMethod($leg->payment_method) }}@if(!empty($leg->reference)) ({{ $leg->reference }})@endif:
            </td>
            <td class="text-right font-bold">{{ $currency }}{{ number_format((float) $leg->amount, 2) }}</td>
        </tr>
        @endforeach
        @if($tendered > 0 && ($singleCashOnly || $payments->count() > 1 || $change > 0))
        <tr>
            <td class="text-left">{{ $singleCashOnly ? 'Cash Tendered:' : 'Total Tendered:' }}</td>
            <td class="text-right font-bold">{{ $currency }}{{ number_format($tendered, 2) }}</td>
        </tr>
        @endif
    @elseif($tendered > 0)
        <tr>
            <td class="text-left">Tendered Amount:</td>
            <td class="text-right font-bold">{{ $currency }}{{ number_format($tendered, 2) }}</td>
        </tr>
    @endif
    <tr>
        <td class="text-left">Paid Amount:</td>
        <td class="text-right font-bold">{{ $currency }}{{ number_format((float) $order->paid_amount, 2) }}</td>
    </tr>
    @if($change > 0)
    <tr style="color: #15803d;">
        <td class="text-left font-bold">Change / Return:</td>
        <td class="text-right font-bold">{{ $currency }}{{ number_format($change, 2) }}</td>
    </tr>
    @endif
    @if($due > 0)
    <tr style="color: #dc2626;">
        <td class="text-left font-bold">Due Remaining:</td>
        <td class="text-right font-bold">{{ $currency }}{{ number_format($due, 2) }}</td>
    </tr>
    @endif
</table>
