import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { DataTable } from "@/Components/ui/data-table"
import { columns, Asset } from "./columns"
import { Button } from "@/Components/ui/button"
import { Plus, Download, TrendingDown, Building, DollarSign, Package } from "lucide-react"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Input } from "@/Components/ui/input"
import { formatCurrency } from "@/lib/format"
import { useState } from "react"
import { usePermissions } from "@/hooks/use-permissions"

interface Props {
    assets: {
        data: Asset[]
        links: any
        meta: any
    }
    categories: { id: number; name: string; code: string }[]
    locations: { id: number; name: string; code: string }[]
    statistics: {
        total_assets: number
        total_value: number
        total_book_value: number
        total_depreciation: number
        active_count: number
        disposed_count: number
    }
    filters: {
        status?: string
        category_id?: string
        location_id?: string
        search?: string
    }
}

export default function Index({ assets, categories, locations, statistics, filters }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [search, setSearch] = useState(filters.search || "")

    const handleFilter = (key: string, value: string) => {
        router.get(route('assets.index'), {
            ...filters,
            [key]: value === 'all' ? undefined : value,
        }, { preserveState: true })
    }

    const handleSearch = (e: React.FormEvent) => {
        e.preventDefault()
        router.get(route('assets.index'), {
            ...filters,
            search: search || undefined,
        }, { preserveState: true })
    }

    const handleBulkDelete = (selectedAssets: Asset[]) => {
        if (confirm(t('assets.bulkDeleteConfirm', { count: selectedAssets.length }))) {
            const ids = selectedAssets.map(a => a.id)
            router.delete(route('assets.destroy', ids[0]), {
                data: { ids },
                preserveScroll: true,
            })
        }
    }

    return (
        <DashboardLayout header={t('assets.title')}>
            <Head title={t('assets.title')} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                {/* Header */}
                <div className="flex items-center justify-between space-y-2">
                    <h2 className="text-3xl font-bold tracking-tight">{t('assets.title')}</h2>
                    <div className="flex items-center space-x-2">
                        {can('assets.create') && (
                        <Button asChild>
                            <Link href={route('assets.create')}>
                                <Plus className="mr-2 h-4 w-4" />
                                {t('assets.new')}
                            </Link>
                        </Button>
                        )}
                    </div>
                </div>

                {/* Statistics Cards */}
                <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.totalAssets')}</CardTitle>
                            <Package className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{statistics.total_assets}</div>
                            <p className="text-xs text-muted-foreground">
                                {statistics.active_count} {t('assets.active')}
                            </p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.totalCost')}</CardTitle>
                            <DollarSign className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(statistics.total_value)}</div>
                            <p className="text-xs text-muted-foreground">{t('assets.purchaseCost')}</p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.bookValue')}</CardTitle>
                            <Building className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(statistics.total_book_value)}</div>
                            <p className="text-xs text-muted-foreground">{t('assets.currentValue')}</p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.accumulatedDepreciation')}</CardTitle>
                            <TrendingDown className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(statistics.total_depreciation)}</div>
                            <p className="text-xs text-muted-foreground">{t('assets.totalDepreciated')}</p>
                        </CardContent>
                    </Card>
                </div>

                {/* Filters */}
                <div className="flex flex-wrap gap-4">
                    <form onSubmit={handleSearch} className="flex gap-2">
                        <Input
                            placeholder={t('assets.searchPlaceholder')}
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            className="w-64"
                        />
                        <Button type="submit" variant="secondary">{t('common.search')}</Button>
                    </form>
                    <Select value={filters.status || 'all'} onValueChange={(val) => handleFilter('status', val)}>
                        <SelectTrigger className="w-40">
                            <SelectValue placeholder={t('assets.filterByStatus')} />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">{t('common.all')}</SelectItem>
                            <SelectItem value="active">{t('assets.status.active')}</SelectItem>
                            <SelectItem value="inactive">{t('assets.status.inactive')}</SelectItem>
                            <SelectItem value="disposed">{t('assets.status.disposed')}</SelectItem>
                            <SelectItem value="sold">{t('assets.status.sold')}</SelectItem>
                            <SelectItem value="fully_depreciated">{t('assets.status.fullyDepreciated')}</SelectItem>
                        </SelectContent>
                    </Select>
                    <Select value={filters.category_id || 'all'} onValueChange={(val) => handleFilter('category_id', val)}>
                        <SelectTrigger className="w-48">
                            <SelectValue placeholder={t('assets.filterByCategory')} />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">{t('common.allCategories')}</SelectItem>
                            {categories.map((cat) => (
                                <SelectItem key={cat.id} value={cat.id.toString()}>
                                    {cat.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Select value={filters.location_id || 'all'} onValueChange={(val) => handleFilter('location_id', val)}>
                        <SelectTrigger className="w-48">
                            <SelectValue placeholder={t('assets.filterByLocation')} />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">{t('common.allLocations')}</SelectItem>
                            {locations.map((loc) => (
                                <SelectItem key={loc.id} value={loc.id.toString()}>
                                    {loc.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                {/* Data Table */}
                <DataTable
                    columns={columns}
                    data={assets.data}
                    onBulkDelete={can('assets.delete') ? handleBulkDelete : undefined}
                />
            </div>
        </DashboardLayout>
    )
}
