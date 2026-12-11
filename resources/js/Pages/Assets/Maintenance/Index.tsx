import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { Badge } from "@/Components/ui/badge"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Checkbox } from "@/Components/ui/checkbox"
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from "@/Components/ui/dialog"
import { Plus, Pencil, Trash2, MoreHorizontal, Wrench, AlertTriangle } from "lucide-react"
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu"
import { formatCurrency, formatDate } from "@/lib/format"
import { useState } from "react"
import { todayYmd } from "@/lib/date"
import { usePermissions } from "@/hooks/use-permissions"

interface Maintenance {
    id: number
    maintenance_date: string
    maintenance_type: 'preventive' | 'corrective' | 'emergency' | 'upgrade' | 'inspection'
    title: string
    description?: string
    cost: number
    status: 'scheduled' | 'in_progress' | 'completed' | 'cancelled'
    next_maintenance_date?: string
    capitalize_cost: boolean
    asset: {
        id: number
        asset_code: string
        name: string
    }
    supplier?: {
        id: number
        name: string
    }
}

interface Asset {
    id: number
    asset_code: string
    name: string
}

interface Props {
    maintenances: {
        data: Maintenance[]
        links: any
    }
    assets: Asset[]
    overdueCount: number
    filters: {
        asset_id?: string
        status?: string
        maintenance_type?: string
    }
}

const typeColors: Record<string, string> = {
    preventive: 'bg-blue-100 text-blue-800',
    corrective: 'bg-orange-100 text-orange-800',
    emergency: 'bg-red-100 text-red-800',
    upgrade: 'bg-purple-100 text-purple-800',
    inspection: 'bg-green-100 text-green-800',
}

const statusColors: Record<string, string> = {
    scheduled: 'bg-yellow-100 text-yellow-800',
    in_progress: 'bg-blue-100 text-blue-800',
    completed: 'bg-green-100 text-green-800',
    cancelled: 'bg-gray-100 text-gray-800',
}

export default function Index({ maintenances, assets, overdueCount, filters }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [open, setOpen] = useState(false)
    const [editMaintenance, setEditMaintenance] = useState<Maintenance | null>(null)

    const { data, setData, post, patch, processing, errors, reset } = useForm({
        asset_id: '',
        maintenance_date: todayYmd(),
        maintenance_type: 'preventive',
        title: '',
        description: '',
        cost: '',
        supplier_id: '',
        invoice_reference: '',
        next_maintenance_date: '',
        maintenance_interval_days: '',
        status: 'completed',
        performed_by: '',
        capitalize_cost: false,
        notes: '',
    })

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        if (editMaintenance) {
            patch(route('assets.maintenance.update', editMaintenance.id), {
                onSuccess: () => {
                    setOpen(false)
                    setEditMaintenance(null)
                    reset()
                },
            })
        } else {
            post(route('assets.maintenance.store'), {
                onSuccess: () => {
                    setOpen(false)
                    reset()
                },
            })
        }
    }

    const handleEdit = (maintenance: Maintenance) => {
        setEditMaintenance(maintenance)
        setData({
            asset_id: maintenance.asset.id.toString(),
            maintenance_date: maintenance.maintenance_date,
            maintenance_type: maintenance.maintenance_type,
            title: maintenance.title,
            description: maintenance.description || '',
            cost: maintenance.cost.toString(),
            supplier_id: maintenance.supplier?.id?.toString() || '',
            invoice_reference: '',
            next_maintenance_date: maintenance.next_maintenance_date || '',
            maintenance_interval_days: '',
            status: maintenance.status,
            performed_by: '',
            capitalize_cost: maintenance.capitalize_cost,
            notes: '',
        })
        setOpen(true)
    }

    const handleDelete = (maintenance: Maintenance) => {
        if (confirm(t('assets.deleteMaintenanceConfirm'))) {
            router.delete(route('assets.maintenance.destroy', maintenance.id))
        }
    }

    const handleFilter = (key: string, value: string) => {
        router.get(route('assets.maintenance.index'), {
            ...filters,
            [key]: value === 'all' ? undefined : value,
        }, { preserveState: true })
    }

    const handleOpenChange = (open: boolean) => {
        setOpen(open)
        if (!open) {
            setEditMaintenance(null)
            reset()
        }
    }

    return (
        <DashboardLayout header={t('assets.maintenance')}>
            <Head title={t('assets.maintenance')} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                {/* Header */}
                <div className="flex items-center justify-between">
                    <div>
                        <h2 className="text-3xl font-bold tracking-tight">{t('assets.maintenance')}</h2>
                        <p className="text-muted-foreground">{t('assets.maintenancePageDesc')}</p>
                    </div>
                    <Dialog open={open} onOpenChange={handleOpenChange}>
                        {can('assets.create') && (
                        <DialogTrigger asChild>
                            <Button>
                                <Plus className="mr-2 h-4 w-4" />
                                {t('assets.newMaintenance')}
                            </Button>
                        </DialogTrigger>
                        )}
                        <DialogContent className="max-w-2xl max-h-[90vh] overflow-y-auto">
                            <DialogHeader>
                                <DialogTitle>
                                    {editMaintenance ? t('assets.editMaintenance') : t('assets.newMaintenance')}
                                </DialogTitle>
                                <DialogDescription>
                                    {t('assets.maintenanceFormDesc')}
                                </DialogDescription>
                            </DialogHeader>
                            <form onSubmit={handleSubmit} className="space-y-4">
                                <div className="grid gap-4 md:grid-cols-2">
                                    <div>
                                        <Label>{t('assets.asset')} *</Label>
                                        <Select
                                            value={data.asset_id}
                                            onValueChange={(val) => setData('asset_id', val)}
                                            disabled={!!editMaintenance}
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder={t('assets.selectAsset')} />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {assets.map((asset) => (
                                                    <SelectItem key={asset.id} value={asset.id.toString()}>
                                                        {asset.asset_code} - {asset.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        {errors.asset_id && <p className="text-sm text-red-500 mt-1">{errors.asset_id}</p>}
                                    </div>
                                    <div>
                                        <Label>{t('assets.maintenanceDate')} *</Label>
                                        <Input
                                            type="date"
                                            value={data.maintenance_date}
                                            onChange={(e) => setData('maintenance_date', e.target.value)}
                                            required
                                        />
                                    </div>
                                </div>

                                <div className="grid gap-4 md:grid-cols-2">
                                    <div>
                                        <Label>{t('assets.maintenanceType')} *</Label>
                                        <Select value={data.maintenance_type} onValueChange={(val) => setData('maintenance_type', val)}>
                                            <SelectTrigger>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="preventive">{t('assets.types.preventive')}</SelectItem>
                                                <SelectItem value="corrective">{t('assets.types.corrective')}</SelectItem>
                                                <SelectItem value="emergency">{t('assets.types.emergency')}</SelectItem>
                                                <SelectItem value="upgrade">{t('assets.types.upgrade')}</SelectItem>
                                                <SelectItem value="inspection">{t('assets.types.inspection')}</SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div>
                                        <Label>{t('common.status')} *</Label>
                                        <Select value={data.status} onValueChange={(val) => setData('status', val)}>
                                            <SelectTrigger>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="scheduled">{t('assets.statuses.scheduled')}</SelectItem>
                                                <SelectItem value="in_progress">{t('assets.statuses.inProgress')}</SelectItem>
                                                <SelectItem value="completed">{t('assets.statuses.completed')}</SelectItem>
                                                <SelectItem value="cancelled">{t('assets.statuses.cancelled')}</SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>
                                </div>

                                <div>
                                    <Label>{t('common.title')} *</Label>
                                    <Input
                                        value={data.title}
                                        onChange={(e) => setData('title', e.target.value)}
                                        required
                                    />
                                    {errors.title && <p className="text-sm text-red-500 mt-1">{errors.title}</p>}
                                </div>

                                <div>
                                    <Label>{t('assets.description')}</Label>
                                    <Textarea
                                        value={data.description}
                                        onChange={(e) => setData('description', e.target.value)}
                                        rows={2}
                                    />
                                </div>

                                <div className="grid gap-4 md:grid-cols-2">
                                    <div>
                                        <Label>{t('assets.cost')}</Label>
                                        <Input
                                            type="number"
                                            step="0.01"
                                            value={data.cost}
                                            onChange={(e) => setData('cost', e.target.value)}
                                        />
                                    </div>
                                    <div>
                                        <Label>{t('assets.nextMaintenanceDate')}</Label>
                                        <Input
                                            type="date"
                                            value={data.next_maintenance_date}
                                            onChange={(e) => setData('next_maintenance_date', e.target.value)}
                                        />
                                    </div>
                                </div>

                                <div className="flex items-center space-x-2">
                                    <Checkbox
                                        id="capitalize_cost"
                                        checked={data.capitalize_cost}
                                        onCheckedChange={(checked) => setData('capitalize_cost', !!checked)}
                                    />
                                    <Label htmlFor="capitalize_cost">{t('assets.capitalizeCost')}</Label>
                                </div>
                                <p className="text-xs text-muted-foreground -mt-2">
                                    {t('assets.capitalizeCostDesc')}
                                </p>

                                <DialogFooter>
                                    <Button type="button" variant="outline" onClick={() => handleOpenChange(false)}>
                                        {t('common.cancel')}
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {editMaintenance ? t('common.save') : t('common.create')}
                                    </Button>
                                </DialogFooter>
                            </form>
                        </DialogContent>
                    </Dialog>
                </div>

                {/* Overdue Alert */}
                {overdueCount > 0 && (
                    <Card className="border-orange-200 bg-orange-50">
                        <CardContent className="flex items-center gap-3 py-4">
                            <AlertTriangle className="h-5 w-5 text-orange-600" />
                            <div>
                                <p className="font-medium text-orange-800">
                                    {t('assets.overdueMaintenanceAlert', { count: overdueCount })}
                                </p>
                                <p className="text-sm text-orange-600">{t('assets.overdueMaintenanceAlertDesc')}</p>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {/* Filters */}
                <div className="flex flex-wrap gap-4">
                    <Select value={filters.asset_id || 'all'} onValueChange={(val) => handleFilter('asset_id', val)}>
                        <SelectTrigger className="w-48">
                            <SelectValue placeholder={t('assets.filterByAsset')} />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">{t('common.allAssets')}</SelectItem>
                            {assets.map((asset) => (
                                <SelectItem key={asset.id} value={asset.id.toString()}>
                                    {asset.asset_code} - {asset.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Select value={filters.status || 'all'} onValueChange={(val) => handleFilter('status', val)}>
                        <SelectTrigger className="w-40">
                            <SelectValue placeholder={t('assets.filterByStatus')} />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">{t('common.all')}</SelectItem>
                            <SelectItem value="scheduled">{t('assets.statuses.scheduled')}</SelectItem>
                            <SelectItem value="in_progress">{t('assets.statuses.inProgress')}</SelectItem>
                            <SelectItem value="completed">{t('assets.statuses.completed')}</SelectItem>
                            <SelectItem value="cancelled">{t('assets.statuses.cancelled')}</SelectItem>
                        </SelectContent>
                    </Select>
                    <Select value={filters.maintenance_type || 'all'} onValueChange={(val) => handleFilter('maintenance_type', val)}>
                        <SelectTrigger className="w-40">
                            <SelectValue placeholder={t('assets.filterByType')} />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">{t('common.allTypes')}</SelectItem>
                            <SelectItem value="preventive">{t('assets.types.preventive')}</SelectItem>
                            <SelectItem value="corrective">{t('assets.types.corrective')}</SelectItem>
                            <SelectItem value="emergency">{t('assets.types.emergency')}</SelectItem>
                            <SelectItem value="upgrade">{t('assets.types.upgrade')}</SelectItem>
                            <SelectItem value="inspection">{t('assets.types.inspection')}</SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                {/* Maintenance Records */}
                <Card>
                    <CardContent className="p-0">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('common.date')}</TableHead>
                                    <TableHead>{t('assets.asset')}</TableHead>
                                    <TableHead>{t('assets.maintenanceType')}</TableHead>
                                    <TableHead>{t('common.title')}</TableHead>
                                    <TableHead className="text-right">{t('assets.cost')}</TableHead>
                                    <TableHead>{t('common.status')}</TableHead>
                                    <TableHead className="w-[70px]"></TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {maintenances.data.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={7} className="text-center py-8 text-muted-foreground">
                                            <Wrench className="mx-auto h-8 w-8 mb-2 opacity-50" />
                                            {t('assets.noMaintenanceRecords')}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    maintenances.data.map((maintenance) => (
                                        <TableRow key={maintenance.id}>
                                            <TableCell>{formatDate(maintenance.maintenance_date)}</TableCell>
                                            <TableCell>
                                                <div className="font-medium">{maintenance.asset.asset_code}</div>
                                                <div className="text-sm text-muted-foreground">{maintenance.asset.name}</div>
                                            </TableCell>
                                            <TableCell>
                                                <Badge className={typeColors[maintenance.maintenance_type]}>
                                                    {maintenance.maintenance_type}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                <div>{maintenance.title}</div>
                                                {maintenance.capitalize_cost && (
                                                    <Badge variant="outline" className="text-xs mt-1">Capitalized</Badge>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right">{formatCurrency(maintenance.cost)}</TableCell>
                                            <TableCell>
                                                <Badge className={statusColors[maintenance.status]}>
                                                    {maintenance.status}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                {(can('assets.edit') || can('assets.delete')) && (
                                                <DropdownMenu>
                                                    <DropdownMenuTrigger asChild>
                                                        <Button variant="ghost" className="h-8 w-8 p-0">
                                                            <MoreHorizontal className="h-4 w-4" />
                                                        </Button>
                                                    </DropdownMenuTrigger>
                                                    <DropdownMenuContent align="end">
                                                        {can('assets.edit') && (
                                                        <DropdownMenuItem onClick={() => handleEdit(maintenance)}>
                                                            <Pencil className="mr-2 h-4 w-4" />
                                                            {t('common.edit')}
                                                        </DropdownMenuItem>
                                                        )}
                                                        {can('assets.delete') && (
                                                        <DropdownMenuItem
                                                            onClick={() => handleDelete(maintenance)}
                                                            className="text-red-600"
                                                        >
                                                            <Trash2 className="mr-2 h-4 w-4" />
                                                            {t('common.delete')}
                                                        </DropdownMenuItem>
                                                        )}
                                                    </DropdownMenuContent>
                                                </DropdownMenu>
                                                )}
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
