import { Head } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Download, Languages } from "lucide-react"
import { formatCurrency } from "@/lib/format"

// G3-02: a Statement of Account opened from a customer link. Shows the figures as they were sent
// (a frozen snapshot), never live ones. No login, no app chrome.

const BUCKETS = ["current", "1_30", "31_60", "61_90", "over_90"] as const

interface Props {
    company: { name: string; logo_url: string | null; address: string | null; phone: string | null; email: string | null }
    statement: {
        format: "activity" | "open_items"
        from: string
        to: string
        generated_at: string
        customer_name: string | null
        summary: { opening: number; invoiced: number; received: number; credited: number; closing: number }
        lines: { type: "invoice" | "receipt" | "credit_note"; number: string; date: string; due_date: string | null; reference: string | null; debit: number; credit: number; balance: number }[]
        open_items: { number: string; date: string; due_date: string; total: number; outstanding: number; days_overdue: number }[]
        aging: { buckets: Record<(typeof BUCKETS)[number], number>; unapplied: number; total: number }
    }
    payment_accounts: { bank_name: string; holder: string; account_number: string }[]
    locale: "ms" | "en"
    labels: Record<string, string>
    pdf_url: string
    switch_url: string
}

export default function SharedStatement({ company, statement: s, payment_accounts, locale, labels, pdf_url, switch_url }: Props) {
    const l = (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce((text, [k, v]) => text.replace(`:${k}`, v), labels[key] ?? key)

    const date = (value: string | null) =>
        value
            ? new Intl.DateTimeFormat(locale === "ms" ? "ms-MY" : "en-MY", { day: "numeric", month: "short", year: "numeric" }).format(new Date(value))
            : "-"

    const closing = s.summary.closing

    return (
        <div className="min-h-screen bg-muted/40 py-6 sm:py-10 px-4">
            <Head title={`${l("title")} · ${company.name}`}>
                <meta name="robots" content="noindex, nofollow" />
            </Head>

            <div className="mx-auto max-w-3xl space-y-4">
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
                            {company.address && <div className="whitespace-pre-line text-sm text-muted-foreground">{company.address}</div>}
                            {(company.phone || company.email) && (
                                <div className="text-sm text-muted-foreground">{[company.phone, company.email].filter(Boolean).join(" · ")}</div>
                            )}
                        </div>
                        <div className="space-y-1 sm:text-right">
                            <div className="text-xs uppercase tracking-wide text-muted-foreground">{l("title")}</div>
                            <div className="font-semibold">{s.customer_name ?? "-"}</div>
                            <div className="text-sm text-muted-foreground">{l("period_range", { from: date(s.from), to: date(s.to) })}</div>
                        </div>
                    </div>

                    <div className="grid gap-4 border-b p-6 sm:grid-cols-2">
                        <div className="space-y-1 text-sm">
                            <Row label={l("opening_balance")} value={s.summary.opening} />
                            <Row label={l("invoiced")} value={s.summary.invoiced} />
                            <Row label={l("received")} value={-s.summary.received} />
                            <Row label={l("credited")} value={-s.summary.credited} />
                        </div>
                        <div className="sm:text-right">
                            <div className="text-xs text-muted-foreground">{closing > 0 ? l("amount_due") : l("closing_balance")}</div>
                            <div className="text-2xl font-bold">{formatCurrency(closing)}</div>
                            <div className="text-xs text-muted-foreground">{l("as_at", { date: date(s.to) })}</div>
                            <Button asChild variant="outline" size="sm" className="mt-3">
                                <a href={pdf_url}>
                                    <Download className="mr-2 h-4 w-4" />
                                    {l("download_pdf")}
                                </a>
                            </Button>
                        </div>
                    </div>

                    <div className="overflow-x-auto p-6">
                        {s.format === "open_items" ? (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                                        <th className="pb-2 pr-2 font-medium">{l("number")}</th>
                                        <th className="pb-2 px-2 font-medium">{l("due_date")}</th>
                                        <th className="hidden pb-2 px-2 text-right font-medium sm:table-cell">{l("invoice_total")}</th>
                                        <th className="pb-2 pl-2 text-right font-medium">{l("outstanding")}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {s.open_items.length === 0 && (
                                        <tr>
                                            <td colSpan={4} className="py-3 text-center text-muted-foreground">
                                                {l("no_open_items")}
                                            </td>
                                        </tr>
                                    )}
                                    {s.open_items.map((i) => (
                                        <tr key={i.number} className="border-b last:border-0">
                                            <td className="py-2 pr-2">{i.number}</td>
                                            <td className={`py-2 px-2 ${i.days_overdue > 0 ? "text-red-600" : ""}`}>{date(i.due_date)}</td>
                                            <td className="hidden py-2 px-2 text-right tabular-nums sm:table-cell">{formatCurrency(i.total)}</td>
                                            <td className="py-2 pl-2 text-right tabular-nums">{formatCurrency(i.outstanding)}</td>
                                        </tr>
                                    ))}
                                    {s.aging.unapplied !== 0 && (
                                        <tr>
                                            <td colSpan={3} className="py-2 pr-2 text-muted-foreground">
                                                {l("unapplied")}
                                            </td>
                                            <td className="py-2 pl-2 text-right tabular-nums">{formatCurrency(s.aging.unapplied)}</td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        ) : (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                                        <th className="pb-2 pr-2 font-medium">{l("date")}</th>
                                        <th className="pb-2 px-2 font-medium">{l("number")}</th>
                                        <th className="hidden pb-2 px-2 text-right font-medium sm:table-cell">{l("debit")}</th>
                                        <th className="hidden pb-2 px-2 text-right font-medium sm:table-cell">{l("credit")}</th>
                                        <th className="pb-2 pl-2 text-right font-medium">{l("balance")}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr className="border-b">
                                        <td className="py-2 pr-2">{date(s.from)}</td>
                                        <td className="py-2 px-2 text-muted-foreground" colSpan={1}>
                                            {l("brought_forward")}
                                        </td>
                                        <td className="hidden sm:table-cell" />
                                        <td className="hidden sm:table-cell" />
                                        <td className="py-2 pl-2 text-right tabular-nums">{formatCurrency(s.summary.opening)}</td>
                                    </tr>
                                    {s.lines.length === 0 && (
                                        <tr>
                                            <td colSpan={5} className="py-3 text-center text-muted-foreground">
                                                {l("no_activity")}
                                            </td>
                                        </tr>
                                    )}
                                    {s.lines.map((line, i) => (
                                        <tr key={i} className="border-b last:border-0">
                                            <td className="py-2 pr-2">{date(line.date)}</td>
                                            <td className="py-2 px-2">
                                                <div>{line.number}</div>
                                                <div className="text-xs text-muted-foreground">
                                                    {l(`type_${line.type}`)}
                                                    <span className="sm:hidden"> · {formatCurrency(line.debit || -line.credit)}</span>
                                                </div>
                                            </td>
                                            <td className="hidden py-2 px-2 text-right tabular-nums sm:table-cell">{line.debit ? formatCurrency(line.debit) : ""}</td>
                                            <td className="hidden py-2 px-2 text-right tabular-nums sm:table-cell">{line.credit ? formatCurrency(line.credit) : ""}</td>
                                            <td className="py-2 pl-2 text-right tabular-nums">{formatCurrency(line.balance)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}

                        <div className="mt-6">
                            <div className="mb-2 text-xs font-medium uppercase text-muted-foreground">{l("aging")}</div>
                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                                {BUCKETS.map((b) => (
                                    <div key={b} className="rounded-lg border p-2 text-sm">
                                        <div className="text-xs text-muted-foreground">{l(`bucket_${b}`)}</div>
                                        <div className="tabular-nums">{formatCurrency(s.aging.buckets[b])}</div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>

                    {closing > 0 && (
                        <div className="border-t bg-muted/30 p-6">
                            <div className="mb-2 text-sm font-semibold">{l("payment_details")}</div>
                            {payment_accounts.length > 0 ? (
                                <div className="space-y-3 text-sm">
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
                                    <div className="text-muted-foreground">{l("reference_hint")}</div>
                                </div>
                            ) : (
                                <div className="text-sm text-muted-foreground">{l("no_payment_details", { company: company.name })}</div>
                            )}
                        </div>
                    )}

                    <div className="space-y-1 border-t p-6 text-xs text-muted-foreground">
                        <div>{l("snapshot_note", { date: date(s.generated_at) })}</div>
                        <div>{l("discrepancy")}</div>
                    </div>
                </div>

                <div className="space-y-1 text-center text-xs text-muted-foreground">
                    {(company.phone || company.email) && <div>{l("contact", { company: company.name })}</div>}
                    <div>{l("powered_by")}</div>
                </div>
            </div>
        </div>
    )
}

function Row({ label, value }: { label: string; value: number }) {
    return (
        <div className="flex justify-between">
            <span className="text-muted-foreground">{label}</span>
            <span className="tabular-nums">{formatCurrency(value)}</span>
        </div>
    )
}
