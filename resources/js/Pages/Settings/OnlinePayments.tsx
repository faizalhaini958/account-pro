import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Alert, AlertDescription, AlertTitle } from "@/Components/ui/alert"
import { Badge } from "@/Components/ui/badge"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Switch } from "@/Components/ui/switch"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { formatDate } from "@/lib/format"
import { CheckCircle2, CreditCard, PlugZap, ShieldCheck, Unplug } from "lucide-react"

// G4-01: the owner connects the company's own CHIP account (DG-1: money goes straight to the
// company). The API key is write-only: the page only ever sees its last 4 characters.

type Status = "active" | "disabled" | "error"

interface Props {
    connection: {
        brand_id: string
        api_key_last4: string
        is_sandbox: boolean
        status: Status
        payment_methods: string[]
        clearing_bank_account_id: number | null
        last_checked_at: string | null
        last_error: string | null
    } | null
    bankAccounts: { id: number; name: string; bank_name: string; is_chip_clearing: boolean }[]
}

const AUTO = "auto"

const statusClass: Record<Status, string> = {
    active: "bg-green-100 text-green-800 border-green-200",
    disabled: "bg-slate-100 text-slate-700 border-slate-200",
    error: "bg-red-100 text-red-800 border-red-200",
}

export default function OnlinePayments({ connection, bankAccounts }: Props) {
    const { t } = useTranslation()

    const form = useForm({
        brand_id: connection?.brand_id ?? "",
        api_key: "",
        is_sandbox: connection?.is_sandbox ?? false,
        clearing_bank_account_id: connection?.clearing_bank_account_id ? String(connection.clearing_bank_account_id) : AUTO,
    })

    const submit = (e: React.FormEvent) => {
        e.preventDefault()
        form.transform((d) => ({ ...d, clearing_bank_account_id: d.clearing_bank_account_id === AUTO ? null : Number(d.clearing_bank_account_id) }))
        form.post(route("master.settings.online-payments.store"), { preserveScroll: true, onSuccess: () => form.setData("api_key", "") })
    }

    return (
        <DashboardLayout header={t("onlinePayments.title")}>
            <Head title={t("onlinePayments.title")} />

            <div className="mx-auto max-w-3xl space-y-6 p-6">
                <Alert>
                    <ShieldCheck className="h-4 w-4" />
                    <AlertTitle>{t("onlinePayments.howTitle")}</AlertTitle>
                    <AlertDescription>{t("onlinePayments.how")}</AlertDescription>
                </Alert>

                {connection && (
                    <Card>
                        <CardHeader className="flex flex-row items-start justify-between space-y-0">
                            <div className="space-y-1">
                                <CardTitle className="flex items-center gap-2">
                                    <CreditCard className="h-5 w-5" />
                                    CHIP
                                    {connection.is_sandbox && <Badge variant="outline">{t("onlinePayments.sandbox")}</Badge>}
                                </CardTitle>
                                <CardDescription>
                                    Brand ID {connection.brand_id} · {t("onlinePayments.keyEnding", { last4: connection.api_key_last4 })}
                                </CardDescription>
                            </div>
                            <Badge variant="outline" className={statusClass[connection.status]}>
                                {t(`onlinePayments.status.${connection.status}`)}
                            </Badge>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            {connection.status === "error" && connection.last_error && (
                                <Alert variant="destructive">
                                    <AlertDescription>{connection.last_error}</AlertDescription>
                                </Alert>
                            )}
                            {connection.payment_methods.length > 0 && (
                                <div className="flex flex-wrap items-center gap-2 text-sm">
                                    <CheckCircle2 className="h-4 w-4 text-green-600" />
                                    {t("onlinePayments.methods")}
                                    {connection.payment_methods.map((m) => (
                                        <Badge key={m} variant="secondary">
                                            {t(`onlinePayments.method.${m}`, { defaultValue: m })}
                                        </Badge>
                                    ))}
                                </div>
                            )}
                            <div className="text-xs text-muted-foreground">
                                {connection.last_checked_at ? t("onlinePayments.lastChecked", { date: formatDate(connection.last_checked_at) }) : ""}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <Button variant="outline" onClick={() => router.post(route("master.settings.online-payments.test"), {}, { preserveScroll: true })}>
                                    <PlugZap className="mr-2 h-4 w-4" />
                                    {connection.status === "disabled" ? t("onlinePayments.reconnect") : t("onlinePayments.test")}
                                </Button>
                                {connection.status !== "disabled" && (
                                    <Button
                                        variant="ghost"
                                        onClick={() => {
                                            if (confirm(t("onlinePayments.confirmDisconnect"))) {
                                                router.delete(route("master.settings.online-payments.destroy"), { preserveScroll: true })
                                            }
                                        }}
                                    >
                                        <Unplug className="mr-2 h-4 w-4" />
                                        {t("onlinePayments.disconnect")}
                                    </Button>
                                )}
                            </div>
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{connection ? t("onlinePayments.updateTitle") : t("onlinePayments.connectTitle")}</CardTitle>
                        <CardDescription>{t("onlinePayments.connectDesc")}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="space-y-4">
                            <div>
                                <Label htmlFor="brand_id">Brand ID *</Label>
                                <Input id="brand_id" value={form.data.brand_id} onChange={(e) => form.setData("brand_id", e.target.value)} autoComplete="off" required />
                                {form.errors.brand_id && <p className="mt-1 text-sm text-red-600">{form.errors.brand_id}</p>}
                            </div>
                            <div>
                                <Label htmlFor="api_key">
                                    {t("onlinePayments.apiKey")} {connection ? "" : "*"}
                                </Label>
                                <Input
                                    id="api_key"
                                    type="password"
                                    value={form.data.api_key}
                                    onChange={(e) => form.setData("api_key", e.target.value)}
                                    placeholder={connection ? t("onlinePayments.keepKey", { last4: connection.api_key_last4 }) : ""}
                                    autoComplete="new-password"
                                    required={!connection}
                                />
                                {form.errors.api_key && <p className="mt-1 text-sm text-red-600">{form.errors.api_key}</p>}
                            </div>
                            <div className="flex items-center gap-2">
                                <Switch id="is_sandbox" checked={form.data.is_sandbox} onCheckedChange={(c) => form.setData("is_sandbox", c)} />
                                <Label htmlFor="is_sandbox" className="cursor-pointer">
                                    {t("onlinePayments.sandboxLabel")}
                                </Label>
                            </div>
                            <div>
                                <Label>{t("onlinePayments.clearing")}</Label>
                                <Select value={form.data.clearing_bank_account_id} onValueChange={(v) => form.setData("clearing_bank_account_id", v)}>
                                    <SelectTrigger className="mt-1">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {!bankAccounts.some((b) => b.is_chip_clearing) && <SelectItem value={AUTO}>{t("onlinePayments.clearingAuto")}</SelectItem>}
                                        {bankAccounts.map((b) => (
                                            <SelectItem key={b.id} value={String(b.id)}>
                                                {b.name} ({b.bank_name})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <p className="mt-1 text-xs text-muted-foreground">{t("onlinePayments.clearingHint")}</p>
                                {form.errors.clearing_bank_account_id && <p className="mt-1 text-sm text-red-600">{form.errors.clearing_bank_account_id}</p>}
                            </div>
                            <Button type="submit" disabled={form.processing}>
                                <PlugZap className="mr-2 h-4 w-4" />
                                {form.processing ? t("onlinePayments.testing") : t("onlinePayments.testAndSave")}
                            </Button>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
