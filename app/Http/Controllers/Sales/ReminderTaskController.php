<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\DocumentDelivery;
use App\Models\ReminderTask;
use App\Services\Messaging\MessageTemplates;
use App\Services\Messaging\ReminderPolicy;
use App\Services\Messaging\WhatsAppLink;
use App\Services\Sharing\DocumentShareService;
use App\Services\TenantContext;
use App\Support\DocumentLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * G2-03: "Reminders to send today". The daily run (invoices:payment-reminders) creates a task for
 * each WhatsApp reminder; here a person opens each one in WhatsApp (wa.me needs a click) or skips it.
 * Paid plans only (DG-11).
 */
class ReminderTaskController extends Controller
{
    public function __construct(private readonly DocumentShareService $shares) {}

    public function index(): Response
    {
        $tenant = TenantContext::getTenant() ?? abort(403, 'No active tenant selected.');
        $available = ReminderPolicy::whatsappQueueAvailable($tenant);
        $today = now()->startOfDay();

        $tasks = ! $available ? collect() : self::openTasks()
            ->with(['invoice:id,number,due_date,outstanding_amount,status', 'customer:id,name,mobile,phone'])
            ->orderBy('due_on')
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (ReminderTask $task) => [
                'id' => $task->id,
                'offset' => $task->offset,
                'due_on' => $task->due_on->toDateString(),
                'invoice' => [
                    'id' => $task->invoice->id,
                    'number' => $task->invoice->number,
                    'due_date' => $task->invoice->due_date?->toDateString(),
                    'outstanding_amount' => (float) $task->invoice->outstanding_amount,
                ],
                'customer' => [
                    'name' => $task->customer->name,
                    'number' => WhatsAppLink::numberFor($task->customer),
                ],
                'days_overdue' => $task->invoice->due_date
                    ? (int) $task->invoice->due_date->copy()->startOfDay()->diffInDays($today, false)
                    : null,
            ]);

        return Inertia::render('Sales/Reminders/Index', [
            'available' => $available,
            'enabled' => ReminderPolicy::enabled($tenant),
            'tasks' => $tasks,
            'doneToday' => $available ? ReminderTask::where('status', ReminderTask::STATUS_SENT)->where('actioned_at', '>=', $today)->count() : 0,
            'lifetimeDays' => ReminderPolicy::TASK_LIFETIME_DAYS,
        ]);
    }

    /** Creates a fresh customer link and the delivery, marks the task sent and returns the wa.me URL. */
    public function send(ReminderTask $task): JsonResponse
    {
        $this->authorize('sales.create');
        $this->ensureAvailable();

        return DB::transaction(function () use ($task) {
            $task = ReminderTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            $task->load(['invoice.customer', 'invoice.tenant', 'customer']);
            $invoice = $task->invoice;

            if ($task->status !== ReminderTask::STATUS_OPEN) {
                return response()->json(['message' => 'Peringatan ini sudah diuruskan. (This reminder was already handled.)'], 409);
            }

            if (! in_array($invoice->status, ['posted', 'partial'], true) || (float) $invoice->outstanding_amount <= 0) {
                $task->update(['status' => ReminderTask::STATUS_SKIPPED, 'skip_reason' => 'settled', 'actioned_by' => auth()->id(), 'actioned_at' => now()]);

                return response()->json(['message' => 'Invois ini sudah dibayar atau dibatalkan. (This invoice is already paid or void.)'], 409);
            }

            $locale = DocumentLocale::for($task->customer, $invoice->tenant);
            $key = ReminderPolicy::templateKey($task->offset);
            ['share' => $share, 'url' => $shareUrl] = $this->shares->create($invoice);

            $text = MessageTemplates::renderFor($key, 'whatsapp', $locale, MessageTemplates::valuesFor($invoice, $locale, $shareUrl))['body'];
            if (! str_contains($text, $shareUrl)) {
                $text = rtrim($text)."\n\n".$shareUrl;
            }

            $number = WhatsAppLink::numberFor($task->customer);

            $delivery = DocumentDelivery::create([
                'tenant_id' => $invoice->tenant_id,
                'deliverable_type' => $invoice->getMorphClass(),
                'deliverable_id' => $invoice->id,
                'channel' => DocumentDelivery::CHANNEL_WHATSAPP,
                'purpose' => DocumentDelivery::PURPOSE_REMINDER,
                'recipient' => $number,
                'share_id' => $share->id,
                'sent_by' => auth()->id(),
                'status' => DocumentDelivery::STATUS_OPENED_WA,
                'sent_at' => now(),
                'meta' => ['offset' => $task->offset, 'template' => $key, 'locale' => $locale, 'task_id' => $task->id],
            ]);

            $task->update([
                'status' => ReminderTask::STATUS_SENT,
                'delivery_id' => $delivery->id,
                'actioned_by' => auth()->id(),
                'actioned_at' => now(),
            ]);

            return response()->json(['url' => WhatsAppLink::to($number, $text), 'number' => $number]);
        });
    }

    public function skip(Request $request, ReminderTask $task): JsonResponse
    {
        $this->authorize('sales.create');
        $this->ensureAvailable();

        $validated = $request->validate(['reason' => 'nullable|string|max:255']);

        $updated = ReminderTask::whereKey($task->id)
            ->where('status', ReminderTask::STATUS_OPEN)
            ->update([
                'status' => ReminderTask::STATUS_SKIPPED,
                'skip_reason' => filled($validated['reason'] ?? null) ? $validated['reason'] : 'skipped',
                'actioned_by' => auth()->id(),
                'actioned_at' => now(),
            ]);

        if (! $updated) {
            return response()->json(['message' => 'Peringatan ini sudah diuruskan. (This reminder was already handled.)'], 409);
        }

        return response()->json(['status' => ReminderTask::STATUS_SKIPPED]);
    }

    /** Open tasks for invoices that still have something to pay (the daily run also tidies these up). */
    private static function openTasks()
    {
        return ReminderTask::query()
            ->where('status', ReminderTask::STATUS_OPEN)
            ->whereHas('invoice', fn ($q) => $q->whereIn('status', ['posted', 'partial'])->where('outstanding_amount', '>', 0));
    }

    /** For the dashboard card: open tasks, or null when the company can't use the queue. */
    public static function openCount(): ?int
    {
        $tenant = TenantContext::getTenant();

        if (! $tenant || ! ReminderPolicy::whatsappQueueAvailable($tenant)) {
            return null;
        }

        return self::openTasks()->count();
    }

    private function ensureAvailable(): void
    {
        $tenant = TenantContext::getTenant() ?? abort(403);

        abort_unless(
            ReminderPolicy::whatsappQueueAvailable($tenant),
            403,
            'Peringatan WhatsApp untuk pelan berbayar. (WhatsApp reminders are on paid plans.)'
        );
    }
}
