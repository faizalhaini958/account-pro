import { Badge } from "@/Components/ui/badge"
import { Button } from "@/Components/ui/button"
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from "@/Components/ui/dialog"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { formatCurrency } from "@/lib/format"
import { format } from "date-fns"
import { Printer } from "lucide-react"
import { useTranslation } from "react-i18next"
import type { JournalEntry } from "./columns"

interface JournalViewDialogProps {
    entry: JournalEntry | null
    onClose: () => void
}

export function JournalViewDialog({ entry, onClose }: JournalViewDialogProps) {
    const { t } = useTranslation()
    const totalDebit = entry?.lines
        .filter(line => line.type === 'debit')
        .reduce((sum, line) => sum + Number(line.amount), 0) ?? 0
    const totalCredit = entry?.lines
        .filter(line => line.type === 'credit')
        .reduce((sum, line) => sum + Number(line.amount), 0) ?? 0

    return (
        <Dialog open={entry !== null} onOpenChange={open => { if (!open) onClose() }}>
            {entry && (
                <DialogContent className="journal-print max-h-[90vh] max-w-5xl overflow-y-auto">
                    <DialogHeader className="flex flex-col gap-3 pr-8 sm:flex-row sm:items-start sm:justify-between">
                        <div>
                            <DialogTitle>{t('journals.entry')} {entry.number}</DialogTitle>
                            <DialogDescription className="mt-2">
                                {t('journals.date')}: {format(new Date(entry.date), 'dd/MM/yyyy')}
                            </DialogDescription>
                        </div>
                        <Button type="button" variant="outline" size="sm" onClick={() => window.print()}>
                            <Printer className="mr-2 h-4 w-4" />
                            {t('journals.print')}
                        </Button>
                    </DialogHeader>

                    <div className="grid gap-4 rounded-lg border bg-muted/30 p-4 sm:grid-cols-3">
                        <div>
                            <p className="text-sm text-muted-foreground">{t('journals.reference')}</p>
                            <p className="font-medium">{entry.reference_number || '—'}</p>
                        </div>
                        <div>
                            <p className="text-sm text-muted-foreground">{t('common.status')}</p>
                            <Badge variant="outline" className="mt-1 capitalize">{entry.status}</Badge>
                        </div>
                        <div>
                            <p className="text-sm text-muted-foreground">{t('journals.source')}</p>
                            <p className="font-medium">{entry.is_system_generated ? t('journals.systemGenerated') : t('journals.manual')}</p>
                        </div>
                        <div className="sm:col-span-3">
                            <p className="text-sm text-muted-foreground">{t('journals.description')}</p>
                            <p className="whitespace-pre-wrap font-medium">{entry.description || '—'}</p>
                        </div>
                    </div>

                    <div className="space-y-3">
                        <h3 className="font-semibold">{t('journals.transactionLines')}</h3>
                        <div className="overflow-x-auto rounded-lg border">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('journals.accountCode')}</TableHead>
                                        <TableHead>{t('journals.accountName')}</TableHead>
                                        <TableHead>{t('journals.description')}</TableHead>
                                        <TableHead className="text-right">{t('accounting.debit')}</TableHead>
                                        <TableHead className="text-right">{t('accounting.credit')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {entry.lines.map(line => (
                                        <TableRow key={line.id}>
                                            <TableCell className="font-mono">{line.account?.code || '—'}</TableCell>
                                            <TableCell>{line.account?.name || '—'}</TableCell>
                                            <TableCell className="text-muted-foreground">{line.description || '—'}</TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {line.type === 'debit' ? formatCurrency(Number(line.amount)) : '—'}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {line.type === 'credit' ? formatCurrency(Number(line.amount)) : '—'}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    <TableRow className="bg-muted/50 font-semibold">
                                        <TableCell colSpan={3} className="text-right">{t('common.total')}</TableCell>
                                        <TableCell className="text-right tabular-nums">{formatCurrency(totalDebit)}</TableCell>
                                        <TableCell className="text-right tabular-nums">{formatCurrency(totalCredit)}</TableCell>
                                    </TableRow>
                                </TableBody>
                            </Table>
                        </div>
                    </div>
                </DialogContent>
            )}
        </Dialog>
    )
}
