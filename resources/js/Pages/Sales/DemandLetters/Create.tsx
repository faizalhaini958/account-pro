import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Alert, AlertDescription, AlertTitle } from "@/Components/ui/alert"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Checkbox } from "@/Components/ui/checkbox"
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { formatCurrency, formatDate } from "@/lib/format"
import { AlertTriangle, ArrowLeft, Ban, FileWarning, Scale } from "lucide-react"

// G3-03: issue a Letter of Demand. The server re-checks everything on submit; once issued the letter
// gets a number and its PDF is stored unchanged.

type Locale = "ms" | "en"

interface CheckInvoice {
    id: number
    number: string
    date: string
    due_date: string
    total: number
    outstanding: number
    days_overdue: number
    eligible: boolean
    suggested: boolean
}

interface Props {
    customer: { id: number; name: string; email: string | null; in_dispute: boolean; address: string[] }
    check: { refusals: string[]; warnings: string[]; balance: number; invoices: CheckInvoice[] }
    defaults: {
        deadline_days: number
        min_deadline_days: number
        max_deadline_days: number
        min_days_overdue: number
        locale: Locale
        signatory_name: string
        has_signature: boolean
    }
}

export default function DemandLetterCreate({ customer, check, defaults }: Props) {
    const { t } = useTranslation()
    const eligible = check.invoices.filter((i) => i.eligible)

    const form = useForm({
        invoice_ids: check.invoices.filter((i) => i.suggested).map((i) => i.id),
        deadline_days: defaults.deadline_days,
        locale: defaults.locale,
        interest: false,
        interest_rate: "",
        interest_basis: "",
        signatory_name: defaults.signatory_name,
        signatory_title: "",
        use_signature: defaults.has_signature,
    })

    const selected = new Set(form.data.invoice_ids)
    const amount = eligible.filter((i) => selected.has(i.id)).reduce((sum, i) => sum + i.outstanding, 0)
    const blocked = check.refusals.length > 0
    const toggle = (id: number, on: boolean) =>
        form.setData("invoice_ids", on ? [...form.data.invoice_ids, id] : form.data.invoice_ids.filter((x) => x !== id))

    const submit = (e: React.FormEvent) => {
        e.preventDefault()
        if (!confirm(t("demand.confirmIssue", { amount: formatCurrency(amount) }))) return
        form.transform((d) => ({
            ...d,
            interest_rate: d.interest ? d.interest_rate : null,
            interest_basis: d.interest ? d.interest_basis : null,
        }))
        form.post(route("sales.demand-letters.store", customer.id))
    }

    return (
        <DashboardLayout header={t("demand.issueTitle")}>
            <Head title={`${t("demand.issueTitle")} · ${customer.name}`} />

            <form onSubmit={submit} className="mx-auto max-w-4xl space-y-6 p-6">
                <Button variant="ghost" asChild type="button">
                    <Link href={route("sales.customers.statement", customer.id)}>
                        <ArrowLeft className="mr-2 h-4 w-4" />
                        {t("demand.backToStatement")}
                    </Link>
                </Button>

                <Alert>
                    <Scale className="h-4 w-4" />
                    <AlertTitle>{t("demand.disclaimerTitle")}</AlertTitle>
                    <AlertDescription>{t("demand.disclaimer")}</AlertDescription>
                </Alert>

                {blocked && (
                    <Alert variant="destructive">
                        <Ban className="h-4 w-4" />
                        <AlertTitle>{t("demand.cannotIssue")}</AlertTitle>
                        <AlertDescription>
                            <ul className="list-disc pl-4">
                                {check.refusals.map((r) => (
                                    <li key={r}>{t(`demand.refusal.${r}`, { days: defaults.min_days_overdue })}</li>
                                ))}
                            </ul>
                        </AlertDescription>
                    </Alert>
                )}

                {check.warnings.length > 0 && (
                    <Alert>
                        <AlertTriangle className="h-4 w-4" />
                        <AlertTitle>{t("demand.warningTitle")}</AlertTitle>
                        <AlertDescription>
                            <ul className="list-disc pl-4">
                                {check.warnings.map((w) => (
                                    <li key={w}>{t(`demand.warning.${w}`)}</li>
                                ))}
                            </ul>
                        </AlertDescription>
                    </Alert>
                )}

                {(form.errors as Record<string, string>).customer && (
                    <p className="text-sm text-red-600">{t("demand.cannotIssue")}</p>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{customer.name}</CardTitle>
                        <CardDescription>
                            {customer.address.join(", ") || t("demand.noAddress")}
                            {customer.email ? ` · ${customer.email}` : ""}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-10" />
                                    <TableHead>{t("statement.document")}</TableHead>
                                    <TableHead>{t("statement.date")}</TableHead>
                                    <TableHead>{t("statement.dueDate")}</TableHead>
                                    <TableHead className="text-right">{t("statement.daysOverdue")}</TableHead>
                                    <TableHead className="text-right">{t("statement.outstanding")}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {check.invoices.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={6} className="text-center text-muted-foreground">
                                            {t("statement.noOpenItems")}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {check.invoices.map((i) => (
                                    <TableRow key={i.id} className={i.eligible ? "" : "text-muted-foreground"}>
                                        <TableCell>
                                            <Checkbox
                                                checked={selected.has(i.id)}
                                                disabled={!i.eligible || blocked}
                                                onCheckedChange={(on) => toggle(i.id, on === true)}
                                                aria-label={i.number}
                                            />
                                        </TableCell>
                                        <TableCell className="font-medium">{i.number}</TableCell>
                                        <TableCell>{formatDate(i.date)}</TableCell>
                                        <TableCell>{formatDate(i.due_date)}</TableCell>
                                        <TableCell className={`text-right ${i.days_overdue >= defaults.min_days_overdue ? "text-red-600" : ""}`}>
                                            {i.eligible ? i.days_overdue : t("demand.notDue")}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">{formatCurrency(i.outstanding)}</TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                            <TableFooter>
                                <TableRow>
                                    <TableCell colSpan={5} className="text-right font-semibold">
                                        {t("demand.amountDemanded")}
                                    </TableCell>
                                    <TableCell className="text-right font-semibold tabular-nums">{formatCurrency(amount)}</TableCell>
                                </TableRow>
                            </TableFooter>
                        </Table>
                        {form.errors.invoice_ids && <p className="mt-2 text-sm text-red-600">{form.errors.invoice_ids}</p>}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t("demand.letterDetails")}</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div>
                                <Label htmlFor="deadline_days">{t("demand.deadlineDays")}</Label>
                                <Input
                                    id="deadline_days"
                                    type="number"
                                    min={defaults.min_deadline_days}
                                    max={defaults.max_deadline_days}
                                    value={form.data.deadline_days}
                                    onChange={(e) => form.setData("deadline_days", Number(e.target.value))}
                                    className="w-32"
                                />
                                {form.errors.deadline_days && <p className="mt-1 text-sm text-red-600">{form.errors.deadline_days}</p>}
                            </div>
                            <div>
                                <Label>{t("demand.language")}</Label>
                                <div className="mt-1 flex gap-1">
                                    {(["ms", "en"] as Locale[]).map((l) => (
                                        <Button key={l} type="button" size="sm" variant={form.data.locale === l ? "secondary" : "ghost"} onClick={() => form.setData("locale", l)}>
                                            {l === "ms" ? "Bahasa Melayu" : "English"}
                                        </Button>
                                    ))}
                                </div>
                            </div>
                        </div>

                        <div className="space-y-3 rounded-lg border p-4">
                            <div className="flex items-center space-x-2">
                                <Checkbox id="interest" checked={form.data.interest} onCheckedChange={(c) => form.setData("interest", c === true)} />
                                <Label htmlFor="interest" className="cursor-pointer">
                                    {t("demand.addInterest")}
                                </Label>
                            </div>
                            <p className="text-xs text-muted-foreground">{t("demand.interestHint")}</p>
                            {form.data.interest && (
                                <div className="grid gap-3 sm:grid-cols-[8rem_1fr]">
                                    <div>
                                        <Label htmlFor="interest_rate">{t("demand.interestRate")}</Label>
                                        <Input id="interest_rate" type="number" step="0.01" min="0" value={form.data.interest_rate} onChange={(e) => form.setData("interest_rate", e.target.value)} required />
                                        {form.errors.interest_rate && <p className="mt-1 text-sm text-red-600">{form.errors.interest_rate}</p>}
                                    </div>
                                    <div>
                                        <Label htmlFor="interest_basis">{t("demand.interestBasis")}</Label>
                                        <Input
                                            id="interest_basis"
                                            value={form.data.interest_basis}
                                            placeholder={t("demand.interestBasisPlaceholder")}
                                            onChange={(e) => form.setData("interest_basis", e.target.value)}
                                            required
                                        />
                                        {form.errors.interest_basis && <p className="mt-1 text-sm text-red-600">{form.errors.interest_basis}</p>}
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div>
                                <Label htmlFor="signatory_name">{t("demand.signatoryName")}</Label>
                                <Input id="signatory_name" value={form.data.signatory_name} onChange={(e) => form.setData("signatory_name", e.target.value)} required />
                                {form.errors.signatory_name && <p className="mt-1 text-sm text-red-600">{form.errors.signatory_name}</p>}
                            </div>
                            <div>
                                <Label htmlFor="signatory_title">{t("demand.signatoryTitle")}</Label>
                                <Input id="signatory_title" value={form.data.signatory_title} placeholder={t("demand.signatoryTitlePlaceholder")} onChange={(e) => form.setData("signatory_title", e.target.value)} />
                            </div>
                        </div>
                        {defaults.has_signature && (
                            <div className="flex items-center space-x-2">
                                <Checkbox id="use_signature" checked={form.data.use_signature} onCheckedChange={(c) => form.setData("use_signature", c === true)} />
                                <Label htmlFor="use_signature" className="cursor-pointer">
                                    {t("demand.useSignature")}
                                </Label>
                            </div>
                        )}
                    </CardContent>
                </Card>

                <div className="flex items-center justify-between gap-4">
                    <p className="flex items-center gap-2 text-sm text-muted-foreground">
                        <FileWarning className="h-4 w-4 shrink-0" />
                        {t("demand.issueNote")}
                    </p>
                    <Button type="submit" disabled={blocked || form.processing || selected.size === 0}>
                        {form.processing ? t("demand.issuing") : t("demand.issue")}
                    </Button>
                </div>
            </form>
        </DashboardLayout>
    )
}
