<?php

namespace App\Services\Sales;

use App\Mail\CustomerStatementMail;
use App\Models\Customer;
use App\Models\CustomerStatement;
use App\Models\DocumentDelivery;
use App\Services\Sharing\DocumentShareService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * G3-02: sending statements. Every send freezes a CustomerStatement, makes a fresh customer link to
 * it and logs a document_deliveries row (purpose `statement`). Call inside the tenant's context.
 */
class StatementSender
{
    /** Tenant setting: send last month's statements on the 1st (off by default). */
    public const MONTHLY_SETTING = 'statements.monthly_auto';

    /** Tenant setting: language for statements sent in bulk / by the scheduler (until G0-03). */
    public const LOCALE_SETTING = 'statements.locale';

    public const BULK_LIMIT = 500;

    public function __construct(
        private readonly CustomerStatementBuilder $builder,
        private readonly DocumentShareService $shares,
    ) {}

    /**
     * @param  array{to: string, cc?: ?string, subject: string, body: string, attach_pdf?: bool}  $mail
     */
    public function email(Customer $customer, CarbonInterface $from, CarbonInterface $to, string $format, string $locale, array $mail, ?string $batch = null): DocumentDelivery
    {
        return DB::transaction(function () use ($customer, $from, $to, $format, $locale, $mail, $batch) {
            $statement = $this->builder->snapshot($customer, $from, $to, $format, $locale);
            ['share' => $share, 'url' => $url] = $this->shares->create($statement);
            $attachPdf = (bool) ($mail['attach_pdf'] ?? true);

            $delivery = DocumentDelivery::create([
                'tenant_id' => $customer->tenant_id,
                'deliverable_type' => $statement->getMorphClass(),
                'deliverable_id' => $statement->id,
                'channel' => DocumentDelivery::CHANNEL_EMAIL,
                'purpose' => CustomerStatement::DELIVERY_PURPOSE,
                'recipient' => $mail['to'],
                'share_id' => $share->id,
                'sent_by' => auth()->id(),
                'status' => DocumentDelivery::STATUS_QUEUED,
                'meta' => array_filter([
                    'customer_id' => $customer->id,
                    'cc' => $mail['cc'] ?? null,
                    'subject' => $mail['subject'],
                    'attach_pdf' => $attachPdf,
                    'batch' => $batch,
                ], fn ($v) => $v !== null),
            ]);

            $pending = Mail::to($mail['to']);
            if (! empty($mail['cc'])) {
                $pending->cc($mail['cc']);
            }
            $pending->locale($statement->locale)->queue(new CustomerStatementMail(
                $statement, $mail['subject'], $mail['body'], $url, $attachPdf, $delivery->id,
            ));

            return $delivery;
        });
    }

    /** @return array{url: string, statement: CustomerStatement} */
    public function link(Customer $customer, CarbonInterface $from, CarbonInterface $to, string $format, string $locale): array
    {
        return DB::transaction(function () use ($customer, $from, $to, $format, $locale) {
            $statement = $this->builder->snapshot($customer, $from, $to, $format, $locale);
            ['share' => $share, 'url' => $url] = $this->shares->create($statement);

            DocumentDelivery::create([
                'tenant_id' => $customer->tenant_id,
                'deliverable_type' => $statement->getMorphClass(),
                'deliverable_id' => $statement->id,
                'channel' => DocumentDelivery::CHANNEL_LINK,
                'purpose' => CustomerStatement::DELIVERY_PURPOSE,
                'share_id' => $share->id,
                'sent_by' => auth()->id(),
                'status' => DocumentDelivery::STATUS_SENT,
                'sent_at' => now(),
                'meta' => ['customer_id' => $customer->id],
            ]);

            return ['url' => $url, 'statement' => $statement];
        });
    }

    /** Default email subject and message, for the dialog and for bulk sends. */
    public static function emailDefaults(Customer $customer, string $companyName, CarbonInterface $from, CarbonInterface $to, float $closing, string $locale): array
    {
        $replace = [
            'company' => $companyName,
            'customer' => $customer->name,
            'period' => $from->format('d/m/Y').' - '.$to->format('d/m/Y'),
            'amount' => 'RM '.number_format($closing, 2),
        ];

        return [
            'subject' => __('statement.email_subject', $replace, $locale),
            'body' => __('statement.email_body', $replace, $locale),
        ];
    }

    /** First and last day of a calendar month ("2026-11"). */
    public static function monthPeriod(string $month): array
    {
        $from = CarbonImmutable::createFromFormat('!Y-m', $month)->startOfMonth();

        return [$from, $from->endOfMonth()->startOfDay()];
    }

    /**
     * Who a month's statements go to: closing balance > 0 at month end. Customers without an email
     * are listed with `email` null so the page can show why they are skipped.
     *
     * @return list<array{id: int, name: string, email: ?string, balance: float}>
     */
    public function monthlyCandidates(CarbonInterface $monthEnd): array
    {
        $rows = collect(app(CustomerLedger::class)->aging(null, $monthEnd)['customers'])
            ->filter(fn (array $c) => $c['total'] > 0);

        $customers = Customer::whereIn('id', $rows->pluck('id'))->get(['id', 'name', 'email', 'is_active'])->keyBy('id');

        return $rows
            ->filter(fn (array $c) => isset($customers[$c['id']])) // deleted customers: no statement
            ->map(fn (array $c) => [
                'id' => $c['id'],
                'name' => $c['name'],
                'email' => filled($customers[$c['id']]->email) ? $customers[$c['id']]->email : null,
                'balance' => $c['total'],
            ])
            ->values()
            ->all();
    }

    /**
     * Emails a month's statements (activity format, the month as the period). Only customers in
     * monthlyCandidates() with an email; $only narrows that further.
     *
     * @param  list<int>|null  $only
     * @return array{sent: int, skipped: int, batch: string}
     */
    public function sendMonth(string $month, string $locale, bool $attachPdf, ?array $only = null, ?string $batch = null): array
    {
        [$from, $to] = self::monthPeriod($month);
        $tenantName = \App\Services\TenantContext::getTenant()->name;
        $batch ??= 'statements-'.$month.'-'.now()->format('YmdHis');

        $candidates = collect($this->monthlyCandidates($to))
            ->when($only !== null, fn ($c) => $c->whereIn('id', $only))
            ->take(self::BULK_LIMIT);

        $sent = 0;
        $skipped = 0;
        foreach ($candidates as $candidate) {
            if (! $candidate['email']) {
                $skipped++;

                continue;
            }

            $customer = Customer::find($candidate['id']);
            $defaults = self::emailDefaults($customer, $tenantName, $from, $to, $candidate['balance'], $locale);

            $this->email($customer, $from, $to, CustomerStatement::FORMAT_ACTIVITY, $locale, [
                'to' => $candidate['email'],
                'subject' => $defaults['subject'],
                'body' => $defaults['body'],
                'attach_pdf' => $attachPdf,
            ], $batch);
            $sent++;
        }

        return ['sent' => $sent, 'skipped' => $skipped, 'batch' => $batch];
    }

    /** Whether a batch already went out (the monthly job runs at most once per month and tenant). */
    public static function batchExists(string $batch): bool
    {
        return DocumentDelivery::where('purpose', CustomerStatement::DELIVERY_PURPOSE)
            ->where('meta->batch', $batch)
            ->exists();
    }

    /** Statement deliveries for one customer (or all, for the bulk page), newest first. */
    public static function deliveries(?Customer $customer = null, int $limit = 30): array
    {
        return DocumentDelivery::where('purpose', CustomerStatement::DELIVERY_PURPOSE)
            ->where('deliverable_type', (new CustomerStatement)->getMorphClass())
            ->when($customer, fn ($q) => $q->whereIn('deliverable_id', CustomerStatement::where('customer_id', $customer->id)->select('id')))
            ->with(['sender:id,name', 'share:id,view_count,first_viewed_at', 'deliverable'])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (DocumentDelivery $d) => [
                'id' => $d->id,
                'channel' => $d->channel,
                'recipient' => $d->recipient,
                'status' => $d->status,
                'sent_by' => $d->sender?->name,
                'created_at' => $d->created_at?->toIso8601String(),
                'sent_at' => $d->sent_at?->toIso8601String(),
                'error' => $d->status === DocumentDelivery::STATUS_FAILED ? $d->error : null,
                'link_views' => $d->share?->view_count ?? 0,
                'link_first_viewed_at' => $d->share?->first_viewed_at?->toIso8601String(),
                'period_from' => $d->deliverable?->period_from?->toDateString(),
                'period_to' => $d->deliverable?->period_to?->toDateString(),
                'closing_balance' => $d->deliverable ? (float) $d->deliverable->closing_balance : null,
            ])
            ->all();
    }
}
