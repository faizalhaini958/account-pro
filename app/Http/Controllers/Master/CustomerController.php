<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $customers = Customer::query()
            ->when($search !== '', function ($query) use ($search) {
                $digits = preg_replace('/\D+/', '', $search);
                $query->where(function ($match) use ($search, $digits) {
                    $match->where('name', 'like', '%'.addcslashes($search, '%_\\').'%');
                    if ($digits !== '') {
                        $phone = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";
                        $match->orWhereRaw($phone.' LIKE ?', ['%'.$digits.'%']);
                    }
                });
            })
            ->orderByRaw('CASE WHEN phone IS NULL OR phone = ? THEN 1 ELSE 0 END', [''])
            ->orderBy('phone')->orderBy('name')->paginate(10)->withQueryString();

        return Inertia::render('Master/Customers/Index', [
            'customers' => $customers,
            'filters' => ['search' => $search],
        ]);
    }

    public function store(Request $request)
    {
        $tenantId = auth()->user()->current_tenant_id;

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('customers')
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'email' => 'nullable|email|max:255',
            'phone' => 'required|string|max:20',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'tax_identification_number' => 'nullable|string|max:50',
            'credit_limit' => 'nullable|numeric|min:0',
            'credit_days' => 'nullable|integer|min:0',
            'is_active' => 'boolean',
        ]);

        $validated['credit_limit'] = $validated['credit_limit'] ?? 0;
        $validated['credit_days'] = $validated['credit_days'] ?? 30;

        $customer = Customer::create($validated);

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json($customer);
        }

        return redirect()->route('master.customers.index')
            ->with('success', 'Customer created successfully.');
    }

    public function edit(Customer $customer)
    {
        return Inertia::render('Master/Customers/Edit', [
            'customer' => $customer,
        ]);
    }

    public function update(Request $request, Customer $customer)
    {
        $tenantId = auth()->user()->current_tenant_id;

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('customers')
                    ->ignore($customer->id)
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'tax_identification_number' => 'nullable|string|max:50',
            'credit_limit' => 'nullable|numeric|min:0',
            'credit_days' => 'nullable|integer|min:0',
            'is_active' => 'boolean',
        ]);

        $validated['credit_limit'] = $validated['credit_limit'] ?? 0;
        $validated['credit_days'] = $validated['credit_days'] ?? 30;

        $customer->update($validated);

        return redirect()->route('master.customers.index')
            ->with('success', 'Customer updated successfully.');
    }

    public function destroy(Customer $customer)
    {
        $customer->delete();

        return redirect()->route('master.customers.index')
            ->with('success', 'Customer deleted successfully.');
    }
}
