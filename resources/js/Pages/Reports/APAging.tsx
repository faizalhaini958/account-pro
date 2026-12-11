import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Button } from "@/Components/ui/button"
import { Download, FileText } from "lucide-react"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs"
import { formatCurrency } from "@/lib/format"

type Bucket = 'current' | '1_30' | '31_60' | '61_90' | 'over_90'

interface AgingInvoice {
    invoice_number: string
    supplier: string
    date: string
    due_date: string
    amount: number
    days_overdue: number
}

interface Props {
    report: {
        aging: Record<Bucket, AgingInvoice[]>
        totals: Record<Bucket, number>
        grand_total: number
    }
}

const BUCKETS: { key: Bucket; className: string }[] = [
    { key: 'current', className: '' },
    { key: '1_30', className: 'text-yellow-600' },
    { key: '31_60', className: 'text-orange-600' },
    { key: '61_90', className: 'text-red-600' },
    { key: 'over_90', className: 'text-red-800' },
]

export default function APAging({ report }: Props) {
    const { t } = useTranslation()
    const bucketLabel = (key: Bucket) => t(`aging.${key}`)
    const handleExport = (format: 'pdf' | 'csv') => {
        window.location.href = route('reports.ap-aging', { format })
    }

    return (
        <DashboardLayout header={t('reports.apAging')}>
            <Head title={t('reports.apAging')} />

            <div className="p-6 space-y-6">
                <div className="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-6 gap-4">
                    {BUCKETS.map(({ key, className }) => (
                        <Card key={key}>
                            <CardHeader className="pb-2">
                                <CardDescription>{bucketLabel(key)}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <div className={`text-2xl font-bold ${className}`}>{formatCurrency(report.totals[key])}</div>
                            </CardContent>
                        </Card>
                    ))}
                    <Card className="bg-primary text-primary-foreground">
                        <CardHeader className="pb-2">
                            <CardDescription className="text-primary-foreground/80">{t('aging.totalAp')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(report.grand_total)}</div>
                        </CardContent>
                    </Card>
                </div>

                <div className="flex gap-2">
                    <Button variant="outline" onClick={() => handleExport('pdf')}>
                        <FileText className="mr-2 h-4 w-4" /> {t('reports.exportPdf')}
                    </Button>
                    <Button variant="outline" onClick={() => handleExport('csv')}>
                        <Download className="mr-2 h-4 w-4" /> {t('reports.exportCsv')}
                    </Button>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('aging.details')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Tabs defaultValue="current">
                            <TabsList>
                                {BUCKETS.map(({ key }) => (
                                    <TabsTrigger key={key} value={key}>{bucketLabel(key)}</TabsTrigger>
                                ))}
                            </TabsList>
                            {BUCKETS.map(({ key }) => (
                                <TabsContent key={key} value={key}>
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('aging.invoiceNo')}</TableHead>
                                                <TableHead>{t('aging.supplier')}</TableHead>
                                                <TableHead>{t('aging.date')}</TableHead>
                                                <TableHead>{t('aging.dueDate')}</TableHead>
                                                <TableHead className="text-right">{t('aging.outstanding')}</TableHead>
                                                <TableHead className="text-right">{t('aging.daysOverdue')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {report.aging[key].length === 0 ? (
                                                <TableRow>
                                                    <TableCell colSpan={6} className="text-center text-muted-foreground">
                                                        {t('aging.empty')}
                                                    </TableCell>
                                                </TableRow>
                                            ) : (
                                                report.aging[key].map((invoice) => (
                                                    <TableRow key={`${invoice.invoice_number}-${invoice.supplier}`}>
                                                        <TableCell className="font-medium">{invoice.invoice_number}</TableCell>
                                                        <TableCell>{invoice.supplier}</TableCell>
                                                        <TableCell>{invoice.date}</TableCell>
                                                        <TableCell>{invoice.due_date}</TableCell>
                                                        <TableCell className="text-right">{formatCurrency(invoice.amount)}</TableCell>
                                                        <TableCell className="text-right">{invoice.days_overdue}</TableCell>
                                                    </TableRow>
                                                ))
                                            )}
                                        </TableBody>
                                    </Table>
                                </TabsContent>
                            ))}
                        </Tabs>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
