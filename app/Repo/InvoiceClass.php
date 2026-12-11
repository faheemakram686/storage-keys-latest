<?php
namespace App\Repo;
use App\IPPReferenceType;
use App\Models\Contact;
use App\Models\Contract;
use App\Models\Country;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Repo\Interfaces\ContactInterface;

use App\Repo\Interfaces\ContractInterface;
use App\Repo\Interfaces\InvoiceInterface;
use App\Services\StorageUnitStatusService;
use App\Services\ZapierService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use QuickBooksOnline\API\Core\OAuth\OAuth2\OAuth2LoginHelper;
use QuickBooksOnline\API\DataService\DataService;

class InvoiceClass implements InvoiceInterface {

    /** @var StorageUnitStatusService */
    protected $unitStatus;

    public function __construct(?StorageUnitStatusService $unitStatus = null)
    {
        $this->unitStatus = $unitStatus ?: app(StorageUnitStatusService::class);
    }

    public function saveInvoice($request)
    {
        if ($error = $this->validateCustomRecurring($request)) {
            return response()->json(['errors' => $error], 200);
        }

        $invoice =new Invoice();
        $invoice->customer_id = $request->customer_id;
        $invoice->type = $request->invoice_type;
        $invoice->contract_id = $request->contract_id;
        $invoice->order_id = $request->order_id;
        $invoice->recurring = $request->recurring;
        $invoice->no_cycle = $this->resolveNoCycle($request);
        $this->applyRecurringSettings($invoice, $request);
        $invoice->invoice_date = $request->invoice_date;
        $invoice->invoice_no = $request->invoice_no;
        $invoice->user_id = $request->sale_agent;
        $this->applyVatTotals($invoice, $request);
        $invoice->due_date = $request->due_date;
        $invoice->note = $request->note;
        $invoice->remarks = $request->remarks;
        $invoice->payment_method = $request->payment_method;
        $invoice->status = $request->status;
        if($invoice->save()){
                if ($request->invoiceItems)
                {
                    for($i =0; $i < count($request->invoiceItems['id']);$i++)
                    {
                            $invoiceItem = new InvoiceItem();
                            $invoiceItem->invoice_id  = $invoice->id;
                            $invoiceItem->item_id = $request->invoiceItems['id'][$i];
                            $invoiceItem->category = $request->invoiceItems['cat'][$i];
                            $invoiceItem->item_name = $request->invoiceItems['name'][$i];
                            $invoiceItem->quantity = $request->invoiceItems['qty'][$i];
                            $invoiceItem->unit = $request->invoiceItems['unit'][$i];
                            $invoiceItem->unit_price = (float)$request->invoiceItems['amount'][$i];
                            $invoiceItem->total_price = (float)$request->invoiceItems['total'][$i];
                            $invoiceItem->save();
                    }
                }

            if ($invoice->contract_id) {
                $contract = Contract::find($invoice->contract_id);
                if ($contract) {
                    $this->unitStatus->recalculateForContract($contract, 'invoice.created');
                }
            }

            $this->syncInvoiceToZapier($invoice->id);

            return response()->json(['success' => 'Record save successfully'], 200);

            }

    }

    /**
     * Push a saved invoice (with line items) to the Zapier invoice webhook.
     *
     * @param  int|\App\Models\Invoice  $invoice
     */
    public function syncInvoiceToZapier($invoice): bool
    {
        $invoiceId = $invoice instanceof Invoice ? $invoice->id : (int) $invoice;

        $invoice = Invoice::with([
            'invoiceItems.productdetail',
            'invoiceItems.termsdetail',
            'invoiceItems.addOndetail',
            'customer',
        ])->find($invoiceId);

        if (!$invoice) {
            \Log::warning("Zapier invoice sync skipped: invoice #{$invoiceId} not found.");
            return false;
        }

        if ($invoice->invoiceItems->isEmpty()) {
            \Log::info("Invoice #{$invoice->id} has no items yet. Zapier sync skipped.");
            return false;
        }

        $payload = [
            'invoice' => [
                'id' => $invoice->id,
                'customer_id' => optional($invoice->customer)->q_customer_id,
                'type' => $invoice->type,
                'contract_id' => $invoice->contract_id,
                'order_id' => $invoice->order_id,
                'recurring' => $invoice->recurring,
                'no_cycle' => $invoice->no_cycle,
                'duration' => $invoice->duration,
                'duration_type' => $invoice->duration_type,
                'invoice_date' => $invoice->invoice_date,
                'invoice_no' => $invoice->invoice_no,
                'user_id' => $invoice->user_id,
                'sub_total' => $invoice->sub_total,
                'vat' => $invoice->vat,
                'grand_total' => $invoice->grand_total,
                'due_date' => $invoice->due_date,
                'note' => $invoice->note,
                'remarks' => $invoice->remarks,
                'payment_method' => $invoice->payment_method,
                'status' => $invoice->status,
                'parent_invoice_id' => $invoice->parent_invoice_id,
            ],
            'invoiceItems' => $invoice->invoiceItems->map(function ($item) {
                $itemId = match ($item->category) {
                    'product'       => optional($item->productdetail)->q_product_id,
                    'addon'         => optional($item->addOndetail)->q_service_id,
                    'storage_unit'  => optional($item->termsdetail)->q_service_id,
                    default         => null,
                };
                return [
                    'id' => $item->id,
                    'invoice_id' => $item->invoice_id,
                    'item_id' => $itemId,
                    'category' => $item->category,
                    'item_name' => $item->item_name,
                    'quantity' => $item->quantity,
                    'unit' => $item->unit,
                    'unit_price' => $item->unit_price,
                    'total_price' => $item->total_price,
                ];
            })->toArray(),
        ];

        return app(ZapierService::class)->send('invoice', $payload);
    }
    public function convertInvoice($request)
    {

        $invoiceNumber = Invoice::generateInvoiceNumber();
        $invoice =new Invoice();
        $invoice->customer_id = $request['contract'][0]->customer_id;
        $invoice->estimate_id = $request['contract'][0]->estimate_id;
        $invoice->contract_id = $request['contract'][0]->id;
        $invoice->invoice_date = $request['contract'][0]->start_date;
        $invoice->invoice_no = $invoiceNumber;
        $invoice->due_date = $request['contract'][0]->end_date;
        $invoice->note = $request['contract'][0]->description;
        $invoice->status = 1;
        if($invoice->save()){
            return response()->json(['success' => 'Record save successfully'], 200);
        }
    }

    public function getAllInvoices()
    {
        $invoices = Invoice::with(array_merge([
            'customer',
            'estimate.storageunit',
            'estimate.estimateStorageUnits.storageunit',
            'contract',
            'order',
        ], Invoice::paymentStatusRelations()))
            ->where('is_deleted', 0)
            ->orderBy('id', 'DESC')
            ->get();

        $pendingCount = 0;
        $totalBalance = 0;

        $invoices->each(function ($invoice) use (&$pendingCount, &$totalBalance) {
            $invoice->applyResolvedPaymentStatus();
            $balance = $invoice->balanceAmount();
            $invoice->setAttribute('balance', $balance);
            $invoice->setAttribute('recurring_interval_label', $invoice->recurringIntervalLabel());
            $invoice->setAttribute('months_overdue', $invoice->monthsOverdue());

            if ($balance > 0) {
                $pendingCount++;
                $totalBalance += $balance;
            }
        });

        return [
            'invoices' => $invoices,
            'summary' => [
                'pending_count' => $pendingCount,
                'total_balance' => round($totalBalance, 2),
            ],
        ];
    }
    public function getCustomerInvoices($customerid)
    {
        $invoices = Invoice::with(array_merge([
            'customer',
            'estimate.storageunit',
            'estimate.estimateStorageUnits.storageunit',
            'contract',
            'order',
        ], Invoice::paymentStatusRelations()))
            ->where('customer_id', $customerid)
            ->where('is_deleted', 0)
            ->orderBy('id', 'DESC')
            ->get();

        $invoices->each(function ($invoice) {
            $invoice->syncPaymentStatus();
            $invoice->setAttribute('recurring_interval_label', $invoice->recurringIntervalLabel());
            $invoice->setAttribute('months_overdue', $invoice->monthsOverdue());
            $invoice->setAttribute('paid_amount', $invoice->paidAmount());
            $invoice->setAttribute('balance_amount', $invoice->balanceAmount());
        });

        return $invoices;
    }
    public function getCustomerInvoicesApi($customerid, $status = null)
    {
        try {
            $invoices = Invoice::with(array_merge([
                'invoiceItems',
                'customer',
                'estimate.storageunit',
                'estimate.estimateStorageUnits.storageunit',
                'contract',
            ], Invoice::paymentStatusRelations()))
                ->where('customer_id', $customerid)
                ->where('is_deleted', 0)
                ->orderBy('id', 'DESC')
                ->get();

            $invoices->each(function ($invoice) {
                $invoice->syncPaymentStatus();
                $invoice->setAttribute('recurring_interval_label', $invoice->recurringIntervalLabel());
                $invoice->setAttribute('months_overdue', $invoice->monthsOverdue());
                $invoice->setAttribute('paid_amount', $invoice->paidAmount());
                $invoice->setAttribute('balance_amount', $invoice->balanceAmount());
                $invoice->setAttribute('vat_amount', $invoice->vatAmount());
                $invoice->setAttribute('currency', \App\Services\CustomerApp\CustomerAppService::CURRENCY);
            });

            // Counts for the All / Unpaid / Paid tabs, before any filter.
            $counts = app(\App\Services\CustomerApp\CustomerAppService::class)->invoiceCounts($invoices);

            if ($status === 'unpaid') {
                $invoices = $invoices->filter(fn ($invoice) => $invoice->balanceAmount() > 0)->values();
            } elseif ($status === 'paid') {
                $invoices = $invoices->filter(fn ($invoice) => $invoice->balanceAmount() <= 0)->values();
            }

            return response()->json([
                'Invoices' => $invoices,
                'counts' => $counts,
                'status' => true,
                'message' => 'Customer Invoices',
            ], 200);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => false,
                'message' => $th->getMessage()
            ], 500);

        }

    }
    public function deleteInvoice($id)
    {
        $country=Invoice::find($id);
        $country->is_deleted=1;
        $country->save();
        return 1;

    }

    public function editInvoice($id)
    {
        $invoices = Invoice::with(array_merge([
            'customer.primaryContact',
            'contract',
            'invoiceItems',
        ], Invoice::paymentStatusRelations()))
            ->where('id', $id)
            ->where('is_deleted', 0)
            ->orderBy('id', 'DESC')
            ->get();

        $invoices->each(function ($invoice) {
            $invoice->applyResolvedPaymentStatus();
        });

        return $invoices;
    }
    public function getInvoice($id)
    {
        $invoices = Invoice::with(array_merge([
            'customer.primaryContact',
            'contract',
            'invoiceItems',
        ], Invoice::paymentStatusRelations()))
            ->where('id', $id)
            ->where('is_deleted', 0)
            ->orderBy('id', 'DESC')
            ->get();

        $invoices->each(function ($invoice) {
            $invoice->syncPaymentStatus();
        });

        return $invoices;
    }

    public function updateInvoice($request)
    {
        if ($error = $this->validateCustomRecurring($request)) {
            return response()->json(['errors' => $error], 200);
        }

        $invoice =Invoice::find($request->invoice_id);
        $invoice->customer_id = $request->customer_id;
        $invoice->type = $request->invoice_type;
        $invoice->contract_id = $request->contract_id;
        $invoice->order_id = $request->order_id;
        $invoice->recurring = $request->recurring;
        $invoice->no_cycle = $this->resolveNoCycle($request);
        $this->applyRecurringSettings($invoice, $request);
        $invoice->invoice_date = $request->invoice_date;
        $invoice->invoice_no = $request->invoice_no;
        $invoice->user_id = $request->sale_agent;
        $this->applyVatTotals($invoice, $request);
        $invoice->due_date = $request->due_date;
        $invoice->note = $request->note;
        $invoice->remarks = $request->remarks;
        $invoice->payment_method = $request->payment_method;
        $invoice->status = $request->status;
        if($invoice->save()){
            if ($request->invoiceItems)
            {
                    $items = InvoiceItem::query();
                    $items = $items->where('invoice_id',$invoice->id);
                    $items->delete();

                for($i =0; $i < count($request->invoiceItems['id']);$i++)
                {
                    $invoiceItem = new InvoiceItem();
                    $invoiceItem->invoice_id  = $invoice->id;
                    $invoiceItem->item_id = $request->invoiceItems['id'][$i];
                    $invoiceItem->category = $request->invoiceItems['cat'][$i];
                    $invoiceItem->item_name = $request->invoiceItems['name'][$i];
                    $invoiceItem->quantity = $request->invoiceItems['qty'][$i];
                    $invoiceItem->unit = $request->invoiceItems['unit'][$i];
                    $invoiceItem->unit_price = (float)$request->invoiceItems['amount'][$i];
                    $invoiceItem->total_price = (float)$request->invoiceItems['total'][$i];
                    $invoiceItem->save();
                }
                return 1;

            }
        }
//        return 1;
    }

    private function resolveNoCycle($request): ?string
    {
        if ($request->boolean('unlimited_cycles') || $request->no_cycle === 'infinity') {
            return 'infinity';
        }

        if ($request->no_cycle === null || $request->no_cycle === '') {
            return null;
        }

        return (string) $request->no_cycle;
    }

    private function validateCustomRecurring($request): ?string
    {
        if ($request->recurring !== 'custom') {
            return null;
        }

        $duration = (int) $request->duration;
        $allowedTypes = ['days', 'weeks', 'months', 'years'];

        if ($duration < 1) {
            return 'Custom recurring duration must be at least 1.';
        }

        if (!in_array($request->duration_type, $allowedTypes, true)) {
            return 'Please select a valid custom recurring duration type.';
        }

        return null;
    }

    private function applyRecurringSettings(Invoice $invoice, $request): void
    {
        if ($request->recurring == '0' || $request->recurring === null || $request->recurring === '') {
            $invoice->duration = null;
            $invoice->duration_type = null;
            $invoice->next_recurring_date = null;
            return;
        }

        if ($request->recurring == 'custom') {
            $invoice->duration = (string) max(1, (int) $request->duration);
            $invoice->duration_type = $request->duration_type;
        } else {
            $invoice->duration = null;
            $invoice->duration_type = null;
        }

        if ($invoice->isRecurringActive()) {
            $invoice->next_recurring_date = $invoice->calculateNextRecurringDate($request->invoice_date);
        } else {
            $invoice->next_recurring_date = null;
        }
    }

    private function applyVatTotals(Invoice $invoice, $request): void
    {
        $subtotal = round(max(0, (float) $request->sub_total), 2);
        $vatRate = round(max(0, (float) $request->vat), 2);
        $vatType = $request->vat_type === 'inclusive' ? 'inclusive' : 'exclusive';

        $invoice->sub_total = $subtotal;
        $invoice->vat = $vatRate;
        $invoice->vat_type = $vatType;
        $invoice->grand_total = $vatType === 'inclusive'
            ? $subtotal
            : round($subtotal + ($subtotal * $vatRate / 100), 2);
    }

    public function getInvoiceItems($id)
    {
        $qry=InvoiceItem::query();
        $qry=$qry->where('invoice_id',$id);
//        $qry=$qry->where('is_deleted',0)->orderBy('id','DESC');
        $qry=$qry->get();
        return $qry;
    }
    public function changeStatus($id,$status)
    {
        $invoice =Invoice::find($id);
        $invoice->status = 1;
        $invoice->save();
        return 1;
    }
    public function changePaymentStatus($id, $status = null)
    {
        if ($status === null) {
            return $this->syncPaymentStatus($id);
        }

        $invoice = Invoice::find($id);
        if (!$invoice) {
            return 0;
        }

        $invoice->payment_status = $status;
        $invoice->save();

        return 1;
    }

    public function syncPaymentStatus($id)
    {
        $invoice = Invoice::find($id);
        if (!$invoice) {
            return 0;
        }

        $status = $invoice->syncPaymentStatus();

        if ($invoice->contract_id) {
            $contract = Contract::find($invoice->contract_id);
            if ($contract) {
                $this->unitStatus->recalculateForContract($contract, 'payment.synced');
            }
        }

        return $status;
    }
    public function updateInvoiceRef($invoiceReq)
    {

        $invoice =Invoice::find($invoiceReq->id);
        $invoice->invoice_ref = $invoiceReq->invoice_ref;
        $invoice->save();
        return 1;
    }


    public function generateOrderInvoice($id)
    {

    }

    public function refreshToken(){
        $config = config('quickbooks');
        $oauth2LoginHelper = new OAuth2LoginHelper($config['client_id'],$config['client_secret']);
        $accessTokenObj = $oauth2LoginHelper->refreshAccessTokenWithRefreshToken($config['refresh_token']);
        $accessTokenValue = $accessTokenObj->getAccessToken();
        $refreshTokenValue = $accessTokenObj->getRefreshToken();
        return [
            'access_token'=>$accessTokenValue,
            'refresh_token'=>$refreshTokenValue
        ];
    }
}
