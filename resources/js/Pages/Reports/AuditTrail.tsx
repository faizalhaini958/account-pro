import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, router } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { useState } from "react"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Badge } from "@/Components/ui/badge"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { Download } from "lucide-react"
import { formatCurrency } from "@/lib/format"

interface Activity {
    type: string
    reference: string
    description: string
    user: string
    date: string
    amount: number
    status: string
}

interface Props {
    report: {
        period: { start: string; end: string }
        filter: string
        activities: Activity[]
        total_count: number
        total_amount: number
    }
    filters: { start_date: string; end_date: string; type: string | null }
}

const TYPES = ['journal', 'sales', 'purchase', 'receipt', 'payment'] as const

export default function AuditTrail({ report, filters }: Props) {
    const { t } = useTranslation()
    const [startDate, setStartDate] = useState(filters.start_date)
    const [endDate, setEndDate] = useState(filters.end_date)
    const [type, setType] = useState(filters.type ?? 'all')

    const params = () => ({ start_date: startDate, end_date: endDate, ...(type !== 'all' ? { type } : {}) })

    const applyFilter = (e: React.FormEvent) => {
        e.preventDefault()
        router.get(route('reports.audit-trail'), params(), { preserveState: true, preserveScroll: true })
    }

    return (
        <DashboardLayout header={t('reports.auditTrail')}>
            <Head title={t('reports.auditTrail')} />

            <div className="p-6 space-y-6">
                <form onSubmit={applyFilter} className="flex flex-wrap items-end gap-4">
                    <div className="space-y-1">
                        <Label htmlFor="start_date">{t('bankStatement.from')}</Label>
                        <Input id="start_date" type="date" value={startDate} onChange={e => setStartDate(e.target.value)} />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="end_date">{t('bankStatement.to')}</Label>
                        <Input id="end_date" type="date" value={endDate} onChange={e => setEndDate(e.target.value)} />
                    </div>
                    <div className="space-y-1 min-w-48">
                        <Label>{t('auditTrail.type')}</Label>
                        <Select value={type} onValueChange={setType}>
                            <SelectTrigger><SelectValue /></SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">{t('auditTrail.all')}</SelectItem>
                                {TYPES.map(key => (
                                    <SelectItem key={key} value={key}>{t(`auditTrail.types.${key}`)}</SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <Button type="submit">{t('bankStatement.apply')}</Button>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => { window.location.href = route('reports.audit-trail', { ...params(), format: 'csv' }) }}
                    >
                        <Download className="mr-2 h-4 w-4" /> {t('reports.exportCsv')}
                    </Button>
                </form>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('auditTrail.activities')} ({report.total_count})</CardTitle>
                        <CardDescription>
                            {report.period.start} – {report.period.end} · {t('auditTrail.totalAmount')}: {formatCurrency(report.total_amount)}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('auditTrail.when')}</TableHead>
                                    <TableHead>{t('auditTrail.type')}</TableHead>
                                    <TableHead>{t('auditTrail.reference')}</TableHead>
                                    <TableHead>{t('auditTrail.description')}</TableHead>
                                    <TableHead>{t('auditTrail.user')}</TableHead>
                                    <TableHead className="text-right">{t('auditTrail.amount')}</TableHead>
                                    <TableHead>{t('auditTrail.status')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {report.activities.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={7} className="text-center text-muted-foreground">
                                            {t('auditTrail.empty')}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    report.activities.map((a, i) => (
                                        <TableRow key={`${a.type}-${a.reference}-${i}`}>
                                            <TableCell className="whitespace-nowrap">{a.date}</TableCell>
                                            <TableCell>{a.type}</TableCell>
                                            <TableCell className="font-medium">{a.reference}</TableCell>
                                            <TableCell>{a.description}</TableCell>
                                            <TableCell>{a.user}</TableCell>
                                            <TableCell className="text-right">{formatCurrency(a.amount)}</TableCell>
                                            <TableCell>
                                                <Badge variant={a.status === 'Void' ? 'destructive' : 'outline'}>{a.status}</Badge>
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
