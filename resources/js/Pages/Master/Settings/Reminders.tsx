import { useState } from "react"
import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, useForm } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Switch } from "@/Components/ui/switch"
import { Badge } from "@/Components/ui/badge"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { usePermissions } from "@/hooks/use-permissions"
import { useModules } from "@/hooks/use-modules"
import { ArrowLeft, Plus, X } from "lucide-react"

// G2-02: Settings → Reminders. Schedule of offsets from the due date, PDF attachment and the language
// customers get messages in (unless the customer has their own).

interface Props {
    settings: { enabled: boolean; schedule: number[]; attach_pdf: boolean; whatsapp_digest: boolean; document_locale: "ms" | "en" }
    defaultSchedule: number[]
    limits: { min: number; max: number; steps: number }
    channelCounts: Partial<Record<"email" | "whatsapp" | "both" | "none", number>>
    openTasks: number
    whatsappAvailable: boolean
}

function describeOffset(offset: number): string {
    if (offset < 0) return `${-offset} hari sebelum tarikh akhir (${-offset} days before due)`
    if (offset === 0) return "Pada tarikh akhir (On the due date)"
    return `${offset} hari selepas tarikh akhir (${offset} days overdue)`
}

export default function Reminders({ settings, defaultSchedule, limits, channelCounts, openTasks, whatsappAvailable }: Props) {
    const { can } = usePermissions()
    const { moduleEnabled } = useModules()
    const canEdit = can("settings.edit")
    const [newOffset, setNewOffset] = useState("")

    const form = useForm({
        enabled: settings.enabled,
        schedule: [...settings.schedule].sort((a, b) => a - b),
        attach_pdf: settings.attach_pdf,
        whatsapp_digest: settings.whatsapp_digest,
        document_locale: settings.document_locale,
    })

    const addOffset = () => {
        const n = Number.parseInt(newOffset, 10)
        if (Number.isNaN(n) || n < limits.min || n > limits.max || form.data.schedule.includes(n)) return
        form.setData("schedule", [...form.data.schedule, n].sort((a, b) => a - b))
        setNewOffset("")
    }

    const removeOffset = (offset: number) => {
        form.setData(
            "schedule",
            form.data.schedule.filter((o) => o !== offset),
        )
    }

    const submit = (e: React.FormEvent) => {
        e.preventDefault()
        form.put(route("master.settings.reminders.update"), { preserveScroll: true })
    }

    const scheduleErrors = Object.entries(form.errors)
        .filter(([k]) => k.startsWith("schedule"))
        .map(([, v]) => v)

    const counts = {
        email: channelCounts.email ?? 0,
        whatsapp: channelCounts.whatsapp ?? 0,
        both: channelCounts.both ?? 0,
        none: channelCounts.none ?? 0,
    }

    return (
        <DashboardLayout header="Peringatan bayaran (Payment reminders)">
            <Head title="Payment reminders" />

            <form onSubmit={submit} className="mx-auto max-w-3xl space-y-6 py-6">
                <Button variant="ghost" asChild>
                    <Link href={route("master.settings.index")}>
                        <ArrowLeft className="mr-2 h-4 w-4" />
                        Settings
                    </Link>
                </Button>

                <Card>
                    <CardHeader>
                        <CardTitle>Peringatan automatik (Automatic reminders)</CardTitle>
                        <CardDescription>
                            Setiap hari jam 10 pagi, pelanggan dengan invois belum dibayar menerima peringatan mengikut jadual di bawah. E-mel dihantar
                            terus. (Every day at 10 am, customers with unpaid invoices are reminded on the schedule below. Emails are sent directly.)
                            {moduleEnabled('whatsapp_reminders') && ' WhatsApp masuk ke senarai untuk anda hantar. (WhatsApp reminders wait in a list for you to send.)'}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="flex items-center justify-between rounded-lg border p-4">
                            <Label htmlFor="enabled">Hantar peringatan bayaran automatik (Send automatic payment reminders)</Label>
                            <Switch id="enabled" checked={form.data.enabled} disabled={!canEdit} onCheckedChange={(v) => form.setData("enabled", v)} />
                        </div>

                        <div className="grid gap-2 text-sm sm:grid-cols-4">
                            <div className="rounded-md border p-3">
                                <div className="text-muted-foreground">E-mel</div>
                                <div className="text-lg font-semibold">{counts.email + counts.both}</div>
                            </div>
                            <div className="rounded-md border p-3">
                                <div className="text-muted-foreground">WhatsApp</div>
                                <div className="text-lg font-semibold">{counts.whatsapp + counts.both}</div>
                            </div>
                            <div className="rounded-md border p-3">
                                <div className="text-muted-foreground">Tiada (None)</div>
                                <div className="text-lg font-semibold">{counts.none}</div>
                            </div>
                            {moduleEnabled('whatsapp_reminders') && (
                                <Link href={route("sales.reminders.index")} className="rounded-md border p-3 hover:bg-muted/50">
                                    <div className="text-muted-foreground">WhatsApp belum hantar (unsent)</div>
                                    <div className="text-lg font-semibold">{openTasks}</div>
                                </Link>
                            )}
                        </div>
                        {moduleEnabled('whatsapp_reminders') && !whatsappAvailable && (
                            <p className="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                                Peringatan WhatsApp untuk pelan berbayar. Pada pelan anda, pelanggan WhatsApp sahaja tidak menerima peringatan dan
                                "E-mel + WhatsApp" menerima e-mel sahaja. (WhatsApp reminders are on paid plans. On your plan, WhatsApp-only customers
                                get no reminders and "both" gets email only.)
                            </p>
                        )}
                        <p className="text-xs text-muted-foreground">
                            Pelanggan aktif mengikut saluran. Tukar saluran, nombor WhatsApp atau bahasa pada halaman pelanggan. "Tiada" = tiada e-mel
                            atau nombor, atau peringatan dimatikan. (Active customers by channel. Change channel, WhatsApp number or language on the
                            customer's page. "None" = no email or number, or reminders turned off.)
                        </p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Jadual (Schedule)</CardTitle>
                        <CardDescription>
                            Hari dikira dari tarikh akhir bayaran: −3 = tiga hari sebelum, 0 = pada hari itu, 7 = seminggu lewat. Satu peringatan
                            setiap langkah; jika terlepas beberapa hari, hanya yang terkini dihantar. (Days from the due date. One reminder per step;
                            after missed days only the latest is sent.)
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <ul className="space-y-2">
                            {form.data.schedule.map((offset) => (
                                <li key={offset} className="flex items-center justify-between rounded-md border px-3 py-2 text-sm">
                                    <span className="flex items-center gap-2">
                                        <Badge variant="outline" className="w-12 justify-center font-mono">
                                            {offset > 0 ? `+${offset}` : offset}
                                        </Badge>
                                        {describeOffset(offset)}
                                    </span>
                                    {canEdit && form.data.schedule.length > 1 && (
                                        <Button type="button" variant="ghost" size="sm" onClick={() => removeOffset(offset)} aria-label="Remove">
                                            <X className="h-4 w-4" />
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>

                        {canEdit && form.data.schedule.length < limits.steps && (
                            <div className="flex items-end gap-2">
                                <div>
                                    <Label htmlFor="new_offset">Tambah hari (Add day)</Label>
                                    <Input
                                        id="new_offset"
                                        type="number"
                                        min={limits.min}
                                        max={limits.max}
                                        className="w-32"
                                        placeholder="e.g. 45"
                                        value={newOffset}
                                        onChange={(e) => setNewOffset(e.target.value)}
                                        onKeyDown={(e) => {
                                            if (e.key === "Enter") {
                                                e.preventDefault()
                                                addOffset()
                                            }
                                        }}
                                    />
                                </div>
                                <Button type="button" variant="outline" onClick={addOffset}>
                                    <Plus className="mr-2 h-4 w-4" />
                                    Add
                                </Button>
                                <Button type="button" variant="ghost" onClick={() => form.setData("schedule", [...defaultSchedule])}>
                                    Guna jadual asal (Use default: {defaultSchedule.map((o) => (o > 0 ? `+${o}` : o)).join(", ")})
                                </Button>
                            </div>
                        )}
                        {scheduleErrors.map((e, i) => (
                            <p key={i} className="text-sm text-red-600">
                                {e}
                            </p>
                        ))}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Mesej (Messages)</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid gap-2 sm:max-w-xs">
                            <Label>Bahasa mesej kepada pelanggan (Language for customer messages)</Label>
                            <Select
                                value={form.data.document_locale}
                                disabled={!canEdit}
                                onValueChange={(v) => form.setData("document_locale", v as "ms" | "en")}
                            >
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="ms">Bahasa Melayu</SelectItem>
                                    <SelectItem value="en">English</SelectItem>
                                </SelectContent>
                            </Select>
                            <p className="text-xs text-muted-foreground">
                                Pelanggan boleh ada bahasa sendiri. (A customer can have their own language.)
                            </p>
                        </div>

                        <div className="flex items-center justify-between rounded-lg border p-4">
                            <Label htmlFor="attach_pdf">Lampirkan PDF invois pada e-mel peringatan (Attach the invoice PDF to reminder emails)</Label>
                            <Switch
                                id="attach_pdf"
                                checked={form.data.attach_pdf}
                                disabled={!canEdit}
                                onCheckedChange={(v) => form.setData("attach_pdf", v)}
                            />
                        </div>

                        {whatsappAvailable && (
                            <div className="flex items-center justify-between rounded-lg border p-4">
                                <Label htmlFor="whatsapp_digest">
                                    E-mel kepada pemilik apabila ada peringatan WhatsApp untuk dihantar (Email the owner when WhatsApp reminders are
                                    waiting)
                                </Label>
                                <Switch
                                    id="whatsapp_digest"
                                    checked={form.data.whatsapp_digest}
                                    disabled={!canEdit}
                                    onCheckedChange={(v) => form.setData("whatsapp_digest", v)}
                                />
                            </div>
                        )}

                        <Button type="button" variant="outline" asChild>
                            <Link href={route("master.settings.message-templates")}>Ubah susunan kata (Edit the wording)</Link>
                        </Button>
                    </CardContent>
                </Card>

                {canEdit && (
                    <div className="flex justify-end">
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? "Saving…" : "Save"}
                        </Button>
                    </div>
                )}
            </form>
        </DashboardLayout>
    )
}
