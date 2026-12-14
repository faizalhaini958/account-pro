import { useEffect, useMemo, useRef, useState } from "react"
import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router, useForm } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Badge } from "@/Components/ui/badge"
import { usePermissions } from "@/hooks/use-permissions"
import { ArrowLeft, Mail, MessageCircle, RotateCcw } from "lucide-react"

// G2-02: Settings → Message templates. One template per message × channel × language; saving replaces
// the default, "Use default" deletes the company's version. Unknown {placeholders} are refused.

type Channel = "email" | "whatsapp"
type Locale = "ms" | "en"
type Key = "invoice_share" | "invoice_paid" | "reminder_before_due" | "reminder_due" | "reminder_overdue"

interface Template {
    subject: string | null
    body: string
    custom: boolean
    default: { subject: string | null; body: string }
}

interface Props {
    templates: Record<Key, Record<Channel, Record<Locale, Template>>>
    placeholders: string[]
    maxBody: Record<Channel, number>
    maxSubject: number
    companyName: string
}

const KEY_LABELS: Record<Key, { title: string; hint: string }> = {
    invoice_share: { title: "Hantar invois (Send invoice)", hint: "Send menu on the invoice page" },
    invoice_paid: { title: "Invois dibayar (Paid invoice)", hint: "Send menu, invoice already paid" },
    reminder_before_due: { title: "Sebelum tarikh akhir (Before due)", hint: "Reminders on negative days, e.g. −3" },
    reminder_due: { title: "Pada tarikh akhir (On the due date)", hint: "Reminder on day 0" },
    reminder_overdue: { title: "Tertunggak (Overdue)", hint: "Reminders after the due date" },
}

const PLACEHOLDER_HINTS: Record<string, string> = {
    customer_name: "Ali Trading",
    invoice_number: "INV-20261213-0001",
    invoice_date: "13/12/2026",
    due_date: "12/01/2027",
    days_overdue: "7",
    amount_due: "RM 1,234.50",
    link: "https://…/d/…",
}

function render(text: string, values: Record<string, string>): string {
    return text.replace(/\{([^{}\s]*)\}/g, (match, name) => (name in values ? values[name] : match))
}

export default function MessageTemplates({ templates, placeholders, maxBody, maxSubject, companyName }: Props) {
    const { can } = usePermissions()
    const canEdit = can("settings.edit")
    const [key, setKey] = useState<Key>("reminder_overdue")
    const [channel, setChannel] = useState<Channel>("email")
    const [locale, setLocale] = useState<Locale>("ms")
    const bodyRef = useRef<HTMLTextAreaElement>(null)

    const current = templates[key][channel][locale]

    const form = useForm({
        key,
        channel,
        locale,
        subject: current.subject ?? "",
        body: current.body,
    })

    // Load the selected template (also after a save or reset reloads the props).
    useEffect(() => {
        form.setData({ key, channel, locale, subject: current.subject ?? "", body: current.body })
        form.clearErrors()
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key, channel, locale, current.subject, current.body])

    const dirty = form.data.body !== current.body || (channel === "email" && form.data.subject !== (current.subject ?? ""))

    const sample = useMemo(() => ({ ...PLACEHOLDER_HINTS, company_name: companyName }), [companyName])

    const insert = (name: string) => {
        const token = `{${name}}`
        const el = bodyRef.current
        if (!el) {
            form.setData("body", form.data.body + token)
            return
        }
        const start = el.selectionStart ?? form.data.body.length
        const end = el.selectionEnd ?? start
        form.setData("body", form.data.body.slice(0, start) + token + form.data.body.slice(end))
        requestAnimationFrame(() => {
            el.focus()
            el.setSelectionRange(start + token.length, start + token.length)
        })
    }

    const save = (e: React.FormEvent) => {
        e.preventDefault()
        form.put(route("master.settings.message-templates.update"), { preserveScroll: true, preserveState: true })
    }

    const reset = () => {
        if (!confirm("Guna susunan kata asal? (Go back to the default wording?)")) return
        router.delete(route("master.settings.message-templates.destroy"), {
            data: { key, channel, locale },
            preserveScroll: true,
            preserveState: true,
        })
    }

    return (
        <DashboardLayout header="Templat mesej (Message templates)">
            <Head title="Message templates" />

            <div className="mx-auto max-w-6xl space-y-6 py-6">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Button variant="ghost" asChild>
                        <Link href={route("master.settings.reminders")}>
                            <ArrowLeft className="mr-2 h-4 w-4" />
                            Reminders
                        </Link>
                    </Button>
                </div>

                <div className="grid gap-6 md:grid-cols-[16rem_1fr]">
                    <nav className="space-y-1">
                        {(Object.keys(KEY_LABELS) as Key[]).map((k) => {
                            const anyCustom = Object.values(templates[k]).some((byLocale) => Object.values(byLocale).some((t) => t.custom))
                            return (
                                <button
                                    key={k}
                                    type="button"
                                    onClick={() => setKey(k)}
                                    className={`w-full rounded-md border px-3 py-2 text-left text-sm ${k === key ? "border-primary bg-muted" : "hover:bg-muted/50"}`}
                                >
                                    <div className="flex items-center justify-between gap-2 font-medium">
                                        {KEY_LABELS[k].title}
                                        {anyCustom && <Badge variant="secondary">Custom</Badge>}
                                    </div>
                                    <div className="text-xs text-muted-foreground">{KEY_LABELS[k].hint}</div>
                                </button>
                            )
                        })}
                    </nav>

                    <div className="space-y-6">
                        <div className="flex flex-wrap gap-4">
                            <div className="flex gap-1">
                                <Button type="button" size="sm" variant={channel === "email" ? "secondary" : "ghost"} onClick={() => setChannel("email")}>
                                    <Mail className="mr-2 h-4 w-4" />
                                    E-mel
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={channel === "whatsapp" ? "secondary" : "ghost"}
                                    onClick={() => setChannel("whatsapp")}
                                >
                                    <MessageCircle className="mr-2 h-4 w-4" />
                                    WhatsApp
                                </Button>
                            </div>
                            <div className="flex gap-1">
                                {(["ms", "en"] as Locale[]).map((l) => (
                                    <Button key={l} type="button" size="sm" variant={locale === l ? "secondary" : "ghost"} onClick={() => setLocale(l)}>
                                        {l === "ms" ? "Bahasa Melayu" : "English"}
                                        {templates[key][channel][l].custom && <span className="ml-1 text-xs text-muted-foreground">•</span>}
                                    </Button>
                                ))}
                            </div>
                        </div>

                        <div className="grid gap-6 lg:grid-cols-2">
                            <Card>
                                <form onSubmit={save}>
                                    <CardHeader>
                                        <CardTitle className="flex items-center gap-2 text-base">
                                            {KEY_LABELS[key].title}
                                            <Badge variant={current.custom ? "secondary" : "outline"}>{current.custom ? "Custom" : "Default"}</Badge>
                                        </CardTitle>
                                        <CardDescription>
                                            Klik pemegang tempat untuk memasukkannya. (Click a placeholder to insert it.)
                                        </CardDescription>
                                    </CardHeader>
                                    <CardContent className="space-y-4">
                                        <div className="flex flex-wrap gap-1">
                                            {placeholders.map((p) => (
                                                <Button
                                                    key={p}
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7 font-mono text-xs"
                                                    disabled={!canEdit}
                                                    onClick={() => insert(p)}
                                                >
                                                    {`{${p}}`}
                                                </Button>
                                            ))}
                                        </div>

                                        {channel === "email" && (
                                            <div>
                                                <Label htmlFor="tpl_subject">Subject</Label>
                                                <Input
                                                    id="tpl_subject"
                                                    maxLength={maxSubject}
                                                    value={form.data.subject}
                                                    disabled={!canEdit}
                                                    onChange={(e) => form.setData("subject", e.target.value)}
                                                />
                                                {form.errors.subject && <p className="mt-1 text-sm text-red-600">{form.errors.subject}</p>}
                                            </div>
                                        )}

                                        <div>
                                            <Label htmlFor="tpl_body">Message</Label>
                                            <Textarea
                                                id="tpl_body"
                                                ref={bodyRef}
                                                rows={12}
                                                maxLength={maxBody[channel]}
                                                value={form.data.body}
                                                disabled={!canEdit}
                                                onChange={(e) => form.setData("body", e.target.value)}
                                            />
                                            <div className="mt-1 flex justify-between gap-4 text-xs text-muted-foreground">
                                                <span>
                                                    {channel === "whatsapp"
                                                        ? "Tanpa {link}, pautan ditambah di hujung. (Without {link}, the link is added at the end.)"
                                                        : "E-mel sentiasa ada butang “Lihat Invois”. (Emails always have a “View invoice” button.)"}
                                                </span>
                                                <span className="shrink-0">
                                                    {form.data.body.length}/{maxBody[channel]}
                                                </span>
                                            </div>
                                            {form.errors.body && <p className="mt-1 text-sm text-red-600">{form.errors.body}</p>}
                                        </div>

                                        {canEdit && (
                                            <div className="flex flex-wrap justify-between gap-2">
                                                <Button type="button" variant="ghost" disabled={!current.custom || form.processing} onClick={reset}>
                                                    <RotateCcw className="mr-2 h-4 w-4" />
                                                    Guna asal (Use default)
                                                </Button>
                                                <Button type="submit" disabled={!dirty || form.processing}>
                                                    {form.processing ? "Saving…" : "Save"}
                                                </Button>
                                            </div>
                                        )}
                                    </CardContent>
                                </form>
                            </Card>

                            <Card>
                                <CardHeader>
                                    <CardTitle className="text-base">Pratonton (Preview)</CardTitle>
                                    <CardDescription>Dengan contoh data. (With sample data.)</CardDescription>
                                </CardHeader>
                                <CardContent className="space-y-3 text-sm">
                                    {channel === "email" && (
                                        <div>
                                            <div className="text-xs text-muted-foreground">Subject</div>
                                            <div className="font-medium">{render(form.data.subject, sample)}</div>
                                        </div>
                                    )}
                                    <div
                                        className={`whitespace-pre-wrap break-words rounded-lg p-3 ${channel === "whatsapp" ? "bg-green-50 dark:bg-green-950" : "border"}`}
                                    >
                                        {render(form.data.body, sample)}
                                    </div>
                                </CardContent>
                            </Card>
                        </div>
                    </div>
                </div>
            </div>
        </DashboardLayout>
    )
}
