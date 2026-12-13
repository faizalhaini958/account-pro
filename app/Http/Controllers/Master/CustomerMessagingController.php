<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Messaging\ReminderPolicy;
use App\Support\DocumentLocale;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * G2-02: a customer's WhatsApp number, reminder channel and language. A separate form from the main
 * customer form, which the e-invoice branch (E0-03) rewrites.
 */
class CustomerMessagingController extends Controller
{
    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('sales.edit');

        $validated = $request->validate([
            'mobile' => 'nullable|string|max:30',
            'reminder_channel' => ['nullable', Rule::in(ReminderPolicy::CHANNELS)],
            'preferred_locale' => ['nullable', Rule::in(DocumentLocale::LOCALES)],
        ]);

        $mobile = trim((string) ($validated['mobile'] ?? ''));
        if ($mobile !== '' && Phone::toE164($mobile) === null) {
            throw ValidationException::withMessages([
                'mobile' => 'Nombor telefon tidak sah. Contoh: 012-345 6789. (Invalid phone number.)',
            ]);
        }

        $customer->update([
            'mobile' => $mobile === '' ? null : $mobile,
            'reminder_channel' => $validated['reminder_channel'] ?? null,
            'preferred_locale' => $validated['preferred_locale'] ?? null,
        ]);

        return back()->with('success', 'Tetapan mesej pelanggan disimpan. (Customer messaging saved.)');
    }
}
