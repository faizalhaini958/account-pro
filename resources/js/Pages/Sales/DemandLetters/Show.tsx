import { useState } from "react"
import axios from "axios"
import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Alert, AlertDescription } from "@/Components/ui/alert"
import { Badge } from "@/Components/ui/badge"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "@/Components/ui/dropdown-menu"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog"
import { useToast } from "@/hooks/use-toast"
import { usePermissions } from "@/hooks/use-permissions"
import { formatCurrency, formatDate } from "@/lib/format"
import { ArrowLeft, ChevronDown, FileText, History, Link2, Mail, Printer, Scale, Send, Undo2 } from "lucide-react"

// G3-03: an issued Letter of Demand. The PDF is the stored letter; only the status changes
// (settled automatically when its invoices are paid, or withdrawn).

export type DemandStatus = "issued" | "settled" | "withdrawn"

export const demandStatusClass: Record<DemandStatus, string> = {
    issued: "bg-amber-100 text-amber-800 border-amber-200",
    settled: "bg-green-100 text-green-800 border-green-200",
    withdrawn: "bg-slate-100 text-slate-700 border-slate-200",
}

interface Delivery {
    id: number
    channel: string
    recipient: string | null
    status: string
    sent_by: string | null
    created_at: string | null
    sent_at: string | null
    error: string | null
    link_views: number
    link_first_viewed_at: string | null
}

interface Props {
    letter: {
        id: number
        number: string
        customer: { id: number; name: string | null; email: string | null }
        issued_on: string
        deadline_on: string
        amount: number
        invoices: { id: number; number: string; date: string; due_date: string; outstanding: number; days_overdue: number }[]
        locale: "ms" | "en"
        status: DemandStatus
        issued_by: string | null
        settled_at: string | null
        withdrawn_at: string | null
        withdraw_reason: string | null
        interest: { rate: string; basis: string } | null
    }
    emailDefaults: { subject: string; body: string }
    deliveries: Delivery[]
}

export default function DemandLetterShow({ letter, emailDefaults, deliveries }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const { toast } = useToast()
    const [emailOpen, setEmailOpen] = useState(false)
    const [withdrawOpen, setWithdrawOpen] = useState(false)
    const canAct = can("sales.approve") && letter.status !== "withdrawn"

    const emailForm = useForm({ to: letter.customer.email ?? "", cc: "", subject: emailDefaults.subject, body: emailDefaults.body })
    const withdrawForm = useForm({ reason: "" })

    const copyLink = async () => {
        try {
            const { data } = await axios.post(route("sales.demand-letters.link", letter.id))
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

    const printForPost = async () => {
        // Open the tab during the click so pop-up blockers allow it, then point it at the PDF.
        const win = window.open("", "_blank")
        try {
            const { data } = await axios.post(route("sales.demand-letters.printed", letter.id))
            if (win) win.location.href = data.pdf_url
            else window.location.href = data.pdf_url
            router.reload({ only: ["deliveries"] })
        } catch (e: any) {
            win?.close()
            toast({ title: "Error", description: e?.response?.data?.message ?? "Could not open the letter.", variant: "destructive" })
        }
    }

    return (
        <DashboardLayout header={`${t("demand.title")} ${letter.number}`}>
            <Head title={`${t("demand.title")} ${letter.number}`} />

            <div className="mx-auto max-w-4xl space-y-6 p-6">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Button variant="ghost" asChild>
                        <Link href={route("sales.demand-letters.index")}>
                            <ArrowLeft className="mr-2 h-4 w-4" />
                            {t("demand.backToList")}
                        </Link>
                    </Button>
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" asChild>
                            <a href={route("sales.demand-letters.pdf", letter.id)} target="_blank">
                                <FileText className="mr-2 h-4 w-4" />
                                {t("demand.viewPdf")}
                            </a>
                        </Button>
                        {canAct && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button>
                                        <Send className="mr-2 h-4 w-4" />
                                        {t("statement.send")}
                                        <ChevronDown className="ml-2 h-4 w-4" />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem onSelect={() => setEmailOpen(true)}>
                                        <Mail className="mr-2 h-4 w-4" />
                                        {t("statement.email")}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={copyLink}>
                                        <Link2 className="mr-2 h-4 w-4" />
                                        {t("statement.copyLink")}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={printForPost}>
                                        <Printer className="mr-2 h-4 w-4" />
                                        {t("demand.printForPost")}
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </div>
                </div>

                <Card>
                    <CardHeader className="flex flex-row items-start justify-between gap-4 space-y-0">
                        <div className="space-y-1">
                            <CardTitle className="flex items-center gap-2">
                                <Scale className="h-5 w-5" />
                                {letter.number}
                            </CardTitle>
                            <CardDescription>
                                <Link href={route("sales.customers.statement", letter.customer.id)} className="hover:underline">
                                    {letter.customer.name}
                                </Link>
                                {" · "}
                                {letter.locale === "ms" ? "Bahasa Melayu" : "English"}
                                {letter.issued_by ? ` · ${t("demand.issuedBy", { name: letter.issued_by })}` : ""}
                            </CardDescription>
                        </div>
                        <Badge variant="outline" className={demandStatusClass[letter.status]}>
                            {t(`demand.status.${letter.status}`)}
                        </Badge>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid gap-4 sm:grid-cols-3">
                            <Fact label={t("demand.issuedOn")} value={formatDate(letter.issued_on)} />
                            <Fact label={t("demand.deadline")} value={formatDate(letter.deadline_on)} />
                            <Fact label={t("demand.amountDemanded")} value={formatCurrency(letter.amount)} strong />
                        </div>

                        {letter.status === "settled" && letter.settled_at && (
                            <Alert>
                                <AlertDescription>{t("demand.settledOn", { date: formatDate(letter.settled_at) })}</AlertDescription>
                            </Alert>
                        )}
                        {letter.status === "withdrawn" && (
                            <Alert>
                                <AlertDescription>
                                    {t("demand.withdrawnOn", { date: formatDate(letter.withdrawn_at) })}
                                    {letter.withdraw_reason ? ` — ${letter.withdraw_reason}` : ""}
                                </AlertDescription>
                            </Alert>
                        )}
                        {letter.interest && (
                            <p className="text-sm text-muted-foreground">
                                {t("demand.interestOnLetter", { rate: letter.interest.rate, basis: letter.interest.basis })}
                            </p>
                        )}

                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t("statement.document")}</TableHead>
                                    <TableHead>{t("statement.date")}</TableHead>
                                    <TableHead>{t("statement.dueDate")}</TableHead>
                                    <TableHead className="text-right">{t("demand.daysOverdueAtIssue")}</TableHead>
                                    <TableHead className="text-right">{t("statement.outstanding")}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {letter.invoices.map((i) => (
                                    <TableRow key={i.id}>
                                        <TableCell>
                                            <Link href={route("sales.invoices.show", i.id)} className="font-medium hover:underline">
                                                {i.number}
                                            </Link>
                                        </TableCell>
                                        <TableCell>{formatDate(i.date)}</TableCell>
                                        <TableCell>{formatDate(i.due_date)}</TableCell>
                                        <TableCell className="text-right">{i.days_overdue}</TableCell>
                                        <TableCell className="text-right tabular-nums">{formatCurrency(i.outstanding)}</TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                            <TableFooter>
                                <TableRow>
                                    <TableCell colSpan={4} className="text-right font-semibold">
                                        {t("statement.total")}
                                    </TableCell>
                                    <TableCell className="text-right font-semibold tabular-nums">{formatCurrency(letter.amount)}</TableCell>
                                </TableRow>
                            </TableFooter>
                        </Table>

                        {can("sales.approve") && letter.status === "issued" && (
                            <div className="flex justify-end">
                                <Button variant="outline" size="sm" onClick={() => setWithdrawOpen(true)}>
                                    <Undo2 className="mr-2 h-4 w-4" />
                                    {t("demand.withdraw")}
                                </Button>
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2">
                            <History className="h-5 w-5" />
                            {t("demand.sentLog")}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {deliveries.length === 0 ? (
                            <p className="text-sm text-muted-foreground">{t("demand.notSentYet")}</p>
                        ) : (
                            <ul className="space-y-3 text-sm">
                                {deliveries.map((d) => (
                                    <li key={d.id} className="flex gap-2">
                                        {d.channel === "email" ? (
                                            <Mail className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                                        ) : d.channel === "print" ? (
                                            <Printer className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                                        ) : (
                                            <Link2 className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                                        )}
                                        <div className="space-y-0.5">
                                            <div className="font-medium">
                                                {d.channel === "email"
                                                    ? t("demand.log.email", { to: d.recipient })
                                                    : d.channel === "print"
                                                      ? t("demand.log.print")
                                                      : t("demand.log.link")}
                                                {d.channel === "email" && (
                                                    <span className="ml-2 text-xs text-muted-foreground">{t(`statements.statusLabel.${d.status}`, { defaultValue: d.status })}</span>
                                                )}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {formatDate(d.sent_at ?? d.created_at)}
                                                {d.sent_by ? ` · ${d.sent_by}` : ""}
                                                {d.channel !== "print" && (d.link_views > 0 ? ` · ${t("statements.opened", { count: d.link_views })}` : "")}
                                            </div>
                                            {d.error && <div className="text-xs text-red-600">{d.error}</div>}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>

                <p className="text-center text-xs text-muted-foreground">{t("demand.disclaimer")}</p>
            </div>

            <Dialog open={emailOpen} onOpenChange={setEmailOpen}>
                <DialogContent className="sm:max-w-xl">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault()
                            emailForm.post(route("sales.demand-letters.send.email", letter.id), { preserveScroll: true, onSuccess: () => setEmailOpen(false) })
                        }}
                        className="space-y-4"
                    >
                        <DialogHeader>
                            <DialogTitle>{t("demand.emailTitle")}</DialogTitle>
                            <DialogDescription>{t("demand.emailDesc")}</DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <Label htmlFor="lod_to">{t("statement.emailTo")} *</Label>
                                <Input id="lod_to" type="email" value={emailForm.data.to} onChange={(e) => emailForm.setData("to", e.target.value)} required />
                                {emailForm.errors.to && <p className="mt-1 text-sm text-red-600">{emailForm.errors.to}</p>}
                            </div>
                            <div>
                                <Label htmlFor="lod_cc">CC</Label>
                                <Input id="lod_cc" type="email" value={emailForm.data.cc} onChange={(e) => emailForm.setData("cc", e.target.value)} />
                            </div>
                        </div>
                        <div>
                            <Label htmlFor="lod_subject">{t("statement.emailSubject")} *</Label>
                            <Input id="lod_subject" value={emailForm.data.subject} onChange={(e) => emailForm.setData("subject", e.target.value)} required />
                        </div>
                        <div>
                            <Label htmlFor="lod_body">{t("statement.emailMessage")} *</Label>
                            <Textarea id="lod_body" rows={8} value={emailForm.data.body} onChange={(e) => emailForm.setData("body", e.target.value)} required />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setEmailOpen(false)}>
                                {t("statement.cancel")}
                            </Button>
                            <Button type="submit" disabled={emailForm.processing}>
                                <Send className="mr-2 h-4 w-4" />
                                {emailForm.processing ? t("statement.sending") : t("statement.sendEmail")}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={withdrawOpen} onOpenChange={setWithdrawOpen}>
                <DialogContent>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault()
                            withdrawForm.post(route("sales.demand-letters.withdraw", letter.id), { preserveScroll: true, onSuccess: () => setWithdrawOpen(false) })
                        }}
                        className="space-y-4"
                    >
                        <DialogHeader>
                            <DialogTitle>{t("demand.withdrawTitle")}</DialogTitle>
                            <DialogDescription>{t("demand.withdrawDesc")}</DialogDescription>
                        </DialogHeader>
                        <div>
                            <Label htmlFor="reason">{t("demand.reason")} *</Label>
                            <Textarea id="reason" rows={3} value={withdrawForm.data.reason} onChange={(e) => withdrawForm.setData("reason", e.target.value)} required />
                            {withdrawForm.errors.reason && <p className="mt-1 text-sm text-red-600">{withdrawForm.errors.reason}</p>}
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setWithdrawOpen(false)}>
                                {t("statement.cancel")}
                            </Button>
                            <Button type="submit" variant="destructive" disabled={withdrawForm.processing}>
                                {t("demand.withdraw")}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </DashboardLayout>
    )
}

function Fact({ label, value, strong = false }: { label: string; value: string; strong?: boolean }) {
    return (
        <div className="rounded-lg border p-3">
            <div className="text-xs text-muted-foreground">{label}</div>
            <div className={strong ? "text-xl font-bold tabular-nums" : "font-semibold"}>{value}</div>
        </div>
    )
}
