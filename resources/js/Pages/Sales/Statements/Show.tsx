import { useState } from "react"
import axios from "axios"
import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Checkbox } from "@/Components/ui/checkbox"
import { Switch } from "@/Components/ui/switch"
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "@/Components/ui/dropdown-menu"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog"
import { useToast } from "@/hooks/use-toast"
import { usePermissions } from "@/hooks/use-permissions"
import { formatCurrency, formatDate } from "@/lib/format"
import { Alert, AlertDescription } from "@/Components/ui/alert"
import { ArrowLeft, ChevronDown, Download, Flag, Link2, Mail, Scale, Send } from "lucide-react"
import DeliveryLogCard, { InvoiceDelivery } from "../Invoices/DeliveryLogCard"

// G3-02: Statement of Account for one customer. Live figures from CustomerLedger; sending freezes a
// snapshot so the customer's link and PDF keep showing what was sent.

const BUCKETS = ["current", "1_30", "31_60", "61_90", "over_90"] as const
type Bucket = (typeof BUCKETS)[number]
type Locale = "ms" | "en"
type Format = "activity" | "open_items"

interface Line {
    type: "invoice" | "receipt" | "credit_note" | "credit_sale" | "credit_payment"
    id: number
    // The document to open: the credit sale for a payment collected on it. Missing on old snapshots.
    source_id?: number
    number: string
    date: string
    due_date: string | null
    reference: string | null
    debit: number
    credit: number
    balance: number
}

interface OpenItem {
    number: string
    date: string
    due_date: string
    total: number
    outstanding: number
    days_overdue: number
}

interface Statement {
    format: Format
    from: string
    to: string
    summary: { opening: number; invoiced: number; received: number; credited: number; closing: number }
    lines: Line[]
    open_items: OpenItem[]
    aging: { buckets: Record<Bucket, number>; unapplied: number; total: number }
}

interface Props {
    customer: { id: number; name: string; email: string | null; in_dispute: boolean; dispute_note: string | null }
    demandLetter: { id: number; number: string; issued_on: string; deadline_on: string } | null
    demandLettersEnabled: boolean
    filters: { from: string; to: string; format: Format; locale: Locale }
    statement: Statement
    emailDefaults: Record<Locale, { subject: string; body: string }>
    deliveries: InvoiceDelivery[]
}

const docRoute: Record<Line["type"], string> = {
    invoice: "sales.invoices.show",
    receipt: "sales.receipts.show",
    credit_note: "sales.credit-notes.edit",
    credit_sale: "sales.cash-transactions.show",
    credit_payment: "sales.cash-transactions.show",
}

export default function StatementShow({ customer, demandLetter, demandLettersEnabled, filters, statement, emailDefaults, deliveries }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const { toast } = useToast()
    const [from, setFrom] = useState(filters.from)
    const [to, setTo] = useState(filters.to)
    const [format, setFormat] = useState<Format>(filters.format)
    const [locale, setLocale] = useState<Locale>(filters.locale)
    const [emailOpen, setEmailOpen] = useState(false)

    // What the PDF / email / link use: the period on screen, not unsaved edits in the date fields.
    const current = { from: filters.from, to: filters.to, format: filters.format, locale }

    const reload = (next: Partial<typeof current> = {}) =>
        router.get(route("sales.customers.statement", customer.id), { from, to, format, locale, ...next }, { preserveState: true, preserveScroll: true })

    const form = useForm({
        recipient: customer.email ?? "",
        cc: "",
        subject: emailDefaults[locale].subject,
        body: emailDefaults[locale].body,
        attach_pdf: true,
    })

    const openEmail = () => {
        form.setData((d) => ({ ...d, subject: emailDefaults[locale].subject, body: emailDefaults[locale].body }))
        setEmailOpen(true)
    }

    const submitEmail = (e: React.FormEvent) => {
        e.preventDefault()
        form.post(route("sales.customers.statement.send.email", { customer: customer.id, ...current }), {
            preserveScroll: true,
            onSuccess: () => setEmailOpen(false),
        })
    }

    const copyLink = async () => {
        try {
            const { data } = await axios.post(route("sales.customers.statement.link", { customer: customer.id, ...current }))
            try {
                await navigator.clipboard.writeText(data.url)
                toast({ title: t("statement.linkCopied"), description: data.url })
            } catch {
                window.prompt(t("statement.copyThisLink"), data.url)
            }
            router.reload({ only: ["deliveries"] })
        } catch (e: any) {
            toast({ title: "Error", description: e?.response?.data?.message ?? t("statement.linkFailed"), variant: "destructive" })
        }
    }

    // G3-03
    const toggleDispute = () => {
        if (customer.in_dispute) {
            router.post(route("sales.customers.dispute", customer.id), { in_dispute: false }, { preserveScroll: true })
            return
        }
        const note = window.prompt(t("demand.disputePrompt"))
        if (note === null) return
        router.post(route("sales.customers.dispute", customer.id), { in_dispute: true, note }, { preserveScroll: true })
    }

    const s = statement
    const hasUnapplied = s.aging.unapplied !== 0

    return (
        <DashboardLayout header={t("statement.title")}>
            <Head title={`${t("statement.title")} · ${customer.name}`} />

            <div className="space-y-6 p-6">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Button variant="ghost" asChild>
                        <Link href={route("master.customers.index")}>
                            <ArrowLeft className="mr-2 h-4 w-4" />
                            {t("statement.backToCustomers")}
                        </Link>
                    </Button>
                    <div className="flex flex-wrap gap-2">
                        {can("sales.edit") && (
                            <Button variant="ghost" onClick={toggleDispute}>
                                <Flag className="mr-2 h-4 w-4" />
                                {customer.in_dispute ? t("demand.clearDispute") : t("demand.markDispute")}
                            </Button>
                        )}
                        {demandLettersEnabled && can("sales.approve") && !customer.in_dispute && s.summary.closing > 0 && (
                            <Button variant="outline" asChild>
                                <Link href={route("sales.demand-letters.create", customer.id)}>
                                    <Scale className="mr-2 h-4 w-4" />
                                    {t("demand.issueButton")}
                                </Link>
                            </Button>
                        )}
                        <Button variant="outline" asChild>
                            <a href={route("sales.customers.statement.pdf", { customer: customer.id, ...current })} target="_blank">
                                <Download className="mr-2 h-4 w-4" />
                                {t("statement.downloadPdf")}
                            </a>
                        </Button>
                        {can("sales.create") && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button>
                                        <Send className="mr-2 h-4 w-4" />
                                        {t("statement.send")}
                                        <ChevronDown className="ml-2 h-4 w-4" />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem onSelect={openEmail}>
                                        <Mail className="mr-2 h-4 w-4" />
                                        {t("statement.email")}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={copyLink}>
                                        <Link2 className="mr-2 h-4 w-4" />
                                        {t("statement.copyLink")}
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </div>
                </div>

                {customer.in_dispute && (
                    <Alert>
                        <Flag className="h-4 w-4" />
                        <AlertDescription>
                            {t("demand.inDispute")}
                            {customer.dispute_note ? ` — ${customer.dispute_note}` : ""}
                        </AlertDescription>
                    </Alert>
                )}
                {demandLetter && (
                    <Alert>
                        <Scale className="h-4 w-4" />
                        <AlertDescription>
                            <Link href={route("sales.demand-letters.show", demandLetter.id)} className="font-medium hover:underline">
                                {t("demand.openLetter", { number: demandLetter.number, issued: formatDate(demandLetter.issued_on), deadline: formatDate(demandLetter.deadline_on) })}
                            </Link>
                        </AlertDescription>
                    </Alert>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{customer.name}</CardTitle>
                        <CardDescription>{t("statement.subtitle")}</CardDescription>
                    </CardHeader>
                    <CardContent className="flex flex-wrap items-end gap-4">
                        <div className="space-y-2">
                            <Label htmlFor="from">{t("statement.from")}</Label>
                            <Input id="from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} className="w-44" />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="to">{t("statement.to")}</Label>
                            <Input id="to" type="date" value={to} onChange={(e) => setTo(e.target.value)} className="w-44" />
                        </div>
                        <Button onClick={() => reload()}>{t("statement.apply")}</Button>
                        <div className="flex items-center gap-2">
                            <Switch
                                id="open_items"
                                checked={format === "open_items"}
                                onCheckedChange={(c) => {
                                    const next: Format = c ? "open_items" : "activity"
                                    setFormat(next)
                                    reload({ format: next })
                                }}
                            />
                            <Label htmlFor="open_items" className="cursor-pointer">
                                {t("statement.openItemsOnly")}
                            </Label>
                        </div>
                        <div className="ml-auto flex gap-1">
                            {(["ms", "en"] as Locale[]).map((l) => (
                                <Button key={l} type="button" size="sm" variant={locale === l ? "secondary" : "ghost"} onClick={() => setLocale(l)}>
                                    {l === "ms" ? "Bahasa Melayu" : "English"}
                                </Button>
                            ))}
                        </div>
                    </CardContent>
                </Card>

                <div className="grid grid-cols-2 gap-4 md:grid-cols-5">
                    <Summary label={t("statement.opening")} value={s.summary.opening} />
                    <Summary label={t("statement.invoiced")} value={s.summary.invoiced} />
                    <Summary label={t("statement.received")} value={-s.summary.received} />
                    <Summary label={t("statement.credited")} value={-s.summary.credited} />
                    <Summary label={t("statement.closing")} value={s.summary.closing} strong />
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>{format === "open_items" ? t("statement.openItems") : t("statement.transactions")}</CardTitle>
                        <CardDescription>
                            {formatDate(s.from)} – {formatDate(s.to)}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {s.format === "open_items" ? (
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t("statement.document")}</TableHead>
                                        <TableHead>{t("statement.date")}</TableHead>
                                        <TableHead>{t("statement.dueDate")}</TableHead>
                                        <TableHead className="text-right">{t("statement.daysOverdue")}</TableHead>
                                        <TableHead className="text-right">{t("statement.invoiceTotal")}</TableHead>
                                        <TableHead className="text-right">{t("statement.outstanding")}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {s.open_items.length === 0 && (
                                        <TableRow>
                                            <TableCell colSpan={6} className="text-center text-muted-foreground">
                                                {t("statement.noOpenItems")}
                                            </TableCell>
                                        </TableRow>
                                    )}
                                    {s.open_items.map((i) => (
                                        <TableRow key={i.number}>
                                            <TableCell className="font-medium">{i.number}</TableCell>
                                            <TableCell>{formatDate(i.date)}</TableCell>
                                            <TableCell>{formatDate(i.due_date)}</TableCell>
                                            <TableCell className={`text-right ${i.days_overdue > 0 ? "text-red-600" : ""}`}>{i.days_overdue || "-"}</TableCell>
                                            <TableCell className="text-right tabular-nums">{formatCurrency(i.total)}</TableCell>
                                            <TableCell className="text-right tabular-nums">{formatCurrency(i.outstanding)}</TableCell>
                                        </TableRow>
                                    ))}
                                    {hasUnapplied && (
                                        <TableRow>
                                            <TableCell colSpan={5} className="text-muted-foreground">
                                                {t("statement.unapplied")}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">{formatCurrency(s.aging.unapplied)}</TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                                <TableFooter>
                                    <TableRow>
                                        <TableCell colSpan={5} className="text-right font-semibold">
                                            {t("statement.closing")}
                                        </TableCell>
                                        <TableCell className="text-right font-semibold tabular-nums">{formatCurrency(s.summary.closing)}</TableCell>
                                    </TableRow>
                                </TableFooter>
                            </Table>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t("statement.date")}</TableHead>
                                        <TableHead>{t("statement.type")}</TableHead>
                                        <TableHead>{t("statement.document")}</TableHead>
                                        <TableHead>{t("statement.reference")}</TableHead>
                                        <TableHead className="text-right">{t("statement.debit")}</TableHead>
                                        <TableHead className="text-right">{t("statement.credit")}</TableHead>
                                        <TableHead className="text-right">{t("statement.balance")}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    <TableRow>
                                        <TableCell>{formatDate(s.from)}</TableCell>
                                        <TableCell colSpan={5} className="text-muted-foreground">
                                            {t("statement.broughtForward")}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">{formatCurrency(s.summary.opening)}</TableCell>
                                    </TableRow>
                                    {s.lines.length === 0 && (
                                        <TableRow>
                                            <TableCell colSpan={7} className="text-center text-muted-foreground">
                                                {t("statement.noActivity")}
                                            </TableCell>
                                        </TableRow>
                                    )}
                                    {s.lines.map((l) => (
                                        <TableRow key={`${l.type}-${l.id}`}>
                                            <TableCell>{formatDate(l.date)}</TableCell>
                                            <TableCell>{t(`statement.lineType.${l.type}`)}</TableCell>
                                            <TableCell>
                                                <Link href={route(docRoute[l.type], l.source_id ?? l.id)} className="font-medium hover:underline">
                                                    {l.number}
                                                </Link>
                                            </TableCell>
                                            <TableCell className="text-muted-foreground">
                                                {l.type === "invoice" && l.due_date ? `${t("statement.due")} ${formatDate(l.due_date)}` : l.reference ?? ""}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">{l.debit ? formatCurrency(l.debit) : ""}</TableCell>
                                            <TableCell className="text-right tabular-nums">{l.credit ? formatCurrency(l.credit) : ""}</TableCell>
                                            <TableCell className="text-right tabular-nums">{formatCurrency(l.balance)}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                                <TableFooter>
                                    <TableRow>
                                        <TableCell colSpan={6} className="text-right font-semibold">
                                            {t("statement.closing")}
                                        </TableCell>
                                        <TableCell className="text-right font-semibold tabular-nums">{formatCurrency(s.summary.closing)}</TableCell>
                                    </TableRow>
                                </TableFooter>
                            </Table>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t("statement.aging")}</CardTitle>
                        <CardDescription>{t("statement.agingAsAt", { date: formatDate(s.to) })}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <div className={`grid grid-cols-2 gap-3 ${hasUnapplied ? "md:grid-cols-7" : "md:grid-cols-6"}`}>
                            {BUCKETS.map((b) => (
                                <div key={b} className="rounded-lg border p-3">
                                    <div className="text-xs text-muted-foreground">{t(`arAging.bucket.${b}`)}</div>
                                    <div className="font-semibold tabular-nums">{formatCurrency(s.aging.buckets[b])}</div>
                                </div>
                            ))}
                            {hasUnapplied && (
                                <div className="rounded-lg border p-3">
                                    <div className="text-xs text-muted-foreground">{t("statement.unapplied")}</div>
                                    <div className="font-semibold tabular-nums">{formatCurrency(s.aging.unapplied)}</div>
                                </div>
                            )}
                            <div className="rounded-lg border bg-muted/40 p-3">
                                <div className="text-xs text-muted-foreground">{t("statement.total")}</div>
                                <div className="font-semibold tabular-nums">{formatCurrency(s.aging.total)}</div>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                <DeliveryLogCard deliveries={deliveries} />
            </div>

            <Dialog open={emailOpen} onOpenChange={setEmailOpen}>
                <DialogContent className="sm:max-w-xl">
                    <form onSubmit={submitEmail} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>{t("statement.emailTitle")}</DialogTitle>
                            <DialogDescription>{t("statement.emailDesc")}</DialogDescription>
                        </DialogHeader>

                        <div className="text-sm text-muted-foreground">
                            {formatDate(current.from)} – {formatDate(current.to)} · {current.locale === "ms" ? "Bahasa Melayu" : "English"} ·{" "}
                            {formatCurrency(s.summary.closing)}
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <Label htmlFor="st_to">{t("statement.emailTo")} *</Label>
                                <Input id="st_to" type="email" value={form.data.recipient} onChange={(e) => form.setData("recipient", e.target.value)} required />
                                {form.errors.recipient && <p className="mt-1 text-sm text-red-600">{form.errors.recipient}</p>}
                            </div>
                            <div>
                                <Label htmlFor="st_cc">CC</Label>
                                <Input id="st_cc" type="email" value={form.data.cc} onChange={(e) => form.setData("cc", e.target.value)} />
                                {form.errors.cc && <p className="mt-1 text-sm text-red-600">{form.errors.cc}</p>}
                            </div>
                        </div>

                        <div>
                            <Label htmlFor="st_subject">{t("statement.emailSubject")} *</Label>
                            <Input id="st_subject" value={form.data.subject} onChange={(e) => form.setData("subject", e.target.value)} required />
                            {form.errors.subject && <p className="mt-1 text-sm text-red-600">{form.errors.subject}</p>}
                        </div>

                        <div>
                            <Label htmlFor="st_body">{t("statement.emailMessage")} *</Label>
                            <Textarea id="st_body" rows={8} value={form.data.body} onChange={(e) => form.setData("body", e.target.value)} required />
                            {form.errors.body && <p className="mt-1 text-sm text-red-600">{form.errors.body}</p>}
                        </div>

                        <div className="flex items-center space-x-2">
                            <Checkbox id="st_pdf" checked={form.data.attach_pdf} onCheckedChange={(c) => form.setData("attach_pdf", c === true)} />
                            <Label htmlFor="st_pdf" className="cursor-pointer">
                                {t("statement.attachPdf")}
                            </Label>
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setEmailOpen(false)}>
                                {t("statement.cancel")}
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                <Send className="mr-2 h-4 w-4" />
                                {form.processing ? t("statement.sending") : t("statement.sendEmail")}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </DashboardLayout>
    )
}

function Summary({ label, value, strong = false }: { label: string; value: number; strong?: boolean }) {
    return (
        <Card className={strong ? "border-primary" : ""}>
            <CardContent className="pt-6">
                <div className="text-xs text-muted-foreground">{label}</div>
                <div className={`tabular-nums ${strong ? "text-xl font-bold" : "text-lg font-semibold"}`}>{formatCurrency(value)}</div>
            </CardContent>
        </Card>
    )
}
