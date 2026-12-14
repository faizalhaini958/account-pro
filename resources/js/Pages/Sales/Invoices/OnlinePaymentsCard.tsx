import { useState } from "react"
import { Link, useForm } from "@inertiajs/react"
import { Card, CardContent, CardHeader, CardTitle } from "@/Components/ui/card"
import { Alert, AlertDescription, AlertTitle } from "@/Components/ui/alert"
import { Badge } from "@/Components/ui/badge"
import { Button } from "@/Components/ui/button"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog"
import { usePermissions } from "@/hooks/use-permissions"
import { formatCurrency, formatDate } from "@/lib/format"
import { AlertTriangle, CreditCard } from "lucide-react"

// G4-06: CHIP payments for this invoice, and the two ways to settle one held for review (DG-4).

export interface OnlinePayment {
    id: number
    status: "created" | "paid" | "failed" | "expired" | "cancelled" | "needs_review" | "refunded"
    review_reason: string | null
    review_reason_text: string | null
    amount: number
    paid_amount: number | null
    method: string | null
    purchase_id: string
    created_at: string | null
    paid_at: string | null
    expires_at: string | null
    receipt: { id: number; number: string } | null
    resolution: string | null
    resolution_note: string | null
    resolved_by: string | null
    resolved_at: string | null
}

const statusLabel: Record<OnlinePayment["status"], { text: string; className: string }> = {
    created: { text: "Belum dibayar (Open)", className: "bg-slate-100 text-slate-700 border-slate-200" },
    paid: { text: "Dibayar (Paid)", className: "bg-green-100 text-green-800 border-green-200" },
    needs_review: { text: "Perlu semakan (Needs review)", className: "bg-red-100 text-red-800 border-red-200" },
    refunded: { text: "Dipulangkan (Refunded)", className: "bg-slate-100 text-slate-700 border-slate-200" },
    expired: { text: "Tamat tempoh (Expired)", className: "bg-slate-50 text-slate-500 border-slate-200" },
    cancelled: { text: "Dibatalkan (Cancelled)", className: "bg-slate-50 text-slate-500 border-slate-200" },
    failed: { text: "Gagal (Failed)", className: "bg-slate-50 text-slate-500 border-slate-200" },
}

export default function OnlinePaymentsCard({ invoiceId, payments }: { invoiceId: number; payments: OnlinePayment[] }) {
    const { can } = usePermissions()
    const [action, setAction] = useState<{ type: "record" | "refunded"; payment: OnlinePayment } | null>(null)
    const form = useForm({ note: "" })
    const held = payments.filter((p) => p.status === "needs_review")

    if (payments.length === 0) return null

    const submit = (e: React.FormEvent) => {
        e.preventDefault()
        if (!action) return
        form.post(route(`sales.invoices.payment-requests.${action.type}`, { invoice: invoiceId, paymentRequest: action.payment.id }), {
            preserveScroll: true,
            onSuccess: () => {
                setAction(null)
                form.reset()
            },
        })
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <CreditCard className="h-5 w-5" />
                    Bayaran dalam talian (Online payments)
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
                {held.map((p) => (
                    <Alert key={p.id} variant="destructive">
                        <AlertTriangle className="h-4 w-4" />
                        <AlertTitle>
                            {formatCurrency(p.paid_amount ?? p.amount)} diterima tetapi belum direkod (received, not recorded)
                        </AlertTitle>
                        <AlertDescription className="space-y-2">
                            <p>{p.review_reason_text}</p>
                            <p className="text-xs">CHIP: {p.purchase_id}</p>
                            {can("sales.approve") && (
                                <div className="flex flex-wrap gap-2 pt-1">
                                    <Button size="sm" onClick={() => setAction({ type: "record", payment: p })}>
                                        Rekod resit juga (Record receipt anyway)
                                    </Button>
                                    <Button size="sm" variant="outline" onClick={() => setAction({ type: "refunded", payment: p })}>
                                        Tanda dipulangkan (Mark refunded)
                                    </Button>
                                </div>
                            )}
                        </AlertDescription>
                    </Alert>
                ))}

                <ul className="space-y-3 text-sm">
                    {payments.map((p) => {
                        const status = statusLabel[p.status] ?? { text: p.status, className: "" }
                        return (
                            <li key={p.id} className="space-y-0.5">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium tabular-nums">{formatCurrency(p.paid_amount ?? p.amount)}</span>
                                    <Badge variant="outline" className={status.className}>
                                        {status.text}
                                    </Badge>
                                    {p.method && <span className="text-muted-foreground">{p.method}</span>}
                                </div>
                                <div className="text-xs text-muted-foreground">
                                    {p.paid_at ? `Dibayar ${formatDate(p.paid_at)}` : `Dibuat ${formatDate(p.created_at)}`}
                                    {p.receipt && (
                                        <>
                                            {" · "}
                                            <Link href={route("sales.receipts.show", p.receipt.id)} className="underline">
                                                {p.receipt.number}
                                            </Link>
                                        </>
                                    )}
                                    {p.resolved_by && ` · disemak oleh ${p.resolved_by}`}
                                </div>
                                {p.resolution_note && <div className="text-xs text-muted-foreground">“{p.resolution_note}”</div>}
                            </li>
                        )
                    })}
                </ul>
            </CardContent>

            <Dialog open={action !== null} onOpenChange={(open) => !open && setAction(null)}>
                <DialogContent>
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>
                                {action?.type === "record" ? "Rekod resit (Record receipt)" : "Tanda dipulangkan (Mark refunded)"}
                            </DialogTitle>
                            <DialogDescription>
                                {action?.type === "record"
                                    ? `Resit ${formatCurrency(action.payment.paid_amount ?? action.payment.amount)} ke akaun CHIP Clearing. Diagihkan ke invois ini setakat baki tertunggak; selebihnya kekal sebagai kredit pelanggan. (Receipt to CHIP Clearing, allocated to this invoice up to its balance; any rest stays as customer credit.)`
                                    : "Tiada resit. Gunakan ini selepas anda memulangkan wang kepada pelanggan di CHIP. (No receipt. Use this after refunding the customer in CHIP.)"}
                            </DialogDescription>
                        </DialogHeader>
                        <div>
                            <Label htmlFor="op_note">Catatan (Note){action?.type === "refunded" ? " *" : ""}</Label>
                            <Textarea id="op_note" rows={3} value={form.data.note} onChange={(e) => form.setData("note", e.target.value)} required={action?.type === "refunded"} />
                            {form.errors.note && <p className="mt-1 text-sm text-red-600">{form.errors.note}</p>}
                            {(form.errors as Record<string, string>).payment_request && (
                                <p className="mt-1 text-sm text-red-600">{(form.errors as Record<string, string>).payment_request}</p>
                            )}
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setAction(null)}>
                                Batal (Cancel)
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                Sahkan (Confirm)
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </Card>
    )
}
