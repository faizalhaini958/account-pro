<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\ReminderTask;
use App\Services\Messaging\ReminderPolicy;
use App\Services\TenantContext;
use App\Support\DocumentLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** G2-02: Settings → Reminders (replaces the single on/off switch from P3-08). */
class ReminderSettingsController extends Controller
{
    public function index(): Response
    {
        $tenant = TenantContext::getTenant() ?? abort(403, 'No active tenant selected.');

        $customers = Customer::query()->where('is_active', true)->get(['id', 'email', 'phone', 'mobile', 'reminder_channel']);

        return Inertia::render('Master/Settings/Reminders', [
            'settings' => [
                'enabled' => ReminderPolicy::enabled($tenant),
                'schedule' => ReminderPolicy::schedule($tenant),
                'attach_pdf' => ReminderPolicy::attachPdf($tenant),
                'whatsapp_digest' => ReminderPolicy::whatsappDigest($tenant),
                'document_locale' => DocumentLocale::forTenant($tenant),
            ],
            'defaultSchedule' => ReminderPolicy::DEFAULT_SCHEDULE,
            'limits' => ['min' => ReminderPolicy::MIN_OFFSET, 'max' => ReminderPolicy::MAX_OFFSET, 'steps' => ReminderPolicy::MAX_STEPS],
            // How active customers will be reminded, so "no email or number" is visible before switching on.
            'channelCounts' => $customers->countBy(fn (Customer $c) => ReminderPolicy::channelFor($c))->all(),
            'openTasks' => ReminderTask::where('status', ReminderTask::STATUS_OPEN)->count(),
            // G2-03 / DG-11: without the WhatsApp queue, reminders go by email only.
            'whatsappAvailable' => ReminderPolicy::whatsappQueueAvailable($tenant),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant() ?? abort(403, 'No active tenant selected.');

        $validated = $request->validate([
            'enabled' => 'required|boolean',
            'schedule' => 'required|array|min:1|max:'.ReminderPolicy::MAX_STEPS,
            'schedule.*' => 'required|integer|distinct|between:'.ReminderPolicy::MIN_OFFSET.','.ReminderPolicy::MAX_OFFSET,
            'attach_pdf' => 'required|boolean',
            'whatsapp_digest' => 'sometimes|boolean',
            'document_locale' => ['required', Rule::in(DocumentLocale::LOCALES)],
        ], [
            'schedule.*.distinct' => 'Setiap hari hanya sekali. (Each day only once.)',
            'schedule.*.between' => 'Antara '.ReminderPolicy::MIN_OFFSET.' dan '.ReminderPolicy::MAX_OFFSET.' hari. (Between '.ReminderPolicy::MIN_OFFSET.' and '.ReminderPolicy::MAX_OFFSET.' days.)',
        ]);

        $settings = $tenant->settings ?? [];
        data_set($settings, ReminderPolicy::SETTING_ENABLED, (bool) $validated['enabled']);
        data_set($settings, ReminderPolicy::SETTING_SCHEDULE, ReminderPolicy::normalise($validated['schedule']));
        data_set($settings, ReminderPolicy::SETTING_ATTACH_PDF, (bool) $validated['attach_pdf']);
        if (array_key_exists('whatsapp_digest', $validated)) {
            data_set($settings, ReminderPolicy::SETTING_WHATSAPP_DIGEST, (bool) $validated['whatsapp_digest']);
        }
        data_set($settings, DocumentLocale::SETTING, $validated['document_locale']);
        $tenant->update(['settings' => $settings]);

        return back()->with('success', 'Tetapan peringatan disimpan. (Reminder settings saved.)');
    }
}
