<?php

namespace App\Services\Sales;

use App\Models\BankAccount;
use App\Models\CustomerStatement;
use App\Models\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Support\Facades\App;

/**
 * G3-02: the Statement of Account PDF, from CustomerStatementBuilder::build() data (live, or a frozen
 * CustomerStatement). Rendered in the given language whatever the app locale is. Call inside the
 * tenant's context.
 */
class CustomerStatementPdf
{
    public function make(Tenant $tenant, array $data, string $locale): DomPdf
    {
        return Pdf::loadHTML($this->html($tenant, $data, $locale));
    }

    /** The statement HTML in the given language (rendered now, while the locale is set). */
    public function html(Tenant $tenant, array $data, string $locale): string
    {
        $previous = App::getLocale();
        App::setLocale(in_array($locale, CustomerStatementBuilder::LOCALES, true) ? $locale : 'ms');

        try {
            return view('pdf.customer-statement', [
                's' => $data,
                'tenant' => $tenant,
                'paymentAccounts' => BankAccount::forDocuments($tenant->id),
            ])->render();
        } finally {
            App::setLocale($previous);
        }
    }

    public function forSnapshot(CustomerStatement $statement): DomPdf
    {
        return $this->make($statement->tenant, $statement->data, $statement->locale);
    }

    public static function filename(array $data): string
    {
        $name = \Illuminate\Support\Str::slug($data['customer']['code'] ?: $data['customer']['name']) ?: 'customer';

        return "statement-{$name}-{$data['to']}.pdf";
    }
}
