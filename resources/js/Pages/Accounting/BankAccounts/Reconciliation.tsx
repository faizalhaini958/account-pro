import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Checkbox } from "@/Components/ui/checkbox"
import { Badge } from "@/Components/ui/badge"
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from "@/Components/ui/table"
import { ArrowLeft, CheckCircle2, XCircle } from "lucide-react"
import { formatCurrency, formatDate } from "@/lib/format"
import { usePermissions } from "@/hooks/use-permissions"

interface BankAccount {
    id: number
    name: string
    account_number: string
    bank_name: string
    chart_of_account: {
        code: string
        name: string
    }
}

interface Line {
    id: number
    date: string
    number: string
    reference: string | null
    description: string | null
    debit: number
    credit: number
    amount: number
    reconciled: boolean
}

interface HistoryRow {
    id: number
    statement_date: string
    statement_balance: number
    completed_at: string | null
    completed_by: string | null
}

interface Worksheet {
    draft: { id: number; statement_date: string; statement_balance: number } | null
    statement_date: string
    previously_cleared: number
    book_balance: number
    last_reconciled_date: string | null
    transactions: Line[]
    history: HistoryRow[]
}

interface ReconciliationProps {
    bankAccount: BankAccount
    worksheet: Worksheet
}

const cents = (n: number) => Math.round(n * 100)

export default function Reconciliation({ bankAccount, worksheet }: ReconciliationProps) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const canEdit = can('accounting.edit')

    const { data, setData, transform, post, processing, errors } = useForm({
        statement_date: worksheet.statement_date,
        statement_balance: worksheet.draft ? String(worksheet.draft.statement_balance) : '',
        line_ids: worksheet.transactions.filter((l) => l.reconciled).map((l) => l.id),
        complete: false,
    })

    const ticked = new Set(data.line_ids)
    const toggle = (id: number) =>
        setData('line_ids', ticked.has(id) ? data.line_ids.filter((x) => x !== id) : [...data.line_ids, id])

    // Only lines on or before the statement date can be cleared by it.
    const eligible = worksheet.transactions.filter((l) => l.date <= data.statement_date)
    const clearedNowCents = worksheet.transactions
        .filter((l) => ticked.has(l.id))
        .reduce((sum, l) => sum + cents(l.amount), 0)
    const clearedCents = cents(worksheet.previously_cleared) + clearedNowCents
    const statementCents = data.statement_balance === '' ? null : cents(parseFloat(data.statement_balance) || 0)
    const differenceCents = statementCents === null ? null : statementCents - clearedCents
    const balanced = differenceCents === 0

    const submit = (complete: boolean) => {
        transform((d) => ({
            ...d,
            // Lines dated after a changed statement date are dropped, not rejected.
            line_ids: d.line_ids.filter((id) => eligible.some((l) => l.id === id)),
            complete,
        }))
        post(route('accounting.bank-accounts.reconciliation.save', bankAccount.id), { preserveScroll: true })
    }

    const loadDate = () =>
        router.get(route('accounting.bank-accounts.reconciliation', bankAccount.id), {
            statement_date: data.statement_date,
        })

    const discard = () => {
        if (confirm(t('reconciliation.discardConfirm'))) {
            router.delete(route('accounting.bank-accounts.reconciliation.discard', bankAccount.id))
        }
    }

    const reopen = () => {
        if (confirm(t('reconciliation.reopenConfirm'))) {
            router.post(route('accounting.bank-accounts.reconciliation.reopen', bankAccount.id))
        }
    }

    const formError = errors.statement_date || errors.statement_balance || errors.line_ids
        || (errors as Record<string, string>).reconciliation

    return (
        <DashboardLayout header={t('accounting.reconciliation')}>
            <Head title={t('accounting.reconciliation')} />

            <div className="p-6 space-y-6">
                <div className="flex items-center gap-4">
                    <Button variant="ghost" size="icon" asChild>
                        <Link href={route('accounting.bank-accounts.index')} aria-label={t('bankAccounts.back')}>
                            <ArrowLeft className="h-4 w-4" />
                        </Link>
                    </Button>
                    <div>
                        <h2 className="text-2xl font-bold tracking-tight">{bankAccount.name}</h2>
                        <p className="text-muted-foreground">
                            {bankAccount.bank_name} · {bankAccount.account_number} · {bankAccount.chart_of_account?.code} {bankAccount.chart_of_account?.name}
                        </p>
                    </div>
                    {worksheet.draft && <Badge variant="secondary">{t('reconciliation.inProgress')}</Badge>}
                </div>

                {/* Statement */}
                <Card>
                    <CardHeader>
                        <CardTitle>{t('reconciliation.statement')}</CardTitle>
                        <CardDescription>
                            {t('reconciliation.statementDesc')}
                            {worksheet.last_reconciled_date && (
                                <> {t('reconciliation.lastReconciled', { date: formatDate(worksheet.last_reconciled_date) })}.</>
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <div className="flex flex-wrap gap-4 items-end">
                            <div>
                                <Label htmlFor="statement_date">{t('reconciliation.statementDate')}</Label>
                                <Input
                                    id="statement_date"
                                    type="date"
                                    value={data.statement_date}
                                    onChange={(e) => setData('statement_date', e.target.value)}
                                />
                            </div>
                            <Button variant="outline" onClick={loadDate}>{t('reconciliation.load')}</Button>
                            <div>
                                <Label htmlFor="statement_balance">{t('reconciliation.statementBalance')}</Label>
                                <Input
                                    id="statement_balance"
                                    type="number"
                                    step="0.01"
                                    value={data.statement_balance}
                                    onChange={(e) => setData('statement_balance', e.target.value)}
                                    placeholder="0.00"
                                    disabled={!canEdit}
                                />
                            </div>
                        </div>
                        {formError && <p className="text-sm text-red-600 mt-3">{formError}</p>}
                    </CardContent>
                </Card>

                {/* Summary */}
                <div className="grid grid-cols-1 md:grid-cols-5 gap-4">
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription>{t('reconciliation.previouslyCleared')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="text-xl font-bold">{formatCurrency(worksheet.previously_cleared)}</div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription>{t('reconciliation.clearedNow')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="text-xl font-bold">{formatCurrency(clearedNowCents / 100)}</div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription>{t('reconciliation.clearedBalance')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="text-xl font-bold">{formatCurrency(clearedCents / 100)}</div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription>{t('reconciliation.difference')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            {differenceCents === null ? (
                                <div className="text-xl font-bold text-muted-foreground">-</div>
                            ) : (
                                <div className={`text-xl font-bold ${balanced ? 'text-green-600' : 'text-red-600'}`}>
                                    {formatCurrency(differenceCents / 100)}
                                </div>
                            )}
                            {differenceCents !== null && (
                                <div className={`flex items-center gap-1 text-sm mt-1 ${balanced ? 'text-green-600' : 'text-red-600'}`}>
                                    {balanced ? <CheckCircle2 className="h-4 w-4" /> : <XCircle className="h-4 w-4" />}
                                    {balanced ? t('reconciliation.balanced') : t('reconciliation.notBalanced')}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription>{t('reconciliation.bookBalance')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="text-xl font-bold">{formatCurrency(worksheet.book_balance)}</div>
                        </CardContent>
                    </Card>
                </div>

                {/* Lines */}
                <Card>
                    <CardHeader className="flex flex-row items-start justify-between space-y-0">
                        <div>
                            <CardTitle>{t('reconciliation.lines')}</CardTitle>
                            <CardDescription>{t('reconciliation.linesDesc')}</CardDescription>
                        </div>
                        {canEdit && eligible.length > 0 && (
                            <div className="flex gap-2">
                                <Button variant="outline" size="sm" onClick={() => setData('line_ids', eligible.map((l) => l.id))}>
                                    {t('reconciliation.tickAll')}
                                </Button>
                                <Button variant="outline" size="sm" onClick={() => setData('line_ids', [])}>
                                    {t('reconciliation.untickAll')}
                                </Button>
                            </div>
                        )}
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-12"></TableHead>
                                    <TableHead>{t('common.date')}</TableHead>
                                    <TableHead>{t('reconciliation.number')}</TableHead>
                                    <TableHead>{t('reconciliation.reference')}</TableHead>
                                    <TableHead>{t('common.description')}</TableHead>
                                    <TableHead className="text-right">{t('reconciliation.deposit')}</TableHead>
                                    <TableHead className="text-right">{t('reconciliation.withdrawal')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {worksheet.transactions.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={7} className="text-center text-muted-foreground py-6">
                                            {t('reconciliation.noLines')}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {worksheet.transactions.map((line) => {
                                    const afterDate = line.date > data.statement_date
                                    return (
                                        <TableRow key={line.id} className={afterDate ? 'opacity-50' : undefined}>
                                            <TableCell>
                                                <Checkbox
                                                    checked={ticked.has(line.id) && !afterDate}
                                                    disabled={!canEdit || afterDate}
                                                    onCheckedChange={() => toggle(line.id)}
                                                    aria-label={line.number}
                                                />
                                            </TableCell>
                                            <TableCell>{formatDate(line.date)}</TableCell>
                                            <TableCell>{line.number}</TableCell>
                                            <TableCell>{line.reference ?? '-'}</TableCell>
                                            <TableCell>{line.description ?? '-'}</TableCell>
                                            <TableCell className="text-right">
                                                {line.debit > 0 ? formatCurrency(line.debit) : '-'}
                                            </TableCell>
                                            <TableCell className="text-right">
                                                {line.credit > 0 ? formatCurrency(line.credit) : '-'}
                                            </TableCell>
                                        </TableRow>
                                    )
                                })}
                            </TableBody>
                        </Table>

                        {canEdit && (
                            <div className="flex flex-wrap items-center justify-end gap-2 mt-4">
                                {worksheet.draft && (
                                    <Button variant="ghost" onClick={discard} disabled={processing}>
                                        {t('reconciliation.discard')}
                                    </Button>
                                )}
                                <Button
                                    variant="outline"
                                    onClick={() => submit(false)}
                                    disabled={processing || statementCents === null}
                                >
                                    {t('reconciliation.saveProgress')}
                                </Button>
                                <Button
                                    onClick={() => submit(true)}
                                    disabled={processing || !balanced}
                                    title={balanced ? undefined : t('reconciliation.finishHint')}
                                >
                                    {t('reconciliation.finish')}
                                </Button>
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* History */}
                <Card>
                    <CardHeader className="flex flex-row items-start justify-between space-y-0">
                        <CardTitle>{t('reconciliation.history')}</CardTitle>
                        {canEdit && worksheet.history.length > 0 && !worksheet.draft && (
                            <Button variant="outline" size="sm" onClick={reopen}>
                                {t('reconciliation.reopen')}
                            </Button>
                        )}
                    </CardHeader>
                    <CardContent>
                        {worksheet.history.length === 0 ? (
                            <p className="text-sm text-muted-foreground">{t('reconciliation.noHistory')}</p>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('reconciliation.statementDate')}</TableHead>
                                        <TableHead className="text-right">{t('reconciliation.statementBalance')}</TableHead>
                                        <TableHead>{t('reconciliation.completedBy')}</TableHead>
                                        <TableHead>{t('reconciliation.completedAt')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {worksheet.history.map((row) => (
                                        <TableRow key={row.id}>
                                            <TableCell>{formatDate(row.statement_date)}</TableCell>
                                            <TableCell className="text-right">{formatCurrency(row.statement_balance)}</TableCell>
                                            <TableCell>{row.completed_by ?? '-'}</TableCell>
                                            <TableCell>{row.completed_at ? formatDate(row.completed_at) : '-'}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
