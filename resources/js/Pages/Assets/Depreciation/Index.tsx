import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { Badge } from "@/Components/ui/badge"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Calculator, CheckCircle, Clock, Play, FileText } from "lucide-react"
import { formatCurrency } from "@/lib/format"
import { useState } from "react"
import { usePermissions } from "@/hooks/use-permissions"

interface DepreciationRecord {
    id: number
    depreciation_date: string
    opening_book_value: number
    depreciation_amount: number
    accumulated_depreciation: number
    closing_book_value: number
    status: 'draft' | 'posted' | 'reversed'
    asset: {
        id: number
        asset_code: string
        name: string
    }
}

interface DepreciableAsset {
    id: number
    asset_code: string
    name: string
    purchase_cost: number
    current_book_value: number
    has_depreciation: boolean
    monthly_depreciation: number
    category?: { id: number; name: string }
}

interface Props {
    depreciations: DepreciationRecord[]
    depreciableAssets: DepreciableAsset[]
    summary: {
        total_assets: number
        processed: number
        pending: number
        total_depreciation: number
        draft_count: number
        posted_count: number
    }
    currentPeriod: {
        year: number
        month: number
    }
}

const months = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December'
]

export default function Index({ depreciations, depreciableAssets, summary, currentPeriod }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [year, setYear] = useState(currentPeriod.year.toString())
    const [month, setMonth] = useState(currentPeriod.month.toString())

    const { post, processing } = useForm({})

    const handlePeriodChange = () => {
        router.get(route('assets.depreciation.index'), {
            year: parseInt(year),
            month: parseInt(month),
        }, { preserveState: true })
    }

    const handleCalculate = () => {
        router.post(route('assets.depreciation.calculate'), {
            year: parseInt(year),
            month: parseInt(month),
        })
    }

    const handlePost = () => {
        if (confirm(t('assets.postDepreciationConfirm'))) {
            router.post(route('assets.depreciation.post'), {
                year: parseInt(year),
                month: parseInt(month),
            })
        }
    }

    const years = Array.from({ length: 10 }, (_, i) => new Date().getFullYear() - 5 + i)

    return (
        <DashboardLayout header={t('assets.depreciation')}>
            <Head title={t('assets.depreciation')} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                {/* Header */}
                <div className="flex items-center justify-between">
                    <div>
                        <h2 className="text-3xl font-bold tracking-tight">{t('assets.depreciation')}</h2>
                        <p className="text-muted-foreground">{t('assets.depreciationPageDesc')}</p>
                    </div>
                </div>

                {/* Period Selection */}
                <Card>
                    <CardHeader>
                        <CardTitle>{t('assets.selectPeriod')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="flex flex-wrap gap-4 items-end">
                            <div>
                                <Label>{t('assets.year')}</Label>
                                <Select value={year} onValueChange={setYear}>
                                    <SelectTrigger className="w-32">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {years.map((y) => (
                                            <SelectItem key={y} value={y.toString()}>{y}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div>
                                <Label>{t('assets.month')}</Label>
                                <Select value={month} onValueChange={setMonth}>
                                    <SelectTrigger className="w-40">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {months.map((m, i) => (
                                            <SelectItem key={i} value={(i + 1).toString()}>{m}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <Button variant="secondary" onClick={handlePeriodChange}>
                                {t('assets.loadPeriod')}
                            </Button>
                            <div className="flex-1" />
                            {can('assets.create') && (
                            <Button onClick={handleCalculate} disabled={processing}>
                                <Calculator className="mr-2 h-4 w-4" />
                                {t('assets.calculateDepreciation')}
                            </Button>
                            )}
                            {summary.draft_count > 0 && can('assets.approve') && (
                                <Button variant="default" onClick={handlePost} disabled={processing}>
                                    <CheckCircle className="mr-2 h-4 w-4" />
                                    {t('assets.postToGL')}
                                </Button>
                            )}
                        </div>
                    </CardContent>
                </Card>

                {/* Summary Cards */}
                <div className="grid gap-4 md:grid-cols-4">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.depreciableAssets')}</CardTitle>
                            <FileText className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{summary.total_assets}</div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.processed')}</CardTitle>
                            <CheckCircle className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{summary.processed}</div>
                            <p className="text-xs text-muted-foreground">
                                {summary.posted_count} {t('assets.posted')}, {summary.draft_count} {t('assets.draft')}
                            </p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.pending')}</CardTitle>
                            <Clock className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{summary.pending}</div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.totalDepreciationAmount')}</CardTitle>
                            <Play className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(summary.total_depreciation)}</div>
                        </CardContent>
                    </Card>
                </div>

                {/* Depreciation Records */}
                {depreciations.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('assets.depreciationRecords')}</CardTitle>
                            <CardDescription>
                                {t('assets.forPeriod')} {months[parseInt(month) - 1]} {year}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="p-0">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('assets.assetCode')}</TableHead>
                                        <TableHead>{t('assets.name')}</TableHead>
                                        <TableHead className="text-right">{t('assets.openingValue')}</TableHead>
                                        <TableHead className="text-right">{t('assets.depreciationAmount')}</TableHead>
                                        <TableHead className="text-right">{t('assets.accumulated')}</TableHead>
                                        <TableHead className="text-right">{t('assets.closingValue')}</TableHead>
                                        <TableHead>{t('common.status')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {depreciations.map((dep) => (
                                        <TableRow key={dep.id}>
                                            <TableCell className="font-medium">{dep.asset.asset_code}</TableCell>
                                            <TableCell>{dep.asset.name}</TableCell>
                                            <TableCell className="text-right">{formatCurrency(dep.opening_book_value)}</TableCell>
                                            <TableCell className="text-right font-medium text-red-600">
                                                -{formatCurrency(dep.depreciation_amount)}
                                            </TableCell>
                                            <TableCell className="text-right">{formatCurrency(dep.accumulated_depreciation)}</TableCell>
                                            <TableCell className="text-right">{formatCurrency(dep.closing_book_value)}</TableCell>
                                            <TableCell>
                                                <Badge variant={dep.status === 'posted' ? 'default' : 'secondary'}>
                                                    {dep.status === 'posted' ? t('assets.posted') : t('assets.draft')}
                                                </Badge>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>
                )}

                {/* Depreciable Assets (if no depreciation records for period) */}
                {depreciations.length === 0 && depreciableAssets.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('assets.assetsToDepreciate')}</CardTitle>
                            <CardDescription>{t('assets.assetsToDepreciateDesc')}</CardDescription>
                        </CardHeader>
                        <CardContent className="p-0">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('assets.assetCode')}</TableHead>
                                        <TableHead>{t('assets.name')}</TableHead>
                                        <TableHead>{t('assets.category')}</TableHead>
                                        <TableHead className="text-right">{t('assets.purchaseCost')}</TableHead>
                                        <TableHead className="text-right">{t('assets.bookValue')}</TableHead>
                                        <TableHead className="text-right">{t('assets.monthlyDepreciation')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {depreciableAssets.map((asset) => (
                                        <TableRow key={asset.id}>
                                            <TableCell className="font-medium">{asset.asset_code}</TableCell>
                                            <TableCell>{asset.name}</TableCell>
                                            <TableCell>{asset.category?.name || '-'}</TableCell>
                                            <TableCell className="text-right">{formatCurrency(asset.purchase_cost)}</TableCell>
                                            <TableCell className="text-right">{formatCurrency(asset.current_book_value)}</TableCell>
                                            <TableCell className="text-right text-muted-foreground">
                                                {formatCurrency(asset.monthly_depreciation)}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>
                )}

                {depreciations.length === 0 && depreciableAssets.length === 0 && (
                    <Card>
                        <CardContent className="py-12 text-center text-muted-foreground">
                            <Calculator className="mx-auto h-12 w-12 mb-4 opacity-50" />
                            <h3 className="text-lg font-medium mb-2">{t('assets.noDepreciableAssets')}</h3>
                            <p>{t('assets.noDepreciableAssetsDesc')}</p>
                        </CardContent>
                    </Card>
                )}
            </div>
        </DashboardLayout>
    )
}
