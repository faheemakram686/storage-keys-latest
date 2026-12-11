<?php

namespace App\Services\CustomerApp;

use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Collection;

/**
 * Read-only figures for the customer mobile app: amount due, invoice
 * counts and the invoices a customer still has to pay.
 */
class CustomerAppService
{
    public const CURRENCY = 'AED';

    /**
     * All live invoices of a customer with their payments loaded and the
     * balance worked out (no writes to the database).
     */
    public function invoicesWithBalance(int $customerId, ?int $contractId = null): Collection
    {
        $query = Invoice::with(Invoice::paymentStatusRelations())
            ->where('customer_id', $customerId)
            ->where('is_deleted', 0);

        if ($contractId) {
            $query->where('contract_id', $contractId);
        }

        return $query->orderBy('id', 'DESC')->get()->each(function (Invoice $invoice) {
            $invoice->applyResolvedPaymentStatus();
            $invoice->setAttribute('paid_amount', $invoice->paidAmount());
            $invoice->setAttribute('balance_amount', $invoice->balanceAmount());
        });
    }

    /** Invoices with money still owed, the earliest due date first. */
    public function pendingInvoices(int $customerId, ?int $contractId = null): Collection
    {
        return $this->invoicesWithBalance($customerId, $contractId)
            ->filter(fn (Invoice $invoice) => $invoice->balanceAmount() > 0)
            ->sortBy(fn (Invoice $invoice) => $invoice->due_date ?: '9999-12-31')
            ->values();
    }

    /** Short invoice shape for lists such as "pending invoices". */
    public function invoiceSummary(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_no' => $invoice->invoice_no,
            'contract_id' => $invoice->contract_id,
            'invoice_date' => $invoice->invoice_date,
            'due_date' => $invoice->due_date,
            'grand_total' => round((float) $invoice->grand_total, 2),
            'paid_amount' => $invoice->paidAmount(),
            'balance_amount' => $invoice->balanceAmount(),
            'payment_status' => $invoice->payment_status,
            'currency' => self::CURRENCY,
        ];
    }

    /** Counts for the All / Unpaid / Paid tabs of the invoices screen. */
    public function invoiceCounts(Collection $invoices): array
    {
        $unpaid = $invoices->filter(fn (Invoice $invoice) => $invoice->balanceAmount() > 0)->count();

        return [
            'all' => $invoices->count(),
            'unpaid' => $unpaid,
            'paid' => $invoices->count() - $unpaid,
        ];
    }

    /** Figures for the home screen. */
    public function dashboardSummary(int $customerId): array
    {
        $invoices = $this->invoicesWithBalance($customerId);
        $pending = $invoices
            ->filter(fn (Invoice $invoice) => $invoice->balanceAmount() > 0)
            ->sortBy(fn (Invoice $invoice) => $invoice->due_date ?: '9999-12-31')
            ->values();

        $contracts = Contract::where('customer_id', $customerId)->where('is_deleted', 0);

        return [
            'currency' => self::CURRENCY,
            'amount_due' => round((float) $pending->sum(fn (Invoice $invoice) => $invoice->balanceAmount()), 2),
            'next_due_invoice' => $pending->isNotEmpty() ? $this->invoiceSummary($pending->first()) : null,
            'counts' => [
                'contracts' => (clone $contracts)->count(),
                'signed_contracts' => (clone $contracts)->where('is_signed', 1)->count(),
                'invoices' => $invoices->count(),
                'unpaid_invoices' => $pending->count(),
                'orders' => Order::where('customer_id', $customerId)->where('is_deleted', 0)->count(),
                'payments' => Payment::where('customer_id', $customerId)->where('is_deleted', 0)->count(),
            ],
        ];
    }
}
