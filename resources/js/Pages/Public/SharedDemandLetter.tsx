import { Head } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Badge } from "@/Components/ui/badge"
import { Download, Languages } from "lucide-react"
import { formatCurrency } from "@/lib/format"

// G3-03: a Letter of Demand opened from a customer link. The PDF is the letter exactly as issued;
// this page only summarises it. No login, no app chrome.

interface Props {
    company: { name: string; logo_url: string | null; phone: string | null; email: string | null }
    letter: {
        number: string
        issued_on: string
        deadline_on: string
        amount: number
        status: "issued" | "settled"
        customer_name: string | null
        invoices: { number: string; date: string; due_date: string; outstanding: number }[]
    }
    payment_accounts: { bank_name: string; holder: string; account_number: string }[]
    locale: "ms" | "en"
    labels: Record<string, string>
    pdf_url: string
    switch_url: string
}

export default function SharedDemandLetter({ company, letter, payment_accounts, locale, labels, pdf_url, switch_url }: Props) {
    const l = (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce((text, [k, v]) => text.replace(`:${k}`, v), labels[key] ?? key)

    const date = (value: string) =>
        new Intl.DateTimeFormat(locale === "ms" ? "ms-MY" : "en-MY", { day: "numeric", month: "long", year: "numeric" }).format(new Date(value))

    const open = letter.status === "issued"

    return (
        <div className="min-h-screen bg-muted/40 py-6 sm:py-10 px-4">
            <Head title={`${l("title")} ${letter.number} · ${company.name}`}>
                <meta name="robots" content="noindex, nofollow" />
            </Head>

            <div className="mx-auto max-w-2xl space-y-4">
                <div className="flex justify-end">
                    <a href={switch_url} className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
                        <Languages className="h-4 w-4" />
                        {l("switch_language")}
                    </a>
                </div>

                <div className="rounded-2xl border bg-card shadow-sm">
                    <div className="flex flex-col gap-4 border-b p-6 sm:flex-row sm:items-start sm:justify-between">
                        <div className="space-y-1">
                            {company.logo_url ? <img src={company.logo_url} alt={company.name} className="mb-2 max-h-14 max-w-[200px] object-contain" /> : null}
                            <div className="text-lg font-semibold">{company.name}</div>
                            {(company.phone || company.email) && (
                                <div className="text-sm text-muted-foreground">{[company.phone, company.email].filter(Boolean).join(" · ")}</div>
                            )}
                        </div>
                        <div className="space-y-1 sm:text-right">
                            <div className="text-xs uppercase tracking-wide text-muted-foreground">{l("title")}</div>
                            <div className="text-xl font-bold">{letter.number}</div>
                            <div className="text-sm text-muted-foreground">{date(letter.issued_on)}</div>
                            {!open && (
                                <Badge variant="outline" className="bg-green-100 text-green-800 border-green-200">
                                    {l("status_settled")}
                                </Badge>
                            )}
                        </div>
                    </div>

                    <div className="grid gap-4 border-b p-6 sm:grid-cols-2">
                        <div>
                            <div className="text-xs text-muted-foreground">{l("amount_demanded")}</div>
                            <div className="text-2xl font-bold">{formatCurrency(letter.amount)}</div>
                            <div className="mt-2 text-xs text-muted-foreground">{l("pay_by")}</div>
                            <div className="font-medium">{date(letter.deadline_on)}</div>
                        </div>
                        <div className="sm:text-right">
                            <Button asChild variant="outline">
                                <a href={pdf_url}>
                                    <Download className="mr-2 h-4 w-4" />
                                    {l("download_pdf")}
                                </a>
                            </Button>
                            <div className="mt-2 text-xs text-muted-foreground">{l("letter_language_note", { language: labels.letter_language })}</div>
                        </div>
                    </div>

                    <div className="overflow-x-auto p-6">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                                    <th className="pb-2 pr-2 font-medium">{l("invoice_no")}</th>
                                    <th className="pb-2 px-2 font-medium">{l("due_date")}</th>
                                    <th className="pb-2 pl-2 text-right font-medium">{l("outstanding")}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {letter.invoices.map((i) => (
                                    <tr key={i.number} className="border-b last:border-0">
                                        <td className="py-2 pr-2">{i.number}</td>
                                        <td className="py-2 px-2">{date(i.due_date)}</td>
                                        <td className="py-2 pl-2 text-right tabular-nums">{formatCurrency(i.outstanding)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {open && (
                        <div className="border-t bg-muted/30 p-6 text-sm">
                            {payment_accounts.length > 0 ? (
                                <div className="space-y-3">
                                    <div className="text-muted-foreground">{l("pay_to")}</div>
                                    {payment_accounts.map((a, i) => (
                                        <div key={i} className="rounded-lg border bg-card p-3">
                                            <div className="font-medium">{a.holder}</div>
                                            <div>
                                                {l("bank")}: {a.bank_name}
                                            </div>
                                            <div className="font-mono">
                                                {l("account_no")}: {a.account_number}
                                            </div>
                                        </div>
                                    ))}
                                    <div className="text-muted-foreground">{l("pay_reference", { number: letter.number })}</div>
                                </div>
                            ) : (
                                <div className="text-muted-foreground">{l("no_payment_details")}</div>
                            )}
                            <div className="mt-3 text-muted-foreground">{l("already_paid")}</div>
                        </div>
                    )}
                </div>

                {(company.phone || company.email) && (
                    <div className="text-center text-xs text-muted-foreground">{l("contact", { company: company.name })}</div>
                )}
            </div>
        </div>
    )
}
