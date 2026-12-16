import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head } from "@inertiajs/react"
import { useState } from "react"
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
    category_id: number | null
    category_name: string | null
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
    const [selectedCategory, setSelectedCategory] = useState<string>('all')
    const groups = Object.values(report.products.reduce<Record<string, { id: string; name: string; products: number; quantity: number; value: number }>>((acc, product) => {
        const id = product.category_name == null ? 'uncategorized' : String(product.category_id)
        const group = acc[id] ??= { id, name: product.category_name || t('inventoryValuation.uncategorized'), products: 0, quantity: 0, value: 0 }
        group.products += 1
        group.quantity += Number(product.quantity)
        group.value += Number(product.total_value)
        return acc
    }, {})).sort((a, b) => a.name.localeCompare(b.name))
    const visibleProducts = report.products.filter((product) => selectedCategory === 'all' || (product.category_name == null ? 'uncategorized' : String(product.category_id)) === selectedCategory)
    const visibleValue = visibleProducts.reduce((sum, product) => sum + Number(product.total_value), 0)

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
                        <CardTitle>{t('inventoryValuation.byCategory')}</CardTitle>
                        <CardDescription>{t('inventoryValuation.categoryNote')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader><TableRow>
                                <TableHead>{t('inventoryValuation.category')}</TableHead>
                                <TableHead className="text-right">{t('inventoryValuation.products')}</TableHead>
                                <TableHead className="text-right">{t('inventoryValuation.qty')}</TableHead>
                                <TableHead className="text-right">{t('inventoryValuation.total')}</TableHead>
                            </TableRow></TableHeader>
                            <TableBody>
                                {groups.length === 0 && <TableRow><TableCell colSpan={4} className="text-center text-muted-foreground">{t('inventoryValuation.empty')}</TableCell></TableRow>}
                                {groups.map((group) => <TableRow key={group.id} className={selectedCategory === group.id ? 'bg-muted/60' : ''}>
                                    <TableCell><button type="button" className="font-medium text-primary hover:underline" onClick={() => setSelectedCategory(selectedCategory === group.id ? 'all' : group.id)}>{group.name}</button></TableCell>
                                    <TableCell className="text-right">{group.products}</TableCell>
                                    <TableCell className="text-right">{formatQty(group.quantity)}</TableCell>
                                    <TableCell className="text-right">{formatCurrency(group.value)}</TableCell>
                                </TableRow>)}
                            </TableBody>
                            <TableFooter><TableRow>
                                <TableCell className="font-bold">{t('inventoryValuation.total')}</TableCell>
                                <TableCell className="text-right font-bold">{report.products.length}</TableCell>
                                <TableCell className="text-right font-bold">{formatQty(report.total_quantity)}</TableCell>
                                <TableCell className="text-right font-bold">{formatCurrency(report.total_value)}</TableCell>
                            </TableRow></TableFooter>
                        </Table>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('inventoryValuation.byProduct')}</CardTitle>
                        <CardDescription>{t('inventoryValuation.note')}{selectedCategory !== 'all' && <> · {groups.find((group) => group.id === selectedCategory)?.name} <button type="button" className="ml-2 text-primary underline" onClick={() => setSelectedCategory('all')}>{t('inventoryValuation.showAll')}</button></>}</CardDescription>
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
                                {visibleProducts.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={5} className="text-center text-muted-foreground">
                                            {t('inventoryValuation.empty')}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    visibleProducts.map((p) => (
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
                                    <TableCell colSpan={2} className="font-bold">{t('inventoryValuation.total')}</TableCell>
                                    <TableCell className="text-right font-bold">{formatQty(visibleProducts.reduce((sum, product) => sum + Number(product.quantity), 0))}</TableCell>
                                    <TableCell />
                                    <TableCell className="text-right font-bold">{formatCurrency(visibleValue)}</TableCell>
                                </TableRow>
                            </TableFooter>
                        </Table>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
