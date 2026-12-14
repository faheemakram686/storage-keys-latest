<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Repo\ContactClass;
use App\Repo\ContractClass;
use App\Repo\CustomerDashboardClass;
use App\Repo\EstimateClass;
use App\Repo\Interfaces\CustomerDashboardInterface;
use App\Repo\InvoiceClass;
use App\Repo\OrderClass;
use App\Rules\MatchOldPassword;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class CustomerHomeController extends Controller
{
    private $estimate;
    private $contract;
    private $invoice;
    private $order;
    private $dashboard;
    public function __construct(CustomerDashboardInterface $dashboard)
    {
        $this->estimate = new EstimateClass();
        $this->contract = new ContractClass();
        $this->invoice = new InvoiceClass();
        $this->order = new OrderClass();
        $this->dashboard = $dashboard;
    }

    public function index()
    {
        $customer_id = Auth::user()->customer_id;
        $data['estimateCount'] = $this->dashboard->getEstimatesCount($customer_id);
        $data['contractCount'] = $this->dashboard->getContractsCount($customer_id);
        $data['invoiceCount'] = $this->dashboard->getInvoicesCount($customer_id);
        $data['orderCount'] = $this->dashboard->getOrdersCount($customer_id);
        $data['estimate'] = $this->estimate->getCustomerEstimates($customer_id);
        $data['contract'] = $this->contract->getCustomerContracts($customer_id);
        $data['invoice'] = $this->invoice->getCustomerInvoices($customer_id);
        $data['order'] = $this->order->getCustomerOrders($customer_id);

        return view('ui.pages.customer.account')->with(compact('data'));
    }

    public function updateProfile(Request $request)
    {
        if($request->current_password){
            $validator = Validator::make($request->all(), [
                'current_password' => ['required', new MatchOldPassword()],
                'password' => ['required'],
                'password_confirmation' => ['same:password'],
            ]);
            if ($validator->fails())
              return redirect()->back()->withErrors($validator->errors());
        }

        $contact=Contact::find(Auth::user()->id);
        $contact->first_name = $request->first_name;
        $contact->last_name = $request->last_name;
        $contact->email = $request->email;


        if($request->password)
            $contact->password =  Hash::make($request->password);

        if($contact->save()){
            $contact->customer()->update([
                'email' => $request->email,
                'customer_name' => trim($request->first_name . ' ' . $request->last_name),
                'address' => $request->address,
                'city' => $request->city,
                'country' => $request->country,
            ]);
            Auth::guard()->login($contact);
            return redirect()->back()->withSuccess(['Record Updated successfully']);
        }else
        {
            return redirect()->back()->withErrors(['Someting Wrong']);
        }




    }

    public function resetPassword(Request $request)
    {
//        return $request->all();
        try {
            // Google/Apple accounts without a password set one with /set-password first.
            $current = Contact::find(optional(Auth::user())->id);
            if ($current && empty($current->getRawOriginal('password'))) {
                return response()->json([
                    'status' => false,
                    'message' => 'This account has no password yet. Please set a password first.',
                    'error_code' => 'PASSWORD_NOT_SET',
                ], 409);
            }

            $validateUser = Validator::make($request->all(),
                [
                    'current_password' => ['required', new MatchOldPassword()],
                    'password' => ['required'],
                    'password_confirmation' => ['same:password'],
                ]);

            if ($validateUser->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => $validateUser->errors()
                ], 401);
            }

            $contact=Contact::find(Auth::user()->id);
            $contact->password =  Hash::make($request->password);
            if($contact->save()){
                return response()->json([
                    'user' => $contact,
                    'status' => true,
                    'message' => 'Password rest Successfully',
                ], 200);
            }else
            {
                return response()->json([
                    'user' => $contact,
                    'status' => true,
                    'message' => 'Password not rest Successfully',
                ], 200);
            }

        } catch (\Throwable $th) {
            \Illuminate\Support\Facades\Log::error('Customer app profile error', ['error' => $th->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again.',
                'error_code' => 'SERVER_ERROR',
            ], 500);

        }
    }


    public function updateProfileApi(Request $request)
    {
//        return $request->all();
        try {
            // "id" is no longer needed: the signed-in contact is always the one updated.
            $validateUser = Validator::make($request->all(),
                [
                    'id' => ['nullable'],
                    'first_name' => ['required', 'string', 'max:100'],
                    'last_name' => ['required', 'string', 'max:100'],
                    'email' => ['required', 'email', 'max:255',
                        \Illuminate\Validation\Rule::unique('contacts', 'email')
                            ->ignore(Auth::user()->id)
                            ->where('is_deleted', 0)],
                    // Optional: when it is not sent, the saved number stays.
                    'phone' => ['nullable', 'string', 'max:40', function ($attribute, $value, $fail) {
                        if (filled($value) && \App\Services\Auth\PhoneNumbers::usedByAnotherAccount((string) $value, (int) Auth::user()->id)) {
                            $fail('This mobile number is already used by another account.');
                        }
                    }],
                    'company_name' => ['nullable', 'string', 'max:150'],
                    'city' => ['nullable', 'string', 'max:100'],
                    'address' => ['nullable', 'string', 'max:255'],
                ]);

            if ($validateUser->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => $validateUser->errors()
                ], 422); // not 401: a 401 makes the app think the customer was signed out
            }

            $contact=Contact::find(Auth::user()->id);
            $phone = filled($request->phone) ? (string) $request->phone : (string) $contact->phone;
            $contact->first_name = $request->first_name;
            $contact->last_name = $request->last_name;
            $contact->email = $request->email;
            // A new number has to be verified again by SMS code.
            if ($contact->phone_verified_at
                && !\App\Services\Auth\PhoneNumbers::matches(
                    \App\Services\Auth\PhoneNumbers::digits((string) $contact->phone),
                    \App\Services\Auth\PhoneNumbers::digits($phone)
                )) {
                $contact->phone_verified_at = null;
            }
            $contact->phone = $phone !== '' ? $phone : null;
            if($contact->save()){
                if ($contact->contact_type === 'primary' || $contact->contact_type === 'Primary') {
                    $customerFields = [
                        'email' => $request->email,
                        'phone' => $phone !== '' ? $phone : null,
                        'customer_name' => trim($request->first_name . ' ' . $request->last_name),
                    ];
                    // Company, city and address change only when the app sends them.
                    foreach (['company_name', 'city', 'address'] as $field) {
                        if ($request->exists($field)) {
                            $customerFields[$field] = $request->input($field);
                        }
                    }
                    $contact->customer()->update($customerFields);
                }
                $contact->load('customer');
                return response()->json([
                    'user' => $contact,
                    'status' => true,
                    'message' => 'Profile updated Successfully',
                ], 200);
            }else
            {
                return response()->json([
                    'user' => $contact,
                    'status' => true,
                    'message' => 'Profile not updated Successfully',
                ], 200);
            }

        } catch (\Throwable $th) {
            \Illuminate\Support\Facades\Log::error('Customer app profile error', ['error' => $th->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again.',
                'error_code' => 'SERVER_ERROR',
            ], 500);

        }
    }

}
