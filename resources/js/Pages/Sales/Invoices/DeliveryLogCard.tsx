import { Card, CardContent, CardHeader, CardTitle } from "@/Components/ui/card"
import { Badge } from "@/Components/ui/badge"
import { CreditCard, History, Link2, Mail, MessageCircle } from "lucide-react"
import { formatCurrency, formatDate } from "@/lib/format"

// G0-05: what was sent to the customer, how and by whom. G2-01: WhatsApp. G2-02: reminders. G4-04: online payments.

export interface InvoiceDelivery {
    id: number
    channel: "email" | "link" | "whatsapp" | string
    purpose: "invoice" | "reminder" | string
    recipient: string | null
    status: "queued" | "sent" | "failed" | "opened_wa" | string
    sent_by: string | null
    created_at: string | null
    sent_at: string | null
    error: string | null
    link_views: number
    link_first_viewed_at: string | null
    payment?: { method: string; amount: number; receipt_number: string | null } | null
}

const statusLabel: Record<string, { text: string; className: string }> = {
    queued: { text: "Queued", className: "bg-slate-100 text-slate-700 border-slate-200" },
    sent: { text: "Sent", className: "bg-green-100 text-green-800 border-green-200" },
    failed: { text: "Failed", className: "bg-red-100 text-red-800 border-red-200" },
}

// We only know WhatsApp was opened with the message, not that the user pressed Send.
function deliveryTitle(d: InvoiceDelivery): string {
    switch (d.channel) {
        case "email":
            return d.purpose === "reminder" ? `Reminder emailed to ${d.recipient}` : `Emailed to ${d.recipient}`
        case "whatsapp": {
            const what = d.purpose === "reminder" ? "WhatsApp reminder opened" : "WhatsApp opened"
            return d.recipient ? `${what} for ${d.recipient}` : `${what} (contact chosen in WhatsApp)`
        }
        case "chip": // G4-04
            return d.payment ? `Paid online via CHIP (${d.payment.method}): ${formatCurrency(d.payment.amount)}` : "Paid online via CHIP"
        default:
            return "Customer link copied"
    }
}

export default function DeliveryLogCard({ deliveries }: { deliveries: InvoiceDelivery[] }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <History className="h-5 w-5" />
                    Sent to customer
                </CardTitle>
            </CardHeader>
            <CardContent>
                {deliveries.length === 0 ? (
                    <p className="text-sm text-muted-foreground">Belum dihantar. (Not sent yet.)</p>
                ) : (
                    <ul className="space-y-3 text-sm">
                        {deliveries.map((d) => {
                            const status = statusLabel[d.status] ?? { text: d.status, className: "" }
                            return (
                                <li key={d.id} className="flex gap-2">
                                    {d.channel === "chip" ? (
                                        <CreditCard className="mt-0.5 h-4 w-4 shrink-0 text-green-600" />
                                    ) : d.channel === "email" ? (
                                        <Mail className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                                    ) : d.channel === "whatsapp" ? (
                                        <MessageCircle className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                                    ) : (
                                        <Link2 className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                                    )}
                                    <div className="min-w-0 space-y-0.5">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-medium">{deliveryTitle(d)}</span>
                                            {d.channel === "email" && (
                                                <Badge variant="outline" className={status.className}>
                                                    {status.text}
                                                </Badge>
                                            )}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {formatDate(d.sent_at ?? d.created_at)}
                                            {d.sent_by ? ` · by ${d.sent_by}` : d.purpose === "reminder" ? " · automatic" : ""}
                                            {d.channel === "chip"
                                                ? d.payment?.receipt_number
                                                    ? ` · receipt ${d.payment.receipt_number}`
                                                    : ""
                                                : d.link_views > 0
                                                  ? ` · opened ${d.link_views}× (first ${formatDate(d.link_first_viewed_at)})`
                                                  : " · not opened yet"}
                                        </div>
                                        {d.error && <div className="break-words text-xs text-red-600">{d.error}</div>}
                                    </div>
                                </li>
                            )
                        })}
                    </ul>
                )}
            </CardContent>
        </Card>
    )
}
