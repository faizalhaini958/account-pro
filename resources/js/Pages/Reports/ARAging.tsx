import { Fragment, useState } from "react"
import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { ChevronDown, ChevronRight, Download, FileSpreadsheet, FileText } from "lucide-react"
import { usePermissions } from "@/hooks/use-permissions"

// G3-01: AR aging as at any date, grouped by customer (CustomerLedger). Expand a customer for its
// invoices. "Unapplied" = receipts or credit notes not matched to an open invoice (shown as minus).

const BUCKETS = ["current", "1_30", "31_60", "61_90", "over_90"] as const
type Bucket = (typeof BUCKETS)[number]

interface AgingInvoice {
    // credit_sale: a cash receipt sold on credit (hutang). Missing means invoice.
    type?: "invoice" | "credit_sale"
    id: number
    number: string
    date: string
    due_date: string
    total: number
    outstanding: number
    days_overdue: number
    bucket: Bucket
}

interface AgingCustomer {
    id: number
    name: string
    buckets: Record<Bucket, number>
    unapplied: number
    total: number
    invoices: AgingInvoice[]
}

interface Props {
    report: {
        as_of: string
        customers: AgingCustomer[]
        totals: Record<Bucket | "unapplied", number>
        grand_total: number
    }
    filters: { as_of: string; customer_id: number | null }
    customers: { id: number; name: string; phone?: string | null }[]
    demandLetters: Record<number, { id: number; number: string; issued_on: string; deadline_on: string }>
}

const ALL = "all"

const bucketColour: Record<Bucket, string> = {
    current: "",
    "1_30": "text-yellow-600",
    "31_60": "text-orange-600",
    "61_90": "text-red-600",
    over_90: "text-red-800",
}

export default function ARAging({ report, filters, customers, demandLetters }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [asOf, setAsOf] = useState(filters.as_of)
    const [customerId, setCustomerId] = useState(filters.customer_id ? String(filters.customer_id) : ALL)
    const [open, setOpen] = useState<Set<number>>(new Set(filters.customer_id ? [filters.customer_id] : []))

    const params = (extra: Record<string, string> = {}) => ({
        as_of: asOf,
        ...(customerId !== ALL ? { customer_id: customerId } : {}),
        ...extra,
    })

    const apply = () => router.get(route("reports.ar-aging"), params(), { preserveState: true, preserveScroll: true })
    const exportAs = (format: "pdf" | "csv" | "excel") => {
        window.location.href = route("reports.ar-aging", params({ format }))
    }

    const toggle = (id: number) =>
        setOpen((prev) => {
            const next = new Set(prev)
            if (next.has(id)) next.delete(id)
            else next.add(id)
            return next
        })

    const money = (amount: number) => new Intl.NumberFormat("en-MY", { style: "currency", currency: "MYR" }).format(amount)
    const bucketLabel = (b: Bucket) => t(`arAging.bucket.${b}`)
    const hasUnapplied = report.totals.unapplied !== 0

    return (
        <DashboardLayout header={t("arAging.title")}>
            <Head title={t("arAging.title")} />

            <div className="space-y-6 p-6">
                <Card>
                    <CardContent className="flex flex-wrap items-end gap-4 pt-6">
                        <div className="space-y-2">
                            <Label htmlFor="as_of">{t("arAging.asOf")}</Label>
                            <Input id="as_of" type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} className="w-44" />
                        </div>
                        <div className="space-y-2">
                            <Label>{t("arAging.customer")}</Label>
                            <Select value={customerId} onValueChange={setCustomerId}>
                                <SelectTrigger className="w-64">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>{t("arAging.allCustomers")}</SelectItem>
                                    {customers.map((c) => (
                                        <SelectItem key={c.id} value={String(c.id)}>
                                            {c.phone ? `${c.phone} · ` : ""}{c.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <Button onClick={apply}>{t("arAging.apply")}</Button>
                        <div className="ml-auto flex flex-wrap gap-2">
                            <Button variant="outline" onClick={() => exportAs("pdf")}>
                                <FileText className="mr-2 h-4 w-4" />
                                PDF
                            </Button>
                            <Button variant="outline" onClick={() => exportAs("csv")}>
                                <Download className="mr-2 h-4 w-4" />
                                CSV
                            </Button>
                            {can("reports.export") && (
                                <Button variant="outline" onClick={() => exportAs("excel")}>
                                    <FileSpreadsheet className="mr-2 h-4 w-4" />
                                    Excel
                                </Button>
                            )}
                        </div>
                    </CardContent>
                </Card>

                <div className="grid grid-cols-2 gap-4 md:grid-cols-3 lg:grid-cols-6">
                    {BUCKETS.map((b) => (
                        <Card key={b}>
                            <CardHeader className="pb-2">
                                <CardDescription>{bucketLabel(b)}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <div className={`text-2xl font-bold ${bucketColour[b]}`}>{money(report.totals[b])}</div>
                            </CardContent>
                        </Card>
                    ))}
                    <Card className="bg-primary text-primary-foreground">
                        <CardHeader className="pb-2">
                            <CardDescription className="text-primary-foreground/80">{t("arAging.totalAr")}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{money(report.grand_total)}</div>
                            {hasUnapplied && (
                                <div className="text-xs text-primary-foreground/80">
                                    {t("arAging.unapplied")}: {money(report.totals.unapplied)}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>{t("arAging.byCustomer")}</CardTitle>
                        <CardDescription>{t("arAging.byCustomerDesc", { date: report.as_of })}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t("arAging.customer")}</TableHead>
                                    {BUCKETS.map((b) => (
                                        <TableHead key={b} className="text-right">
                                            {bucketLabel(b)}
                                        </TableHead>
                                    ))}
                                    {hasUnapplied && <TableHead className="text-right">{t("arAging.unapplied")}</TableHead>}
                                    <TableHead className="text-right">{t("arAging.total")}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {report.customers.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={8} className="text-center text-muted-foreground">
                                            {t("arAging.empty")}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    report.customers.map((c) => (
                                        <Fragment key={c.id}>
                                            <TableRow className="cursor-pointer" onClick={() => toggle(c.id)}>
                                                <TableCell className="font-medium">
                                                    <span className="flex items-center gap-1">
                                                        {open.has(c.id) ? <ChevronDown className="h-4 w-4" /> : <ChevronRight className="h-4 w-4" />}
                                                        {c.name}
                                                        <span className="text-xs text-muted-foreground">({c.invoices.length})</span>
                                                        {can("sales.view") && (
                                                            <Link
                                                                href={route("sales.customers.statement", { customer: c.id, to: report.as_of })}
                                                                onClick={(e) => e.stopPropagation()}
                                                                className="ml-2 text-xs font-normal text-primary hover:underline"
                                                            >
                                                                {t("statement.title")}
                                                            </Link>
                                                        )}
                                                        {demandLetters[c.id] && (
                                                            <Link
                                                                href={route("sales.demand-letters.show", demandLetters[c.id].id)}
                                                                onClick={(e) => e.stopPropagation()}
                                                                className="ml-2 rounded border border-amber-200 bg-amber-50 px-1.5 text-xs font-normal text-amber-800 hover:underline"
                                                            >
                                                                {t("demand.agingBadge", { issued: demandLetters[c.id].issued_on, deadline: demandLetters[c.id].deadline_on })}
                                                            </Link>
                                                        )}
                                                    </span>
                                                </TableCell>
                                                {BUCKETS.map((b) => (
                                                    <TableCell key={b} className={`text-right ${c.buckets[b] ? bucketColour[b] : "text-muted-foreground"}`}>
                                                        {c.buckets[b] ? money(c.buckets[b]) : "—"}
                                                    </TableCell>
                                                ))}
                                                {hasUnapplied && (
                                                    <TableCell className="text-right text-muted-foreground">{c.unapplied ? money(c.unapplied) : "—"}</TableCell>
                                                )}
                                                <TableCell className="text-right font-semibold">{money(c.total)}</TableCell>
                                            </TableRow>
                                            {open.has(c.id) &&
                                                c.invoices.map((inv) => (
                                                    <TableRow key={`${c.id}-${inv.type ?? "invoice"}-${inv.id}`} className="bg-muted/40 text-sm">
                                                        <TableCell className="pl-10">
                                                            <Link
                                                                href={route(inv.type === "credit_sale" ? "sales.cash-transactions.show" : "sales.invoices.show", inv.id)}
                                                                className="hover:underline"
                                                            >
                                                                {inv.number}
                                                            </Link>
                                                            <div className="text-xs text-muted-foreground">
                                                                {t("arAging.due")} {inv.due_date}
                                                                {inv.days_overdue > 0 && ` · ${t("arAging.daysOverdue", { days: inv.days_overdue })}`}
                                                            </div>
                                                        </TableCell>
                                                        {BUCKETS.map((b) => (
                                                            <TableCell key={b} className="text-right">
                                                                {inv.bucket === b ? money(inv.outstanding) : ""}
                                                            </TableCell>
                                                        ))}
                                                        {hasUnapplied && <TableCell />}
                                                        <TableCell />
                                                    </TableRow>
                                                ))}
                                        </Fragment>
                                    ))
                                )}
                            </TableBody>
                            {report.customers.length > 0 && (
                                <TableFooter>
                                    <TableRow>
                                        <TableCell className="font-bold">{t("arAging.total")}</TableCell>
                                        {BUCKETS.map((b) => (
                                            <TableCell key={b} className="text-right font-bold">
                                                {money(report.totals[b])}
                                            </TableCell>
                                        ))}
                                        {hasUnapplied && <TableCell className="text-right font-bold">{money(report.totals.unapplied)}</TableCell>}
                                        <TableCell className="text-right font-bold">{money(report.grand_total)}</TableCell>
                                    </TableRow>
                                </TableFooter>
                            )}
                        </Table>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
