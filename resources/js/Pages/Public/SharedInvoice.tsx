import { useEffect, useState } from "react"
import { Head, router } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Badge } from "@/Components/ui/badge"
import { CheckCircle2, CreditCard, Download, Languages, Loader2 } from "lucide-react"
import { formatCurrency } from "@/lib/format"

// G0-04: the page a customer opens from a shared invoice link. No login, no app chrome.
// G4-03: Pay now (CHIP) when the company is connected. "Paid" is shown only once the signed webhook
// recorded the payment; after the redirect back the page polls for that.

type Status = "paid" | "partial" | "overdue" | "unpaid"

interface Props {
    company: { name: string; logo_url: string | null; address: string | null; phone: string | null; email: string | null }
    invoice: {
        number: string
        date: string | null
        due_date: string | null
        status: Status
        customer_name: string | null
        subtotal: number
        discount_amount: number
        tax_amount: number
        shipping_amount: number
        total: number
        paid_amount: number
        outstanding_amount: number
        items: { description: string; quantity: number; unit: string | null; unit_price: number; total: number }[]
    }
    payment_accounts: { bank_name: string; holder: string; account_number: string; qr_url?: string | null; qr_label?: string | null }[]
    locale: "ms" | "en"
    labels: Record<string, string>
    pdf_url: string
    switch_url: string
    pay_url: string | null
    payment_state: "paid" | "confirming" | "failed" | "error" | "unavailable" | null
}

const POLL_MS = 3000
const POLL_MAX = 40 // about 2 minutes

const statusStyle: Record<Status, string> = {
    paid: "bg-green-100 text-green-800 border-green-200",
    partial: "bg-amber-100 text-amber-800 border-amber-200",
    overdue: "bg-red-100 text-red-800 border-red-200",
    unpaid: "bg-slate-100 text-slate-800 border-slate-200",
}

export default function SharedInvoice({ company, invoice, payment_accounts, locale, labels, pdf_url, switch_url, pay_url, payment_state }: Props) {
    const l = (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce((text, [k, v]) => text.replace(`:${k}`, v), labels[key] ?? key)

    const date = (value: string | null) =>
        value
            ? new Intl.DateTimeFormat(locale === "ms" ? "ms-MY" : "en-MY", { day: "numeric", month: "long", year: "numeric" }).format(new Date(value))
            : "-"

    const paidOnline = payment_state === "paid"
    const isOpen = invoice.status !== "paid" && !paidOnline
    const [paying, setPaying] = useState(false)
    const [polls, setPolls] = useState(0)

    // Back from CHIP: reload until the webhook has recorded the payment (or give up quietly).
    useEffect(() => {
        if (payment_state !== "confirming" || polls >= POLL_MAX) return
        const timer = setTimeout(() => {
            router.reload({ only: ["payment_state", "invoice", "pay_url"], onFinish: () => setPolls((n) => n + 1) })
        }, POLL_MS)
        return () => clearTimeout(timer)
    }, [payment_state, polls])

    const payNow = () => {
        if (!pay_url) return
        setPaying(true)
        router.post(pay_url, {}, { onFinish: () => setPaying(false) })
    }

    const notice = (() => {
        switch (payment_state) {
            case "paid":
                return { className: "border-green-200 bg-green-50 text-green-800", icon: <CheckCircle2 className="h-4 w-4" />, text: l("payment_received") }
            case "confirming":
                return {
                    className: "border-amber-200 bg-amber-50 text-amber-800",
                    icon: <Loader2 className={`h-4 w-4 ${polls < POLL_MAX ? "animate-spin" : ""}`} />,
                    text: polls < POLL_MAX ? l("payment_confirming") : l("payment_confirming_slow", { company: company.name }),
                }
            case "failed":
                return { className: "border-slate-200 bg-slate-50 text-slate-700", icon: null, text: l("payment_failed") }
            case "error":
                return { className: "border-red-200 bg-red-50 text-red-800", icon: null, text: l("payment_error") }
            case "unavailable":
                return { className: "border-slate-200 bg-slate-50 text-slate-700", icon: null, text: l("payment_unavailable") }
            default:
                return null
        }
    })()

    return (
        <div className="min-h-screen bg-muted/40 py-6 sm:py-10 px-4">
            <Head title={`${l("invoice")} ${invoice.number} · ${company.name}`}>
                <meta name="robots" content="noindex, nofollow" />
            </Head>

            <div className="mx-auto max-w-3xl space-y-4">
                <div className="flex justify-end">
                    <a href={switch_url} className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
                        <Languages className="h-4 w-4" />
                        {l("switch_language")}
                    </a>
                </div>

                {notice && (
                    <div role="status" className={`flex items-center gap-2 rounded-xl border px-4 py-3 text-sm ${notice.className}`}>
                        {notice.icon}
                        {notice.text}
                    </div>
                )}

                <div className="rounded-2xl border bg-card shadow-sm">
                    {/* Header */}
                    <div className="flex flex-col gap-4 border-b p-6 sm:flex-row sm:items-start sm:justify-between">
                        <div className="space-y-1">
                            {company.logo_url ? (
                                <img src={company.logo_url} alt={company.name} className="mb-2 max-h-14 max-w-[200px] object-contain" />
                            ) : null}
                            <div className="text-lg font-semibold">{company.name}</div>
                            {company.address && <div className="whitespace-pre-line text-sm text-muted-foreground">{company.address}</div>}
                            {(company.phone || company.email) && (
                                <div className="text-sm text-muted-foreground">{[company.phone, company.email].filter(Boolean).join(" · ")}</div>
                            )}
                        </div>
                        <div className="space-y-2 sm:text-right">
                            <div className="text-xs uppercase tracking-wide text-muted-foreground">{l("invoice")}</div>
                            <div className="text-xl font-bold">{invoice.number}</div>
                            <Badge variant="outline" className={statusStyle[paidOnline ? "paid" : invoice.status]}>
                                {l(`status_${paidOnline ? "paid" : invoice.status}`)}
                            </Badge>
                        </div>
                    </div>

                    {/* Amount due */}
                    <div className="grid gap-4 border-b p-6 sm:grid-cols-3">
                        <div>
                            <div className="text-xs text-muted-foreground">{l("bill_to")}</div>
                            <div className="font-medium">{invoice.customer_name ?? "-"}</div>
                        </div>
                        <div>
                            <div className="text-xs text-muted-foreground">{l("date")}</div>
                            <div className="font-medium">{date(invoice.date)}</div>
                            <div className="mt-2 text-xs text-muted-foreground">{l("due_date")}</div>
                            <div className={`font-medium ${invoice.status === "overdue" ? "text-red-600" : ""}`}>{date(invoice.due_date)}</div>
                        </div>
                        <div className="sm:text-right">
                            <div className="text-xs text-muted-foreground">{l("amount_due")}</div>
                            <div className="text-2xl font-bold">{formatCurrency(paidOnline ? 0 : invoice.outstanding_amount)}</div>
                            {pay_url && isOpen && payment_state !== "confirming" && (
                                <div className="mt-3 space-y-1">
                                    <Button onClick={payNow} disabled={paying} className="w-full sm:w-auto">
                                        {paying ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <CreditCard className="mr-2 h-4 w-4" />}
                                        {paying ? l("paying") : l("pay_now")}
                                    </Button>
                                    <div className="text-xs text-muted-foreground">{l("pay_now_hint")}</div>
                                </div>
                            )}
                            <Button asChild variant="outline" size="sm" className="mt-3">
                                <a href={pdf_url}>
                                    <Download className="mr-2 h-4 w-4" />
                                    {l("download_pdf")}
                                </a>
                            </Button>
                        </div>
                    </div>

                    {/* Lines */}
                    <div className="overflow-x-auto p-6">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                                    <th className="pb-2 pr-2 font-medium">{l("description")}</th>
                                    <th className="pb-2 px-2 text-right font-medium">{l("quantity")}</th>
                                    <th className="hidden pb-2 px-2 text-right font-medium sm:table-cell">{l("unit_price")}</th>
                                    <th className="pb-2 pl-2 text-right font-medium">{l("amount")}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {invoice.items.map((item, i) => (
                                    <tr key={i} className="border-b last:border-0">
                                        <td className="py-2 pr-2">{item.description}</td>
                                        <td className="py-2 px-2 text-right tabular-nums">
                                            {item.quantity} {item.unit ?? ""}
                                        </td>
                                        <td className="hidden py-2 px-2 text-right tabular-nums sm:table-cell">{formatCurrency(item.unit_price)}</td>
                                        <td className="py-2 pl-2 text-right tabular-nums">{formatCurrency(item.total)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>

                        <div className="ml-auto mt-4 w-full max-w-xs space-y-1 text-sm">
                            <Row label={l("subtotal")} value={invoice.subtotal} />
                            {invoice.discount_amount > 0 && <Row label={l("discount")} value={-invoice.discount_amount} />}
                            {invoice.tax_amount > 0 && <Row label={l("tax")} value={invoice.tax_amount} />}
                            {invoice.shipping_amount > 0 && <Row label={l("shipping")} value={invoice.shipping_amount} />}
                            <Row label={l("total")} value={invoice.total} bold />
                            {invoice.paid_amount > 0 && <Row label={l("paid")} value={-invoice.paid_amount} />}
                            <Row label={l("amount_due")} value={invoice.outstanding_amount} bold />
                        </div>
                    </div>

                    {/* Payment details */}
                    {isOpen && (
                        <div className="border-t bg-muted/30 p-6">
                            <div className="mb-2 text-sm font-semibold">{l("payment_details")}</div>
                            {payment_accounts.length > 0 ? (
                                <div className="space-y-3 text-sm">
                                    <div className="text-muted-foreground">{pay_url ? l("or_bank_transfer") : l("pay_to")}</div>
                                    {payment_accounts.map((a, i) => (
                                        <div key={i} className="rounded-lg border bg-card p-3">
                                            <div className="font-medium">{a.holder}</div>
                                            <div>
                                                {l("bank")}: {a.bank_name}
                                            </div>
                                            <div className="font-mono">
                                                {l("account_no")}: {a.account_number}
                                            </div>
                                            {a.qr_url && (
                                                <div className="mt-3 flex flex-col items-center gap-2 border-t pt-3 text-center sm:flex-row sm:items-start sm:text-left">
                                                    <img src={a.qr_url} alt={a.qr_label ?? "Payment QR"} className="h-44 w-44 rounded border bg-white object-contain p-1" />
                                                    <div className="space-y-2 text-xs text-muted-foreground">
                                                        {a.qr_label && <div className="font-medium text-foreground">{a.qr_label}</div>}
                                                        <div>{l("qr_caption", { amount: formatCurrency(invoice.outstanding_amount), number: invoice.number })}</div>
                                                        <a href={a.qr_url} download className="inline-block underline">
                                                            {l("save_qr")}
                                                        </a>
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    ))}
                                    <div className="text-muted-foreground">{l("reference_hint", { number: invoice.number })}</div>
                                </div>
                            ) : (
                                <div className="text-sm text-muted-foreground">{l("no_payment_details", { company: company.name })}</div>
                            )}
                        </div>
                    )}
                </div>

                <div className="space-y-1 text-center text-xs text-muted-foreground">
                    {(company.phone || company.email) && <div>{l("contact", { company: company.name })}</div>}
                    <div>{l("powered_by")}</div>
                </div>
            </div>
        </div>
    )
}

function Row({ label, value, bold = false }: { label: string; value: number; bold?: boolean }) {
    return (
        <div className={`flex justify-between ${bold ? "border-t pt-1 font-semibold" : ""}`}>
            <span>{label}</span>
            <span className="tabular-nums">{formatCurrency(value)}</span>
        </div>
    )
}
