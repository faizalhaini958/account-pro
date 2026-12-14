import { useMemo, useState } from "react"
import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Checkbox } from "@/Components/ui/checkbox"
import { Switch } from "@/Components/ui/switch"
import { Badge } from "@/Components/ui/badge"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { usePermissions } from "@/hooks/use-permissions"
import { formatCurrency, formatDate } from "@/lib/format"
import { Send } from "lucide-react"

// G3-02: send a month's statements to every customer with a balance (preview, untick, send), and the
// optional "send on the 1st of each month" setting.

type Locale = "ms" | "en"

interface Candidate {
    id: number
    name: string
    email: string | null
    balance: number
}

interface RecentDelivery {
    id: number
    channel: string
    recipient: string | null
    status: string
    sent_by: string | null
    created_at: string | null
    period_from: string | null
    period_to: string | null
    closing_balance: number | null
    link_views: number
}

interface Props {
    month: string
    period: { from: string; to: string }
    candidates: Candidate[]
    settings: { monthly_auto: boolean; locale: Locale }
    canEditSettings: boolean
    recent: RecentDelivery[]
}

const statusClass: Record<string, string> = {
    queued: "bg-slate-100 text-slate-700 border-slate-200",
    sent: "bg-green-100 text-green-800 border-green-200",
    failed: "bg-red-100 text-red-800 border-red-200",
}

export default function StatementsIndex({ month, period, candidates, settings, canEditSettings, recent }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [monthInput, setMonthInput] = useState(month)
    const sendable = useMemo(() => candidates.filter((c) => c.email), [candidates])

    const form = useForm({
        month,
        customer_ids: sendable.map((c) => c.id),
        locale: settings.locale,
        attach_pdf: true,
    })

    const settingsForm = useForm({ monthly_auto: settings.monthly_auto, locale: settings.locale })

    const selected = new Set(form.data.customer_ids)
    const toggle = (id: number, on: boolean) =>
        form.setData("customer_ids", on ? [...form.data.customer_ids, id] : form.data.customer_ids.filter((x) => x !== id))
    const total = sendable.filter((c) => selected.has(c.id)).reduce((sum, c) => sum + c.balance, 0)

    const send = () => {
        if (!confirm(t("statements.confirmSend", { count: selected.size, month: monthLabel(month) }))) return
        form.post(route("sales.statements.send"), { preserveScroll: true })
    }

    return (
        <DashboardLayout header={t("statements.title")}>
            <Head title={t("statements.title")} />

            <div className="space-y-6 p-6">
                <Card>
                    <CardHeader>
                        <CardTitle>{t("statements.sendForMonth", { month: monthLabel(month) })}</CardTitle>
                        <CardDescription>
                            {t("statements.desc", { from: formatDate(period.from), to: formatDate(period.to) })}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="flex flex-wrap items-end gap-4">
                        <div className="space-y-2">
                            <Label htmlFor="month">{t("statements.month")}</Label>
                            <Input id="month" type="month" value={monthInput} onChange={(e) => setMonthInput(e.target.value)} className="w-44" />
                        </div>
                        <Button variant="outline" onClick={() => router.get(route("sales.statements.index"), { month: monthInput })}>
                            {t("statements.preview")}
                        </Button>
                        <div className="flex gap-1">
                            {(["ms", "en"] as Locale[]).map((l) => (
                                <Button key={l} type="button" size="sm" variant={form.data.locale === l ? "secondary" : "ghost"} onClick={() => form.setData("locale", l)}>
                                    {l === "ms" ? "Bahasa Melayu" : "English"}
                                </Button>
                            ))}
                        </div>
                        <div className="flex items-center space-x-2">
                            <Checkbox id="bulk_pdf" checked={form.data.attach_pdf} onCheckedChange={(c) => form.setData("attach_pdf", c === true)} />
                            <Label htmlFor="bulk_pdf" className="cursor-pointer">
                                {t("statement.attachPdf")}
                            </Label>
                        </div>
                        {can("sales.create") && (
                            <Button className="ml-auto" onClick={send} disabled={form.processing || selected.size === 0}>
                                <Send className="mr-2 h-4 w-4" />
                                {t("statements.sendCount", { count: selected.size })}
                            </Button>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardContent className="pt-6">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-10">
                                        <Checkbox
                                            checked={sendable.length > 0 && selected.size === sendable.length}
                                            onCheckedChange={(c) => form.setData("customer_ids", c === true ? sendable.map((x) => x.id) : [])}
                                            aria-label={t("statements.selectAll")}
                                        />
                                    </TableHead>
                                    <TableHead>{t("statements.customer")}</TableHead>
                                    <TableHead>{t("statements.email")}</TableHead>
                                    <TableHead className="text-right">{t("statements.balanceAt", { date: formatDate(period.to) })}</TableHead>
                                    <TableHead />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {candidates.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={5} className="text-center text-muted-foreground">
                                            {t("statements.none")}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {candidates.map((c) => (
                                    <TableRow key={c.id} className={c.email ? "" : "text-muted-foreground"}>
                                        <TableCell>
                                            <Checkbox
                                                checked={selected.has(c.id)}
                                                disabled={!c.email}
                                                onCheckedChange={(on) => toggle(c.id, on === true)}
                                                aria-label={c.name}
                                            />
                                        </TableCell>
                                        <TableCell className="font-medium">{c.name}</TableCell>
                                        <TableCell>{c.email ?? <span className="italic">{t("statements.noEmail")}</span>}</TableCell>
                                        <TableCell className="text-right tabular-nums">{formatCurrency(c.balance)}</TableCell>
                                        <TableCell className="text-right">
                                            <Link
                                                href={route("sales.customers.statement", { customer: c.id, from: period.from, to: period.to })}
                                                className="text-sm hover:underline"
                                            >
                                                {t("statements.view")}
                                            </Link>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                        {candidates.length > 0 && (
                            <div className="mt-3 text-right text-sm text-muted-foreground">
                                {t("statements.selectedTotal", { count: selected.size, amount: formatCurrency(total) })}
                            </div>
                        )}
                    </CardContent>
                </Card>

                {canEditSettings && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t("statements.autoTitle")}</CardTitle>
                            <CardDescription>{t("statements.autoDesc")}</CardDescription>
                        </CardHeader>
                        <CardContent className="flex flex-wrap items-center gap-4">
                            <div className="flex items-center gap-2">
                                <Switch
                                    id="monthly_auto"
                                    checked={settingsForm.data.monthly_auto}
                                    onCheckedChange={(c) => settingsForm.setData("monthly_auto", c)}
                                />
                                <Label htmlFor="monthly_auto" className="cursor-pointer">
                                    {t("statements.autoLabel")}
                                </Label>
                            </div>
                            <div className="flex gap-1">
                                {(["ms", "en"] as Locale[]).map((l) => (
                                    <Button
                                        key={l}
                                        type="button"
                                        size="sm"
                                        variant={settingsForm.data.locale === l ? "secondary" : "ghost"}
                                        onClick={() => settingsForm.setData("locale", l)}
                                    >
                                        {l === "ms" ? "Bahasa Melayu" : "English"}
                                    </Button>
                                ))}
                            </div>
                            <Button
                                variant="outline"
                                disabled={settingsForm.processing || !settingsForm.isDirty}
                                onClick={() => settingsForm.post(route("sales.statements.settings"), { preserveScroll: true })}
                            >
                                {t("statements.save")}
                            </Button>
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{t("statements.recent")}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {recent.length === 0 ? (
                            <p className="text-sm text-muted-foreground">{t("statements.noneSent")}</p>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t("statements.sentAt")}</TableHead>
                                        <TableHead>{t("statements.recipient")}</TableHead>
                                        <TableHead>{t("statements.period")}</TableHead>
                                        <TableHead className="text-right">{t("statement.closing")}</TableHead>
                                        <TableHead>{t("statements.status")}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {recent.map((d) => (
                                        <TableRow key={d.id}>
                                            <TableCell>
                                                {formatDate(d.created_at)}
                                                <div className="text-xs text-muted-foreground">{d.sent_by ?? t("statements.automatic")}</div>
                                            </TableCell>
                                            <TableCell>{d.channel === "email" ? d.recipient : t("statements.linkCreated")}</TableCell>
                                            <TableCell>
                                                {formatDate(d.period_from)} – {formatDate(d.period_to)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">{d.closing_balance !== null ? formatCurrency(d.closing_balance) : "-"}</TableCell>
                                            <TableCell>
                                                <Badge variant="outline" className={statusClass[d.status] ?? ""}>
                                                    {t(`statements.statusLabel.${d.status}`, { defaultValue: d.status })}
                                                </Badge>
                                                {d.link_views > 0 && (
                                                    <span className="ml-2 text-xs text-muted-foreground">{t("statements.opened", { count: d.link_views })}</span>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}

function monthLabel(month: string): string {
    const [y, m] = month.split("-").map(Number)
    return new Intl.DateTimeFormat("en-MY", { month: "long", year: "numeric" }).format(new Date(y, m - 1, 1))
}
