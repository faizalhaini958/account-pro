import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Button } from "@/Components/ui/button"
import { Download } from "lucide-react"
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { formatCurrency } from "@/lib/format"

interface ProductValuation {
    product_id: number
    product_name: string
    sku: string | null
    quantity: number
    average_cost: number
    total_value: number
}

interface Props {
    report: {
        total_quantity: number
        total_value: number
        products: ProductValuation[]
    }
}

const formatQty = (n: number) => new Intl.NumberFormat('en-MY', { maximumFractionDigits: 4 }).format(Number(n) || 0)

export default function InventoryValuation({ report }: Props) {
    const { t } = useTranslation()

    return (
        <DashboardLayout header={t('reports.inventoryValuation')}>
            <Head title={t('reports.inventoryValuation')} />

            <div className="p-6 space-y-6">
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription>{t('inventoryValuation.products')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{report.products.length}</div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription>{t('inventoryValuation.quantity')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatQty(report.total_quantity)}</div>
                        </CardContent>
                    </Card>
                    <Card className="bg-primary text-primary-foreground">
                        <CardHeader className="pb-2">
                            <CardDescription className="text-primary-foreground/80">{t('inventoryValuation.value')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(report.total_value)}</div>
                        </CardContent>
                    </Card>
                </div>

                <div className="flex gap-2">
                    <Button variant="outline" onClick={() => { window.location.href = route('reports.inventory-valuation', { format: 'csv' }) }}>
                        <Download className="mr-2 h-4 w-4" /> {t('reports.exportCsv')}
                    </Button>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('inventoryValuation.byProduct')}</CardTitle>
                        <CardDescription>{t('inventoryValuation.note')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('inventoryValuation.product')}</TableHead>
                                    <TableHead>SKU</TableHead>
                                    <TableHead className="text-right">{t('inventoryValuation.qty')}</TableHead>
                                    <TableHead className="text-right">{t('inventoryValuation.avgCost')}</TableHead>
                                    <TableHead className="text-right">{t('inventoryValuation.total')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {report.products.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={5} className="text-center text-muted-foreground">
                                            {t('inventoryValuation.empty')}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    report.products.map((p) => (
                                        <TableRow key={p.product_id}>
                                            <TableCell className="font-medium">{p.product_name}</TableCell>
                                            <TableCell>{p.sku ?? '-'}</TableCell>
                                            <TableCell className="text-right">{formatQty(p.quantity)}</TableCell>
                                            <TableCell className="text-right">{formatCurrency(p.average_cost)}</TableCell>
                                            <TableCell className="text-right">{formatCurrency(p.total_value)}</TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                            <TableFooter>
                                <TableRow>
                                    <TableCell colSpan={4} className="font-bold">{t('inventoryValuation.total')}</TableCell>
                                    <TableCell className="text-right font-bold">{formatCurrency(report.total_value)}</TableCell>
                                </TableRow>
                            </TableFooter>
                        </Table>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
