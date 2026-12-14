import { useForm } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { usePermissions } from "@/hooks/use-permissions"

// G2-02: WhatsApp number, reminder channel and language for one customer. Its own form (and endpoint)
// so the main customer form, which the e-invoice branch rewrites, stays untouched.

type Channel = "email" | "whatsapp" | "both" | "none"

interface Props {
    customer: {
        id: number
        email?: string | null
        phone?: string | null
        mobile?: string | null
        reminder_channel?: Channel | null
        preferred_locale?: "ms" | "en" | null
    }
}

const AUTO = "auto"

const CHANNEL_LABELS: Record<Channel, string> = {
    email: "E-mel (Email)",
    whatsapp: "WhatsApp",
    both: "E-mel + WhatsApp (Both)",
    none: "Jangan ingatkan (Don't remind)",
}

export default function CustomerMessagingCard({ customer }: Props) {
    const { can } = usePermissions()
    const canEdit = can("sales.edit")

    const form = useForm({
        mobile: customer.mobile ?? "",
        reminder_channel: (customer.reminder_channel ?? AUTO) as Channel | typeof AUTO,
        preferred_locale: (customer.preferred_locale ?? AUTO) as "ms" | "en" | typeof AUTO,
    })

    // Mirrors ReminderPolicy::channelFor() for the "Automatic" label (the server also checks the number is readable).
    const autoChannel: Channel = customer.email ? "email" : form.data.mobile.trim() || customer.phone ? "whatsapp" : "none"

    const submit = (e: React.FormEvent) => {
        e.preventDefault()
        form.transform((data) => ({
            mobile: data.mobile,
            reminder_channel: data.reminder_channel === AUTO ? null : data.reminder_channel,
            preferred_locale: data.preferred_locale === AUTO ? null : data.preferred_locale,
        }))
        form.put(route("master.customers.messaging.update", customer.id), { preserveScroll: true, onSuccess: () => form.setDefaults() })
    }

    return (
        <Card className="mt-6">
            <form onSubmit={submit}>
                <CardHeader>
                    <CardTitle>WhatsApp &amp; peringatan (WhatsApp &amp; reminders)</CardTitle>
                    <CardDescription>
                        Bagaimana pelanggan ini menerima invois dan peringatan bayaran. (How this customer gets invoices and payment reminders.)
                    </CardDescription>
                </CardHeader>
                <CardContent className="space-y-4">
                    <div className="space-y-2">
                        <Label htmlFor="msg_mobile">Nombor WhatsApp / telefon bimbit (WhatsApp / mobile number)</Label>
                        <Input
                            id="msg_mobile"
                            type="tel"
                            inputMode="tel"
                            placeholder="012-345 6789"
                            value={form.data.mobile}
                            disabled={!canEdit}
                            onChange={(e) => form.setData("mobile", e.target.value)}
                        />
                        {form.errors.mobile && <p className="text-sm text-red-600">{form.errors.mobile}</p>}
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-2">
                            <Label>Peringatan bayaran (Payment reminders)</Label>
                            <Select
                                value={form.data.reminder_channel}
                                disabled={!canEdit}
                                onValueChange={(v) => form.setData("reminder_channel", v as Channel | typeof AUTO)}
                            >
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={AUTO}>Automatik (Automatic): {CHANNEL_LABELS[autoChannel]}</SelectItem>
                                    {(Object.keys(CHANNEL_LABELS) as Channel[]).map((c) => (
                                        <SelectItem key={c} value={c}>
                                            {CHANNEL_LABELS[c]}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {form.errors.reminder_channel && <p className="text-sm text-red-600">{form.errors.reminder_channel}</p>}
                        </div>

                        <div className="space-y-2">
                            <Label>Bahasa mesej (Message language)</Label>
                            <Select
                                value={form.data.preferred_locale}
                                disabled={!canEdit}
                                onValueChange={(v) => form.setData("preferred_locale", v as "ms" | "en" | typeof AUTO)}
                            >
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={AUTO}>Ikut syarikat (Company default)</SelectItem>
                                    <SelectItem value="ms">Bahasa Melayu</SelectItem>
                                    <SelectItem value="en">English</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    {canEdit && (
                        <div className="flex justify-end">
                            <Button type="submit" variant="outline" disabled={form.processing || !form.isDirty}>
                                {form.processing ? "Saving…" : "Save"}
                            </Button>
                        </div>
                    )}
                </CardContent>
            </form>
        </Card>
    )
}
