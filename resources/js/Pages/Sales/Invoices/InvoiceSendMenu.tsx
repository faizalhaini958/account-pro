import { useState } from "react"
import axios from "axios"
import { router, useForm } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Checkbox } from "@/Components/ui/checkbox"
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog"
import { useToast } from "@/hooks/use-toast"
import { ChevronDown, Link2, Mail, MessageCircle, Send } from "lucide-react"
import WhatsAppSendDialog from "./WhatsAppSendDialog"

// G0-05: the invoice page's Send menu. G2-01: WhatsApp.

type Locale = "ms" | "en"

interface Props {
    invoiceId: number
    customerEmail: string | null
    emailDefaults: Record<Locale, { subject: string; body: string }>
    /** G2-02: the customer's language, else the company's. */
    initialLocale?: Locale
}

export default function InvoiceSendMenu({ invoiceId, customerEmail, emailDefaults, initialLocale = "ms" }: Props) {
    const { toast } = useToast()
    const [emailOpen, setEmailOpen] = useState(false)
    const [whatsAppOpen, setWhatsAppOpen] = useState(false)

    const form = useForm({
        to: customerEmail ?? "",
        cc: "",
        subject: emailDefaults[initialLocale].subject,
        body: emailDefaults[initialLocale].body,
        attach_pdf: true,
        locale: initialLocale,
    })

    const switchLocale = (locale: Locale) => {
        form.setData((data) => ({ ...data, locale, subject: emailDefaults[locale].subject, body: emailDefaults[locale].body }))
    }

    const submitEmail = (e: React.FormEvent) => {
        e.preventDefault()
        form.post(route("sales.invoices.send.email", invoiceId), {
            preserveScroll: true,
            onSuccess: () => setEmailOpen(false),
        })
    }

    const copyLink = async () => {
        try {
            const { data } = await axios.post(route("sales.invoices.shares.store", invoiceId))
            try {
                await navigator.clipboard.writeText(data.url)
                toast({ title: "Pautan disalin (Link copied)", description: data.url })
            } catch {
                window.prompt("Salin pautan ini (Copy this link):", data.url)
            }
            router.reload({ only: ["shares", "deliveries"] })
        } catch (e: any) {
            toast({ title: "Error", description: e?.response?.data?.message ?? "Could not create the link.", variant: "destructive" })
        }
    }

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button>
                        <Send className="mr-2 h-4 w-4" />
                        Send
                        <ChevronDown className="ml-2 h-4 w-4" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem onSelect={() => setEmailOpen(true)}>
                        <Mail className="mr-2 h-4 w-4" />
                        Email
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setWhatsAppOpen(true)}>
                        <MessageCircle className="mr-2 h-4 w-4" />
                        WhatsApp
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={copyLink}>
                        <Link2 className="mr-2 h-4 w-4" />
                        Copy customer link
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>

            <WhatsAppSendDialog
                invoiceId={invoiceId}
                open={whatsAppOpen}
                onOpenChange={setWhatsAppOpen}
                onSent={() => router.reload({ only: ["shares", "deliveries"] })}
            />

            <Dialog open={emailOpen} onOpenChange={setEmailOpen}>
                <DialogContent className="sm:max-w-xl">
                    <form onSubmit={submitEmail} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>Email invoice</DialogTitle>
                            <DialogDescription>
                                Pelanggan menerima pautan ke invois dan (pilihan) PDF. Balasan pergi ke e-mel syarikat anda. (The customer gets a link
                                and, optionally, the PDF. Replies go to your company email.)
                            </DialogDescription>
                        </DialogHeader>

                        <div className="flex gap-1 text-sm">
                            {(["ms", "en"] as Locale[]).map((l) => (
                                <Button
                                    key={l}
                                    type="button"
                                    size="sm"
                                    variant={form.data.locale === l ? "secondary" : "ghost"}
                                    onClick={() => switchLocale(l)}
                                >
                                    {l === "ms" ? "Bahasa Melayu" : "English"}
                                </Button>
                            ))}
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <Label htmlFor="send_to">To *</Label>
                                <Input id="send_to" type="email" value={form.data.to} onChange={(e) => form.setData("to", e.target.value)} required />
                                {form.errors.to && <p className="mt-1 text-sm text-red-600">{form.errors.to}</p>}
                            </div>
                            <div>
                                <Label htmlFor="send_cc">CC</Label>
                                <Input id="send_cc" type="email" value={form.data.cc} onChange={(e) => form.setData("cc", e.target.value)} />
                                {form.errors.cc && <p className="mt-1 text-sm text-red-600">{form.errors.cc}</p>}
                            </div>
                        </div>

                        <div>
                            <Label htmlFor="send_subject">Subject *</Label>
                            <Input id="send_subject" value={form.data.subject} onChange={(e) => form.setData("subject", e.target.value)} required />
                            {form.errors.subject && <p className="mt-1 text-sm text-red-600">{form.errors.subject}</p>}
                        </div>

                        <div>
                            <Label htmlFor="send_body">Message *</Label>
                            <Textarea id="send_body" rows={8} value={form.data.body} onChange={(e) => form.setData("body", e.target.value)} required />
                            {form.errors.body && <p className="mt-1 text-sm text-red-600">{form.errors.body}</p>}
                        </div>

                        <div className="flex items-center space-x-2">
                            <Checkbox id="send_pdf" checked={form.data.attach_pdf} onCheckedChange={(c) => form.setData("attach_pdf", c === true)} />
                            <Label htmlFor="send_pdf" className="cursor-pointer">
                                Attach PDF
                            </Label>
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setEmailOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                <Send className="mr-2 h-4 w-4" />
                                {form.processing ? "Sending..." : "Send email"}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    )
}
