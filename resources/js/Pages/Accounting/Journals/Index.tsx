import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, router, useForm } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { Plus, Loader2, Trash2 } from "lucide-react"
import { formatCurrency } from "@/lib/format"
import { useState, useEffect } from "react"
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from "@/Components/ui/dialog"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { journalColumns, type JournalEntry } from "./columns"
import { DataTable } from "@/Components/ui/data-table"
import { usePermissions } from "@/hooks/use-permissions"
import { todayYmd } from "@/lib/date"
import { useTranslation } from "react-i18next"
import { JournalViewDialog } from "./JournalViewDialog"

interface JournalLine {
    id: number
    type: 'debit' | 'credit'
    amount: string
    account: {
        id: number
        name: string
        code: string
    }
}

interface Props {
    entries: {
        data: JournalEntry[]
        links: { url: string | null; label: string; active: boolean }[]
        current_page: number
        last_page: number
        total: number
    }
    accounts: any[]
}

interface LineItem {
    account_id: string
    description: string
    debit: number
    credit: number
}

export default function Index({ entries, accounts }: Props) {
    const { t } = useTranslation()
    const [open, setOpen] = useState(false)
    const [viewingEntry, setViewingEntry] = useState<JournalEntry | null>(null)
    const [editingEntry, setEditingEntry] = useState<JournalEntry | null>(null)
    const { can } = usePermissions()
    const { data, setData, post, put, processing, errors, reset, clearErrors } = useForm({
        date: todayYmd(),
        description: "",
        reference_number: "",
        lines: [
            { account_id: "", description: "", debit: 0, credit: 0 },
            { account_id: "", description: "", debit: 0, credit: 0 },
        ] as LineItem[],
    })

    const [totals, setTotals] = useState({ debit: 0, credit: 0, diff: 0 })

    useEffect(() => {
        const totalDebit = data.lines.reduce((sum, line) => sum + (line.debit || 0), 0)
        const totalCredit = data.lines.reduce((sum, line) => sum + (line.credit || 0), 0)
        setTotals({
            debit: totalDebit,
            credit: totalCredit,
            diff: totalDebit - totalCredit
        })
    }, [data.lines])

    const handleLineChange = (index: number, field: keyof LineItem, value: any) => {
        const newLines = [...data.lines]
        newLines[index] = { ...newLines[index], [field]: value }

        if (field === 'debit' && value > 0) newLines[index].credit = 0
        if (field === 'credit' && value > 0) newLines[index].debit = 0

        setData("lines", newLines)
    }

    const addLine = () => {
        setData("lines", [...data.lines, { account_id: "", description: "", debit: 0, credit: 0 }])
    }

    const removeLine = (index: number) => {
        if (data.lines.length <= 2) return
        const newLines = data.lines.filter((_, i) => i !== index)
        setData("lines", newLines)
    }

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        if (Math.abs(totals.diff) > 0.01) {
            alert("Journal must balance (Difference must be 0) before posting.")
            return
        }
        const options = {
            onSuccess: () => {
                setOpen(false)
                setEditingEntry(null)
                reset()
                setData("lines", [
                    { account_id: "", description: "", debit: 0, credit: 0 },
                    { account_id: "", description: "", debit: 0, credit: 0 },
                ])
            },
        }
        if (editingEntry) {
            put(route('accounting.journals.update', editingEntry.id), options)
        } else {
            post(route('accounting.journals.store'), options)
        }
    }

    const editEntry = (entry: JournalEntry) => {
        clearErrors()
        setEditingEntry(entry)
        setData({
            date: entry.date.slice(0, 10),
            description: entry.description || "",
            reference_number: entry.reference_number || "",
            lines: entry.lines.map(line => ({
                account_id: String(line.account_id),
                description: line.description || "",
                debit: line.type === 'debit' ? Number(line.amount) : 0,
                credit: line.type === 'credit' ? Number(line.amount) : 0,
            })),
        })
        setOpen(true)
    }

    const voidEntry = (entry: JournalEntry) => {
        if (window.confirm(`Void journal ${entry.number}? It will remain in the audit history and be excluded from reports.`)) {
            router.delete(route('accounting.journals.destroy', entry.id))
        }
    }

    return (
        <DashboardLayout header={t('journals.title')}>
            <Head title={t('journals.title')} />
            <JournalViewDialog entry={viewingEntry} onClose={() => setViewingEntry(null)} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                <div className="flex items-center justify-between space-y-2">
                    <div>
                        <h2 className="text-3xl font-bold tracking-tight">{t('journals.title')}</h2>
                        <p className="text-muted-foreground">Manage manual and system-generated journal entries.</p>
                    </div>
                    <div className="flex items-center space-x-2">
                        <Dialog open={open} onOpenChange={setOpen}>
                            {can('accounting.create') && (
                            <DialogTrigger asChild>
                                <Button onClick={() => { setEditingEntry(null); reset(); clearErrors() }}>
                                    <Plus className="mr-2 h-4 w-4" /> New Journal Entry
                                </Button>
                            </DialogTrigger>
                            )}
                            <DialogContent className="max-w-5xl max-h-[90vh] overflow-y-auto">
                                <DialogHeader>
                                    <DialogTitle>{editingEntry ? `Edit ${editingEntry.number}` : 'New Journal Entry'}</DialogTitle>
                                    <DialogDescription>
                                        {editingEntry ? 'Saving a correction voids the original and posts a new journal entry.' : 'Create a manual journal entry. Debits must equal Credits.'}
                                    </DialogDescription>
                                </DialogHeader>
                                <form onSubmit={handleSubmit} className="space-y-6">
                                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                        <div className="space-y-2">
                                            <Label htmlFor="date">Date *</Label>
                                            <Input
                                                id="date"
                                                type="date"
                                                value={data.date}
                                                onChange={e => setData("date", e.target.value)}
                                                required
                                            />
                                            {errors.date && <p className="text-sm text-red-500">{errors.date}</p>}
                                        </div>
                                        <div className="space-y-2">
                                            <Label htmlFor="reference">Reference #</Label>
                                            <Input
                                                id="reference"
                                                value={data.reference_number}
                                                onChange={e => setData("reference_number", e.target.value)}
                                                placeholder="e.g. ADJ-001"
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label htmlFor="description">Description</Label>
                                            <Input
                                                id="description"
                                                value={data.description}
                                                onChange={e => setData("description", e.target.value)}
                                                placeholder="Brief description"
                                            />
                                        </div>
                                    </div>

                                    <div className="border rounded-md p-4 space-y-4">
                                        <Table>
                                            <TableHeader>
                                                <TableRow>
                                                    <TableHead className="w-[30%]">Account</TableHead>
                                                    <TableHead className="w-[30%]">Description</TableHead>
                                                    <TableHead className="w-[15%] text-right">Debit</TableHead>
                                                    <TableHead className="w-[15%] text-right">Credit</TableHead>
                                                    <TableHead className="w-[5%]"></TableHead>
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                {data.lines.map((line, index) => (
                                                    <TableRow key={index}>
                                                        <TableCell>
                                                            <Select
                                                                value={line.account_id}
                                                                onValueChange={val => handleLineChange(index, 'account_id', val)}
                                                            >
                                                                <SelectTrigger>
                                                                    <SelectValue placeholder="Select Account" />
                                                                </SelectTrigger>
                                                                <SelectContent>
                                                                    {accounts?.map(acc => (
                                                                        <SelectItem key={acc.id} value={acc.id.toString()}>
                                                                            {acc.code} - {acc.name}
                                                                        </SelectItem>
                                                                    ))}
                                                                </SelectContent>
                                                            </Select>
                                                        </TableCell>
                                                        <TableCell>
                                                            <Input
                                                                value={line.description}
                                                                onChange={e => handleLineChange(index, 'description', e.target.value)}
                                                                placeholder="Line description"
                                                            />
                                                        </TableCell>
                                                        <TableCell>
                                                            <Input
                                                                type="number"
                                                                min="0"
                                                                step="0.01"
                                                                value={line.debit}
                                                                onChange={e => handleLineChange(index, 'debit', parseFloat(e.target.value) || 0)}
                                                                className="text-right"
                                                            />
                                                        </TableCell>
                                                        <TableCell>
                                                            <Input
                                                                type="number"
                                                                min="0"
                                                                step="0.01"
                                                                value={line.credit}
                                                                onChange={e => handleLineChange(index, 'credit', parseFloat(e.target.value) || 0)}
                                                                className="text-right"
                                                            />
                                                        </TableCell>
                                                        <TableCell>
                                                            {data.lines.length > 2 && (
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="sm"
                                                                    onClick={() => removeLine(index)}
                                                                    className="text-red-500"
                                                                >
                                                                    <Trash2 className="h-4 w-4" />
                                                                </Button>
                                                            )}
                                                        </TableCell>
                                                    </TableRow>
                                                ))}
                                            </TableBody>
                                        </Table>
                                        <Button type="button" variant="outline" size="sm" onClick={addLine}>
                                            <Plus className="mr-2 h-4 w-4" /> Add Line
                                        </Button>

                                        <div className="flex justify-end gap-8 pt-4 border-t text-sm font-medium">
                                            <div className="text-right">
                                                <div className="text-muted-foreground">Total Debit</div>
                                                <div className="text-xl">{formatCurrency(totals.debit)}</div>
                                            </div>
                                            <div className="text-right">
                                                <div className="text-muted-foreground">Total Credit</div>
                                                <div className="text-xl">{formatCurrency(totals.credit)}</div>
                                            </div>
                                            <div className="text-right">
                                                <div className="text-muted-foreground">Difference</div>
                                                <div className={`text-xl ${Math.abs(totals.diff) > 0.01 ? 'text-red-600' : 'text-green-600'}`}>
                                                    {formatCurrency(Math.abs(totals.diff))}
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    {errors.lines && <p className="text-sm text-red-500 text-right">{errors.lines}</p>}

                                    <DialogFooter>
                                        <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                            Cancel
                                        </Button>
                                        <Button type="submit" disabled={processing || Math.abs(totals.diff) > 0.01}>
                                            {processing && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                                            {editingEntry ? 'Save Correction' : 'Post Journal Entry'}
                                        </Button>
                                    </DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>
                    </div>
                </div>

                <div className="hidden h-full flex-1 flex-col space-y-8 md:flex">
                    <DataTable
                        columns={journalColumns(setViewingEntry, editEntry, voidEntry, can('accounting.edit'), can('accounting.delete'))}
                        data={entries.data}
                        enableSelection={false}
                        pageSize={15}
                    />
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-sm text-muted-foreground">
                            {entries.total} journal entries · Server page {entries.current_page} of {entries.last_page}
                        </p>
                        {entries.last_page > 1 && (
                            <nav aria-label="Journal pages" className="flex flex-wrap gap-1">
                                {entries.links.map((link, index) => (
                                    <Button
                                        key={index}
                                        type="button"
                                        size="sm"
                                        variant={link.active ? "secondary" : "outline"}
                                        disabled={!link.url}
                                        aria-current={link.active ? "page" : undefined}
                                        onClick={() => link.url && router.get(link.url)}
                                    >
                                        <span dangerouslySetInnerHTML={{ __html: link.label }} />
                                    </Button>
                                ))}
                            </nav>
                        )}
                    </div>
                </div>
            </div>
        </DashboardLayout>
    )
}
