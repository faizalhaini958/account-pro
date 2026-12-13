import { useEffect, useState } from "react"
import axios from "axios"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Checkbox } from "@/Components/ui/checkbox"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog"
import { useToast } from "@/hooks/use-toast"
import { MessageCircle } from "lucide-react"

// G2-01: "Send via WhatsApp". The server makes a fresh customer link, logs the delivery and returns a
// wa.me URL. The tab is opened synchronously in the click (pop-up blockers allow that) and pointed at
// the URL once it arrives; if the browser blocked it anyway, the dialog shows an "Open WhatsApp" link.

type Locale = "ms" | "en"

interface Draft {
    customer_name: string | null
    phone: string | null
    number: string | null
    has_mobile: boolean
    can_save_phone: boolean
    messages: Record<Locale, string>
    locale: Locale
    max_length: number
    can_send: boolean
}

interface Props {
    invoiceId: number
    open: boolean
    onOpenChange: (open: boolean) => void
    onSent?: () => void
}

export default function WhatsAppSendDialog({ invoiceId, open, onOpenChange, onSent }: Props) {
    const { toast } = useToast()
    const [draft, setDraft] = useState<Draft | null>(null)
    const [loadError, setLoadError] = useState<string | null>(null)
    const [locale, setLocale] = useState<Locale>("ms")
    const [phone, setPhone] = useState("")
    const [savePhone, setSavePhone] = useState(false)
    const [message, setMessage] = useState("")
    const [errors, setErrors] = useState<Record<string, string>>({})
    const [processing, setProcessing] = useState(false)
    const [blockedUrl, setBlockedUrl] = useState<string | null>(null)

    useEffect(() => {
        if (!open) return
        setDraft(null)
        setLoadError(null)
        setErrors({})
        setBlockedUrl(null)
        setSavePhone(false)
        setLocale("ms")

        axios
            .get<Draft>(route("sales.invoices.send.whatsapp.draft", invoiceId))
            .then(({ data }) => {
                setDraft(data)
                setPhone(data.phone ?? "")
                setLocale(data.locale)
                setMessage(data.messages[data.locale])
            })
            .catch((e) => setLoadError(e?.response?.data?.message ?? "Could not load the invoice."))
    }, [open, invoiceId])

    const switchLocale = (l: Locale) => {
        setLocale(l)
        if (draft) setMessage(draft.messages[l])
    }

    const send = async (e: React.FormEvent) => {
        e.preventDefault()
        if (!draft) return

        // Must happen in the click itself, before any await, or the pop-up blocker steps in.
        const tab = window.open("", "_blank")
        setProcessing(true)
        setErrors({})

        try {
            const { data } = await axios.post(route("sales.invoices.send.whatsapp", invoiceId), {
                locale,
                message,
                phone,
                save_phone: savePhone,
            })

            onSent?.()
            if (tab) {
                tab.opener = null
                tab.location.href = data.url
                onOpenChange(false)
                toast({ title: "WhatsApp dibuka (WhatsApp opened)", description: "Tekan Hantar dalam WhatsApp. (Press Send in WhatsApp.)" })
            } else {
                setBlockedUrl(data.url)
            }
        } catch (err: any) {
            tab?.close()
            const fieldErrors = err?.response?.data?.errors
            if (fieldErrors) {
                setErrors(Object.fromEntries(Object.entries(fieldErrors).map(([k, v]) => [k, (v as string[])[0]])))
            } else {
                toast({
                    title: "Error",
                    description: err?.response?.data?.message ?? "Could not prepare the WhatsApp message.",
                    variant: "destructive",
                })
            }
        } finally {
            setProcessing(false)
        }
    }

    const phoneEmpty = phone.trim() === ""
    const offerSave = draft !== null && !draft.has_mobile && draft.can_save_phone && !phoneEmpty

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-xl">
                <form onSubmit={send} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>Send via WhatsApp</DialogTitle>
                        <DialogDescription>
                            WhatsApp dibuka dengan mesej dan pautan ke invois. Mesej dihantar dari WhatsApp anda sendiri. (WhatsApp opens with the
                            message and a link to the invoice. It goes from your own WhatsApp.)
                        </DialogDescription>
                    </DialogHeader>

                    {loadError && <p className="text-sm text-red-600">{loadError}</p>}
                    {!draft && !loadError && <p className="text-sm text-muted-foreground">Loading…</p>}

                    {draft && blockedUrl && (
                        <div className="space-y-3 rounded-md border p-4 text-sm">
                            <p>Pelayar menyekat tetingkap baharu. (The browser blocked the new window.)</p>
                            <Button asChild>
                                <a href={blockedUrl} target="_blank" rel="noopener noreferrer" onClick={() => onOpenChange(false)}>
                                    <MessageCircle className="mr-2 h-4 w-4" />
                                    Open WhatsApp
                                </a>
                            </Button>
                        </div>
                    )}

                    {draft && !blockedUrl && (
                        <>
                            {!draft.can_send && (
                                <p className="text-sm text-red-600">Hanya invois yang telah dipos boleh dihantar. (Only posted invoices can be sent.)</p>
                            )}

                            <div className="flex gap-1 text-sm">
                                {(["ms", "en"] as Locale[]).map((l) => (
                                    <Button
                                        key={l}
                                        type="button"
                                        size="sm"
                                        variant={locale === l ? "secondary" : "ghost"}
                                        onClick={() => switchLocale(l)}
                                    >
                                        {l === "ms" ? "Bahasa Melayu" : "English"}
                                    </Button>
                                ))}
                            </div>

                            <div>
                                <Label htmlFor="wa_phone">WhatsApp number{draft.customer_name ? ` (${draft.customer_name})` : ""}</Label>
                                <Input
                                    id="wa_phone"
                                    type="tel"
                                    inputMode="tel"
                                    placeholder="012-345 6789"
                                    value={phone}
                                    onChange={(e) => setPhone(e.target.value)}
                                />
                                {errors.phone ? (
                                    <p className="mt-1 text-sm text-red-600">{errors.phone}</p>
                                ) : phoneEmpty ? (
                                    <p className="mt-1 text-sm text-muted-foreground">
                                        Tiada nombor telefon bimbit — anda akan memilih kenalan dalam WhatsApp. (No mobile number saved — you'll choose
                                        the contact in WhatsApp.)
                                    </p>
                                ) : null}
                                {offerSave && (
                                    <div className="mt-2 flex items-center space-x-2">
                                        <Checkbox id="wa_save_phone" checked={savePhone} onCheckedChange={(c) => setSavePhone(c === true)} />
                                        <Label htmlFor="wa_save_phone" className="cursor-pointer font-normal">
                                            Simpan sebagai nombor telefon bimbit pelanggan (Save as the customer's mobile number)
                                        </Label>
                                    </div>
                                )}
                            </div>

                            <div>
                                <Label htmlFor="wa_message">Message</Label>
                                <Textarea
                                    id="wa_message"
                                    rows={7}
                                    maxLength={draft.max_length}
                                    value={message}
                                    onChange={(e) => setMessage(e.target.value)}
                                />
                                <div className="mt-1 flex justify-between gap-4 text-xs text-muted-foreground">
                                    <span>
                                        {"{link}"} menjadi pautan ke invois; anda masih boleh ubah mesej dalam WhatsApp. ({"{link}"} becomes the invoice
                                        link; you can still edit the message in WhatsApp.)
                                    </span>
                                    <span className="shrink-0">
                                        {message.length}/{draft.max_length}
                                    </span>
                                </div>
                                {errors.message && <p className="mt-1 text-sm text-red-600">{errors.message}</p>}
                            </div>
                        </>
                    )}

                    {!blockedUrl && (
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={!draft || !draft.can_send || processing}>
                                <MessageCircle className="mr-2 h-4 w-4" />
                                {processing ? "Opening…" : "Open WhatsApp"}
                            </Button>
                        </DialogFooter>
                    )}
                </form>
            </DialogContent>
        </Dialog>
    )
}
