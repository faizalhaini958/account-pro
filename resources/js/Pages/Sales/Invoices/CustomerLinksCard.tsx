import { useEffect, useState } from "react"
import axios from "axios"
import { router } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Check, Copy, Link2, XCircle } from "lucide-react"
import { formatDate } from "@/lib/format"

// G0-04: create, copy and revoke public links to this invoice.

export interface InvoiceShare {
    id: number
    created_at: string | null
    created_by: string | null
    expires_at: string
    revoked_at: string | null
    active: boolean
    view_count: number
    first_viewed_at: string | null
    last_viewed_at: string | null
}

interface Props {
    invoiceId: number
    shares: InvoiceShare[]
    canShare: boolean
    canManage: boolean
}

export default function CustomerLinksCard({ invoiceId, shares: initialShares, canShare, canManage }: Props) {
    const [shares, setShares] = useState<InvoiceShare[]>(initialShares)
    // Follow page reloads (e.g. a link created from the Send menu).
    useEffect(() => setShares(initialShares), [initialShares])
    const [newUrl, setNewUrl] = useState<string | null>(null)
    const [copied, setCopied] = useState(false)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState<string | null>(null)

    const createLink = async () => {
        setBusy(true)
        setError(null)
        try {
            const { data } = await axios.post(route("sales.invoices.shares.store", invoiceId))
            setNewUrl(data.url)
            setShares(data.shares)
            setCopied(false)
            router.reload({ only: ["deliveries"] }) // G0-05: a created link shows in the history
        } catch (e: any) {
            setError(e?.response?.data?.message ?? "Could not create the link.")
        } finally {
            setBusy(false)
        }
    }

    const copy = async () => {
        if (!newUrl) return
        try {
            await navigator.clipboard.writeText(newUrl)
            setCopied(true)
        } catch {
            // Clipboard blocked (e.g. http): the input is selectable instead.
        }
    }

    const revoke = (share: InvoiceShare) => {
        if (!confirm("Batalkan pautan ini? Pelanggan tidak lagi boleh membukanya. (Revoke this link? The customer can no longer open it.)")) return
        router.delete(route("sales.invoices.shares.destroy", [invoiceId, share.id]), {
            preserveScroll: true,
            onSuccess: () => setShares((list) => list.map((s) => (s.id === share.id ? { ...s, active: false, revoked_at: new Date().toISOString() } : s))),
        })
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <Link2 className="h-5 w-5" />
                    Customer link
                </CardTitle>
                <CardDescription>
                    Pautan untuk pelanggan melihat & memuat turun invois tanpa log masuk. (A link your customer can open without logging in.)
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4">
                {canManage && canShare && (
                    <Button variant="outline" className="w-full" onClick={createLink} disabled={busy}>
                        <Link2 className="mr-2 h-4 w-4" />
                        {busy ? "Creating..." : "Create customer link"}
                    </Button>
                )}
                {canManage && !canShare && (
                    <p className="text-sm text-muted-foreground">Post the invoice to share it.</p>
                )}
                {error && <p className="text-sm text-red-600">{error}</p>}

                {newUrl && (
                    <div className="space-y-2">
                        <div className="flex gap-2">
                            <Input readOnly value={newUrl} onFocus={(e) => e.currentTarget.select()} className="text-xs" />
                            <Button size="icon" variant="secondary" onClick={copy} aria-label="Copy link">
                                {copied ? <Check className="h-4 w-4" /> : <Copy className="h-4 w-4" />}
                            </Button>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Salin sekarang: pautan hanya dipaparkan sekali. (Copy it now: the link is only shown once.)
                        </p>
                    </div>
                )}

                {shares.length > 0 && (
                    <ul className="space-y-2 text-sm">
                        {shares.map((s) => (
                            <li key={s.id} className="flex items-start justify-between gap-2 rounded-md border p-2">
                                <div className="space-y-0.5">
                                    <div className="font-medium">
                                        {s.active ? "Active" : s.revoked_at ? "Revoked" : "Expired"}
                                        <span className="font-normal text-muted-foreground"> · created {formatDate(s.created_at)}</span>
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {s.view_count > 0
                                            ? `Opened ${s.view_count}× · first ${formatDate(s.first_viewed_at)}`
                                            : "Not opened yet"}
                                        {s.active && ` · expires ${formatDate(s.expires_at)}`}
                                    </div>
                                </div>
                                {canManage && s.active && (
                                    <Button variant="ghost" size="icon" onClick={() => revoke(s)} aria-label="Revoke link">
                                        <XCircle className="h-4 w-4 text-destructive" />
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    )
}
