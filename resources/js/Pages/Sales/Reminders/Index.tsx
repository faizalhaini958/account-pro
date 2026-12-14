import { useState } from "react"
import axios from "axios"
import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Badge } from "@/Components/ui/badge"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { useToast } from "@/hooks/use-toast"
import { usePermissions } from "@/hooks/use-permissions"
import { formatCurrency } from "@/lib/format"
import { MessageCircle, PlayCircle, SkipForward } from "lucide-react"

// G2-03: WhatsApp reminders waiting for a person to send them. "Send" opens WhatsApp with the message
// and a fresh customer link; browsers block several pop-ups at once, so "Send all" steps through them
// one click at a time.

interface Task {
    id: number
    offset: number
    due_on: string
    invoice: { id: number; number: string; due_date: string | null; outstanding_amount: number }
    customer: { name: string; number: string | null }
    days_overdue: number | null
}

interface Props {
    available: boolean
    enabled: boolean
    tasks: Task[]
    doneToday: number
    lifetimeDays: number
}

function timing(days: number | null): { text: string; className: string } {
    if (days === null) return { text: "—", className: "" }
    if (days < 0) return { text: `${-days} hari lagi (due in ${-days}d)`, className: "bg-slate-100 text-slate-700 border-slate-200" }
    if (days === 0) return { text: "Hari ini (due today)", className: "bg-amber-100 text-amber-800 border-amber-200" }
    return { text: `${days} hari lewat (${days}d overdue)`, className: "bg-red-100 text-red-800 border-red-200" }
}

export default function ReminderTasks({ available, enabled, tasks, doneToday, lifetimeDays }: Props) {
    const { toast } = useToast()
    const { can } = usePermissions()
    const canSend = can("sales.create")

    const [handled, setHandled] = useState<Set<number>>(new Set())
    const [busy, setBusy] = useState<number | null>(null)
    const [skipTask, setSkipTask] = useState<Task | null>(null)
    const [skipReason, setSkipReason] = useState("")
    const [queue, setQueue] = useState<Task[] | null>(null)
    const [position, setPosition] = useState(0)
    const [blockedUrl, setBlockedUrl] = useState<string | null>(null)

    const visible = tasks.filter((t) => !handled.has(t.id))
    const markHandled = (id: number) => setHandled((prev) => new Set(prev).add(id))
    const refresh = () => router.reload({ only: ["tasks", "doneToday"] })

    /** Returns true when the task is dealt with (sent, or found already handled). */
    const send = async (task: Task): Promise<boolean> => {
        // Opened inside the click, before any await, so the pop-up blocker allows it.
        const tab = window.open("", "_blank")
        setBusy(task.id)
        try {
            const { data } = await axios.post(route("sales.reminders.send", task.id))
            markHandled(task.id)
            if (tab) {
                tab.opener = null
                tab.location.href = data.url
            } else {
                setBlockedUrl(data.url)
            }
            return true
        } catch (e: any) {
            tab?.close()
            const status = e?.response?.status
            toast({
                title: status === 409 ? "Dilangkau (Skipped)" : "Error",
                description: e?.response?.data?.message ?? "Could not open WhatsApp.",
                variant: status === 409 ? "default" : "destructive",
            })
            if (status === 409) {
                markHandled(task.id)
                return true
            }
            return false
        } finally {
            setBusy(null)
        }
    }

    const skip = async (task: Task, reason: string) => {
        setBusy(task.id)
        try {
            await axios.post(route("sales.reminders.skip", task.id), { reason: reason || null })
            markHandled(task.id)
        } catch (e: any) {
            if (e?.response?.status === 409) markHandled(task.id)
            else toast({ title: "Error", description: e?.response?.data?.message ?? "Could not skip.", variant: "destructive" })
        } finally {
            setBusy(null)
        }
    }

    const confirmSkip = async () => {
        if (!skipTask) return
        await skip(skipTask, skipReason.trim())
        setSkipTask(null)
        setSkipReason("")
        refresh()
    }

    const startAll = () => {
        setQueue(visible)
        setPosition(0)
    }

    const closeAll = () => {
        setQueue(null)
        refresh()
    }

    const current = queue ? queue[position] : null
    const advance = () => {
        if (!queue) return
        if (position + 1 >= queue.length) closeAll()
        else setPosition(position + 1)
    }

    return (
        <DashboardLayout header="Peringatan WhatsApp (WhatsApp reminders)">
            <Head title="WhatsApp reminders" />

            <div className="mx-auto max-w-5xl space-y-6 py-6">
                {!available ? (
                    <Card>
                        <CardHeader>
                            <CardTitle>Peringatan WhatsApp untuk pelan berbayar (WhatsApp reminders are on paid plans)</CardTitle>
                            <CardDescription>
                                Dengan pelan berbayar, peringatan untuk pelanggan WhatsApp disenaraikan di sini setiap hari; satu klik membuka WhatsApp
                                dengan mesej dan pautan invois. (On a paid plan, reminders for WhatsApp customers are listed here every day; one click
                                opens WhatsApp with the message and invoice link.) Email reminders work on every plan.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <Button asChild>
                                <Link href={route("profile.edit") + "#subscription"}>Lihat pelan (See plans)</Link>
                            </Button>
                        </CardContent>
                    </Card>
                ) : (
                    <Card>
                        <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-4 space-y-0">
                            <div className="space-y-1.5">
                                <CardTitle>Untuk dihantar ({visible.length}) · To send</CardTitle>
                                <CardDescription>
                                    Setiap satu membuka WhatsApp dengan mesej siap ditulis; tekan Hantar dalam WhatsApp. Yang tidak dihantar dalam{" "}
                                    {lifetimeDays} hari dilangkau. (Each opens WhatsApp with the message ready; press Send there. Reminders not sent
                                    within {lifetimeDays} days are skipped.)
                                    {doneToday > 0 && ` · ${doneToday} dihantar hari ini (sent today)`}
                                </CardDescription>
                            </div>
                            {canSend && visible.length > 1 && (
                                <Button onClick={startAll}>
                                    <PlayCircle className="mr-2 h-4 w-4" />
                                    Hantar semua (Send all)
                                </Button>
                            )}
                        </CardHeader>
                        <CardContent>
                            {visible.length === 0 ? (
                                <div className="space-y-2 py-8 text-center text-sm text-muted-foreground">
                                    <p>Tiada peringatan WhatsApp untuk dihantar. (No WhatsApp reminders to send.)</p>
                                    {!enabled && (
                                        <p>
                                            Peringatan automatik dimatikan. (Automatic reminders are off.){" "}
                                            <Link href={route("master.settings.reminders")} className="underline">
                                                Settings → Reminders
                                            </Link>
                                        </p>
                                    )}
                                </div>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Pelanggan (Customer)</TableHead>
                                            <TableHead>Invois (Invoice)</TableHead>
                                            <TableHead className="text-right">Baki (Due)</TableHead>
                                            <TableHead>Status</TableHead>
                                            <TableHead />
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {visible.map((task) => {
                                            const t = timing(task.days_overdue)
                                            return (
                                                <TableRow key={task.id}>
                                                    <TableCell>
                                                        <div className="font-medium">{task.customer.name}</div>
                                                        <div className="text-xs text-muted-foreground">
                                                            {task.customer.number ?? "Tiada nombor — pilih dalam WhatsApp (no number — choose in WhatsApp)"}
                                                        </div>
                                                    </TableCell>
                                                    <TableCell>
                                                        <Link href={route("sales.invoices.show", task.invoice.id)} className="hover:underline">
                                                            {task.invoice.number}
                                                        </Link>
                                                    </TableCell>
                                                    <TableCell className="text-right">{formatCurrency(task.invoice.outstanding_amount)}</TableCell>
                                                    <TableCell>
                                                        <Badge variant="outline" className={t.className}>
                                                            {t.text}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        {canSend && (
                                                            <div className="flex justify-end gap-1">
                                                                <Button size="sm" disabled={busy !== null} onClick={() => send(task).then(refresh)}>
                                                                    <MessageCircle className="mr-2 h-4 w-4" />
                                                                    WhatsApp
                                                                </Button>
                                                                <Button size="sm" variant="ghost" disabled={busy !== null} onClick={() => setSkipTask(task)}>
                                                                    Langkau (Skip)
                                                                </Button>
                                                            </div>
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            )
                                        })}
                                    </TableBody>
                                </Table>
                            )}
                        </CardContent>
                    </Card>
                )}
            </div>

            <Dialog open={skipTask !== null} onOpenChange={(open) => !open && setSkipTask(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Langkau peringatan (Skip reminder)</DialogTitle>
                        <DialogDescription>
                            {skipTask?.customer.name} · {skipTask?.invoice.number}. Peringatan seterusnya mengikut jadual tetap dihantar. (The next
                            reminder on the schedule still comes.)
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2">
                        <Label htmlFor="skip_reason">Sebab, pilihan (Reason, optional)</Label>
                        <Input
                            id="skip_reason"
                            maxLength={255}
                            placeholder="e.g. Called the customer"
                            value={skipReason}
                            onChange={(e) => setSkipReason(e.target.value)}
                        />
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setSkipTask(null)}>
                            Cancel
                        </Button>
                        <Button onClick={confirmSkip} disabled={busy !== null}>
                            Langkau (Skip)
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={queue !== null} onOpenChange={(open) => !open && closeAll()}>
                <DialogContent>
                    {current && queue && (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    {position + 1} daripada {queue.length} ({position + 1} of {queue.length})
                                </DialogTitle>
                                <DialogDescription>
                                    Tekan Hantar dalam WhatsApp, kemudian kembali ke sini untuk yang seterusnya. (Press Send in WhatsApp, then come back
                                    here for the next one.)
                                </DialogDescription>
                            </DialogHeader>
                            <div className="space-y-1 rounded-md border p-4 text-sm">
                                <div className="font-medium">{current.customer.name}</div>
                                <div>
                                    {current.invoice.number} · {formatCurrency(current.invoice.outstanding_amount)} ·{" "}
                                    {timing(current.days_overdue).text}
                                </div>
                                <div className="text-xs text-muted-foreground">{current.customer.number ?? "Pilih kenalan dalam WhatsApp (choose the contact in WhatsApp)"}</div>
                            </div>
                            <DialogFooter className="gap-2 sm:justify-between">
                                <Button variant="ghost" onClick={closeAll}>
                                    Berhenti (Stop)
                                </Button>
                                <div className="flex gap-2">
                                    <Button
                                        variant="outline"
                                        disabled={busy !== null}
                                        onClick={async () => {
                                            await skip(current, "")
                                            advance()
                                        }}
                                    >
                                        <SkipForward className="mr-2 h-4 w-4" />
                                        Langkau (Skip)
                                    </Button>
                                    <Button
                                        disabled={busy !== null}
                                        onClick={async () => {
                                            if (await send(current)) advance()
                                        }}
                                    >
                                        <MessageCircle className="mr-2 h-4 w-4" />
                                        Buka WhatsApp (Open WhatsApp)
                                    </Button>
                                </div>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>

            <Dialog open={blockedUrl !== null} onOpenChange={(open) => !open && setBlockedUrl(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Buka WhatsApp (Open WhatsApp)</DialogTitle>
                        <DialogDescription>Pelayar menyekat tetingkap baharu. (The browser blocked the new window.)</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button asChild>
                            <a href={blockedUrl ?? "#"} target="_blank" rel="noopener noreferrer" onClick={() => setBlockedUrl(null)}>
                                <MessageCircle className="mr-2 h-4 w-4" />
                                Open WhatsApp
                            </a>
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </DashboardLayout>
    )
}
