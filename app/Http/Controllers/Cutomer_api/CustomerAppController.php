<?php

namespace App\Http\Controllers\Cutomer_api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\MoveIn;
use App\Models\MoveInRequest;
use App\Models\MoveOut;
use App\Repo\Interfaces\InvoiceInterface;
use App\Services\CustomerApp\CustomerAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use PDF;

/**
 * Customer mobile app endpoints added alongside the original customer API.
 * Every route here runs behind auth:sanctum + token.type:customer, so
 * $request->user() is the signed-in Contact.
 */
class CustomerAppController extends Controller
{
    private CustomerAppService $app;

    public function __construct(CustomerAppService $app)
    {
        $this->app = $app;
    }

    /** End this device's session, or every session with all_devices=true. */
    public function logout(Request $request)
    {
        $contact = $request->user();

        if ($request->boolean('all_devices')) {
            $contact->tokens()->delete();
        } elseif ($contact->currentAccessToken()) {
            $contact->currentAccessToken()->delete();
        }

        return response()->json([
            'status' => true,
            'message' => 'Logged out successfully',
        ], 200);
    }

    /**
     * Set a first password on an account created with Google or Apple.
     * Accounts that already have a password use /reset-password instead.
     */
    public function setPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'password' => 'required|string|min:8|confirmed',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        /** @var Contact $contact */
        $contact = Contact::find($request->user()->id);
        if (!empty($contact->password)) {
            return response()->json([
                'status' => false,
                'message' => 'This account already has a password. Use change password instead.',
                'error_code' => 'PASSWORD_ALREADY_SET',
            ], 409);
        }

        $contact->password = Hash::make($request->input('password'));
        $contact->save();

        return response()->json([
            'status' => true,
            'message' => 'Password set successfully',
        ], 200);
    }

    /** One invoice with line items, VAT, totals, balance and payments. */
    public function invoiceDetail(Request $request, $id = null)
    {
        $invoice = $this->customerInvoice($request, (int) ($id ?? $request->input('invoice_id')));
        if (!$invoice) {
            return response()->json(['status' => false, 'message' => 'Invoice not found'], 404);
        }

        $invoice->load(['invoiceItems', 'contract:id,subject,start_date,end_date,contract_value']);

        return response()->json([
            'status' => true,
            'message' => 'Invoice detail',
            'data' => [
                'invoice' => $invoice,
                'totals' => [
                    'currency' => CustomerAppService::CURRENCY,
                    'sub_total' => round((float) $invoice->sub_total, 2),
                    'vat_percent' => (float) $invoice->vat,
                    'vat_type' => $invoice->vat_type,
                    'vat_amount' => $invoice->vatAmount(),
                    'grand_total' => round((float) $invoice->grand_total, 2),
                    'paid_amount' => $invoice->paidAmount(),
                    'balance_amount' => $invoice->balanceAmount(),
                ],
                'payments' => $invoice->payments->map(fn ($payment) => [
                    'id' => $payment->id,
                    'reference' => 'PAY-' . $payment->id,
                    'payment_date' => $payment->payment_date,
                    'amount' => round((float) $payment->amount_received, 2),
                    'payment_method' => $payment->payment_method,
                    'payment_method_label' => \App\Models\Payment::methodLabel($payment->payment_method),
                    'status' => $payment->status,
                ])->values(),
                'pdf_url' => url('customer-api/invoice-pdf/' . $invoice->id),
            ],
        ], 200);
    }

    /** The invoice PDF (same layout as the website). */
    public function invoicePdf(Request $request, $id)
    {
        $invoice = $this->customerInvoice($request, (int) $id);
        if (!$invoice) {
            return response()->json(['status' => false, 'message' => 'Invoice not found'], 404);
        }

        $data['invoice'] = app(InvoiceInterface::class)->getInvoice($invoice->id);
        $pdf = PDF::loadView('backend.invoice.invoice-pdf', compact('data'))
            ->setOptions(['defaultFont' => 'sans-serif']);

        return $pdf->stream($invoice->invoice_no . '.pdf');
    }

    /** Unpaid invoices, optionally for one contract (move-out screen). */
    public function pendingInvoices(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'contract_id' => 'nullable|integer',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        $customerId = (int) $request->user()->customer_id;
        $contractId = $request->filled('contract_id') ? (int) $request->input('contract_id') : null;
        $pending = $this->app->pendingInvoices($customerId, $contractId);

        return response()->json([
            'status' => true,
            'message' => 'Pending invoices',
            'data' => [
                'currency' => CustomerAppService::CURRENCY,
                'count' => $pending->count(),
                'amount_due' => round((float) $pending->sum(fn (Invoice $invoice) => $invoice->balanceAmount()), 2),
                'invoices' => $pending->map(fn (Invoice $invoice) => $this->app->invoiceSummary($invoice))->values(),
            ],
        ], 200);
    }

    /** The customer's move-in and move-out requests, newest first. */
    public function moveRequests(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'type' => 'nullable|in:' . MoveInRequest::TYPE_MOVE_IN . ',' . MoveInRequest::TYPE_MOVE_OUT,
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        $query = MoveInRequest::with('contract:id,subject,start_date,end_date')
            ->where('customer_id', $request->user()->customer_id)
            ->where('is_deleted', 0);

        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        $requests = $query->orderBy('id', 'DESC')->get();
        foreach ($requests as $moveRequest) {
            $moveRequest->setAttribute('progress', $this->moveRequestProgress($moveRequest));
        }

        return response()->json([
            'status' => true,
            'message' => 'Move requests',
            'data' => $requests,
        ], 200);
    }

    /** Cancel one of the customer's move requests while it is still pending. */
    public function cancelMoveRequest(Request $request)
    {
        $validator = Validator::make($request->all(), ['id' => 'required|integer']);
        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        $moveRequest = MoveInRequest::where('id', (int) $request->input('id'))
            ->where('customer_id', $request->user()->customer_id)
            ->where('is_deleted', 0)
            ->first();
        if (!$moveRequest) {
            return response()->json(['status' => false, 'message' => 'Move request not found'], 404);
        }

        $progress = $this->moveRequestProgress($moveRequest);
        if ($progress !== self::MOVE_PENDING) {
            return response()->json([
                'status' => false,
                'message' => $progress === self::MOVE_COMPLETED
                    ? 'This move has already been completed.'
                    : 'This request is already cancelled.',
                'error_code' => $progress === self::MOVE_COMPLETED ? 'MOVE_COMPLETED' : 'ALREADY_CANCELLED',
            ], 409);
        }

        $moveRequest->status = 0;
        $moveRequest->save();
        $moveRequest->setAttribute('progress', self::MOVE_CANCELLED);

        return response()->json([
            'status' => true,
            'message' => 'Move request cancelled',
            'data' => $moveRequest,
        ], 200);
    }

    /**
     * pending: waiting for the team; completed: staff recorded the move-in /
     * move-out for the contract; cancelled: the request was switched off.
     */
    private function moveRequestProgress(MoveInRequest $moveRequest): string
    {
        $done = ($moveRequest->type === MoveInRequest::TYPE_MOVE_OUT ? MoveOut::query() : MoveIn::query())
            ->where('contract_id', $moveRequest->contract_id)
            ->where('is_deleted', 0)
            ->exists();
        if ($done) {
            return self::MOVE_COMPLETED;
        }

        return (int) $moveRequest->getRawOriginal('status') === 0 ? self::MOVE_CANCELLED : self::MOVE_PENDING;
    }

    private function customerInvoice(Request $request, int $invoiceId): ?Invoice
    {
        if ($invoiceId <= 0) {
            return null;
        }

        $invoice = Invoice::with(Invoice::paymentStatusRelations())
            ->where('id', $invoiceId)
            ->where('customer_id', $request->user()->customer_id)
            ->where('is_deleted', 0)
            ->first();

        return $invoice ? $invoice->applyResolvedPaymentStatus() : null;
    }

    private const MOVE_PENDING = 'pending';
    private const MOVE_COMPLETED = 'completed';
    private const MOVE_CANCELLED = 'cancelled';

    private function validationError($validator)
    {
        return response()->json([
            'status' => false,
            'message' => 'validation error',
            'errors' => $validator->errors(),
        ], 422);
    }
}
