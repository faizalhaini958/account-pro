import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { useState } from "react"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { ArrowLeft, Printer } from "lucide-react"
import { formatCurrency, formatDate } from "@/lib/format"

interface StatementLine {
    id: number
    date: string
    number: string | null
    reference: string | null
    description: string | null
    deposit: number
    withdrawal: number
    balance: number
}

interface Props {
    bankAccount: {
        id: number
        name: string
        bank_name?: string | null
        account_number?: string | null
        chart_of_account?: { code: string; name: string } | null
    }
    summary: {
        period: { start: string; end: string }
        opening_balance: number
        total_deposits: number
        total_withdrawals: number
        closing_balance: number
        transaction_count: number
        lines: StatementLine[]
    }
    filters: { start_date: string; end_date: string }
}

export default function Statement({ bankAccount, summary, filters }: Props) {
    const { t } = useTranslation()
    const [startDate, setStartDate] = useState(filters.start_date)
    const [endDate, setEndDate] = useState(filters.end_date)

    const applyFilter = (e: React.FormEvent) => {
        e.preventDefault()
        router.get(
            route('accounting.bank-accounts.statement', bankAccount.id),
            { start_date: startDate, end_date: endDate },
            { preserveState: true, preserveScroll: true },
        )
    }

    const cards = [
        { label: t('bankStatement.opening'), value: summary.opening_balance },
        { label: t('bankStatement.deposits'), value: summary.total_deposits, className: 'text-green-600' },
        { label: t('bankStatement.withdrawals'), value: summary.total_withdrawals, className: 'text-red-600' },
        { label: t('bankStatement.closing'), value: summary.closing_balance },
    ]

    return (
        <DashboardLayout header={t('bankStatement.title')}>
            <Head title={`${t('bankStatement.title')} - ${bankAccount.name}`} />

            <div className="p-6 space-y-6 print:p-0">
                <div className="flex flex-wrap items-center justify-between gap-4 print:hidden">
                    <Button variant="ghost" asChild className="pl-0">
                        <Link href={route('accounting.bank-accounts.index')}>
                            <ArrowLeft className="mr-2 h-4 w-4" /> {t('bankStatement.back')}
                        </Link>
                    </Button>
                    <Button variant="outline" onClick={() => window.print()}>
                        <Printer className="mr-2 h-4 w-4" /> {t('bankStatement.print')}
                    </Button>
                </div>

                <div>
                    <h2 className="text-2xl font-bold">{bankAccount.name}</h2>
                    <p className="text-muted-foreground">
                        {[bankAccount.bank_name, bankAccount.account_number].filter(Boolean).join(' · ')}
                        {bankAccount.chart_of_account && ` · ${bankAccount.chart_of_account.code} ${bankAccount.chart_of_account.name}`}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {t('bankStatement.period')}: {formatDate(summary.period.start)} – {formatDate(summary.period.end)}
                    </p>
                </div>

                <form onSubmit={applyFilter} className="flex flex-wrap items-end gap-4 print:hidden">
                    <div className="space-y-1">
                        <Label htmlFor="start_date">{t('bankStatement.from')}</Label>
                        <Input id="start_date" type="date" value={startDate} onChange={e => setStartDate(e.target.value)} />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="end_date">{t('bankStatement.to')}</Label>
                        <Input id="end_date" type="date" value={endDate} onChange={e => setEndDate(e.target.value)} />
                    </div>
                    <Button type="submit">{t('bankStatement.apply')}</Button>
                </form>

                <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    {cards.map(card => (
                        <Card key={card.label}>
                            <CardHeader className="pb-2">
                                <CardDescription>{card.label}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <div className={`text-2xl font-bold ${card.className ?? ''}`}>{formatCurrency(card.value)}</div>
                            </CardContent>
                        </Card>
                    ))}
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('bankStatement.transactions')} ({summary.transaction_count})</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('bankStatement.date')}</TableHead>
                                    <TableHead>{t('bankStatement.entry')}</TableHead>
                                    <TableHead>{t('bankStatement.description')}</TableHead>
                                    <TableHead className="text-right">{t('bankStatement.deposit')}</TableHead>
                                    <TableHead className="text-right">{t('bankStatement.withdrawal')}</TableHead>
                                    <TableHead className="text-right">{t('bankStatement.balance')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                <TableRow className="bg-muted/50">
                                    <TableCell colSpan={5} className="font-medium">{t('bankStatement.opening')}</TableCell>
                                    <TableCell className="text-right font-medium">{formatCurrency(summary.opening_balance)}</TableCell>
                                </TableRow>
                                {summary.lines.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={6} className="text-center text-muted-foreground">
                                            {t('bankStatement.empty')}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    summary.lines.map(line => (
                                        <TableRow key={line.id}>
                                            <TableCell className="whitespace-nowrap">{formatDate(line.date)}</TableCell>
                                            <TableCell className="whitespace-nowrap">
                                                {line.number ?? '-'}
                                                {line.reference && <div className="text-xs text-muted-foreground">{line.reference}</div>}
                                            </TableCell>
                                            <TableCell>{line.description ?? '-'}</TableCell>
                                            <TableCell className="text-right">{line.deposit ? formatCurrency(line.deposit) : ''}</TableCell>
                                            <TableCell className="text-right">{line.withdrawal ? formatCurrency(line.withdrawal) : ''}</TableCell>
                                            <TableCell className="text-right">{formatCurrency(line.balance)}</TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                            <TableFooter>
                                <TableRow>
                                    <TableCell colSpan={3} className="font-bold">{t('bankStatement.closing')}</TableCell>
                                    <TableCell className="text-right font-bold">{formatCurrency(summary.total_deposits)}</TableCell>
                                    <TableCell className="text-right font-bold">{formatCurrency(summary.total_withdrawals)}</TableCell>
                                    <TableCell className="text-right font-bold">{formatCurrency(summary.closing_balance)}</TableCell>
                                </TableRow>
                            </TableFooter>
                        </Table>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
