import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Button } from "@/Components/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Badge } from "@/Components/ui/badge"
import { Separator } from "@/Components/ui/separator"
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from "@/Components/ui/dialog"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { ArrowLeft, Pencil, Trash2, TrendingDown, Wrench, Calendar, DollarSign, Building, Package } from "lucide-react"
import { formatCurrency, formatDate } from "@/lib/format"
import { useState } from "react"
import { todayYmd } from "@/lib/date"
import { usePermissions } from "@/hooks/use-permissions"

interface Depreciation {
    id: number
    depreciation_date: string
    period_year: number
    period_month: number
    opening_book_value: number
    depreciation_amount: number
    accumulated_depreciation: number
    closing_book_value: number
    status: string
}

interface Maintenance {
    id: number
    maintenance_date: string
    maintenance_type: string
    title: string
    cost: number
    status: string
}

interface Props {
    asset: {
        id: number
        asset_code: string
        name: string
        description?: string
        serial_number?: string
        model?: string
        manufacturer?: string
        purchase_date: string
        in_service_date?: string
        purchase_cost: number
        current_book_value: number
        accumulated_depreciation: number
        depreciation_method: string
        depreciation_method_label: string
        useful_life_months: number
        salvage_value: number
        status: string
        status_label: string
        warranty_expiry?: string
        assigned_department?: string
        notes?: string
        remaining_useful_life_months: number
        category?: { id: number; name: string; code: string }
        location?: { id: number; name: string; code: string }
        supplier?: { id: number; name: string }
        assigned_user?: { id: number; name: string }
        depreciations: Depreciation[]
        maintenances: Maintenance[]
        disposal_date?: string | null
        disposal_method?: string | null
        disposal_amount?: number | null
        disposal_notes?: string | null
        disposal_gain_loss?: number | null
        disposal_account?: { id: number; code: string; name: string } | null
        disposal_journal?: { id: number; number: string } | null
    }
    proceedsAccounts: Array<{ id: number; code: string; name: string }>
}

const DISPOSABLE = ['active', 'inactive', 'fully_depreciated']
const methodKey: Record<string, string> = {
    sold: 'sold', scrapped: 'scrapped', donated: 'donated', traded_in: 'tradedIn', stolen: 'stolen', other: 'other',
}

const statusColors: Record<string, string> = {
    active: 'bg-green-100 text-green-800',
    inactive: 'bg-gray-100 text-gray-800',
    disposed: 'bg-red-100 text-red-800',
    sold: 'bg-blue-100 text-blue-800',
    written_off: 'bg-orange-100 text-orange-800',
    fully_depreciated: 'bg-yellow-100 text-yellow-800',
}

export default function Show({ asset, proceedsAccounts }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [disposeOpen, setDisposeOpen] = useState(false)

    const disposeForm = useForm({
        disposal_date: todayYmd(),
        disposal_method: 'sold',
        disposal_amount: '',
        disposal_account_id: '',
        disposal_notes: '',
    })

    const bookValue = Number(asset.purchase_cost) - Number(asset.accumulated_depreciation)
    const proceeds = parseFloat(disposeForm.data.disposal_amount) || 0
    const gainLoss = Math.round((proceeds - bookValue) * 100) / 100

    const handleDispose = (e: React.FormEvent) => {
        e.preventDefault()
        disposeForm.post(route('assets.dispose', asset.id), {
            onSuccess: () => setDisposeOpen(false),
        })
    }

    const handleDelete = () => {
        if (confirm(t('assets.deleteConfirm'))) {
            router.delete(route('assets.destroy', asset.id))
        }
    }

    const depreciationProgress = asset.purchase_cost > 0
        ? (asset.accumulated_depreciation / (asset.purchase_cost - asset.salvage_value)) * 100
        : 0

    return (
        <DashboardLayout header={asset.name}>
            <Head title={`${asset.asset_code} - ${asset.name}`} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                {/* Header */}
                <div className="flex items-center justify-between">
                    <div className="flex items-center gap-4">
                        <Button variant="ghost" size="icon" asChild>
                            <Link href={route('assets.index')}>
                                <ArrowLeft className="h-4 w-4" />
                            </Link>
                        </Button>
                        <div>
                            <div className="flex items-center gap-3">
                                <h2 className="text-3xl font-bold tracking-tight">{asset.asset_code}</h2>
                                <Badge className={statusColors[asset.status]}>{asset.status_label}</Badge>
                            </div>
                            <p className="text-muted-foreground">{asset.name}</p>
                        </div>
                    </div>
                    <div className="flex gap-2">
                        {DISPOSABLE.includes(asset.status) && can('assets.approve') && (
                            <Dialog open={disposeOpen} onOpenChange={setDisposeOpen}>
                                <DialogTrigger asChild>
                                    <Button variant="outline">{t('assets.dispose')}</Button>
                                </DialogTrigger>
                                <DialogContent>
                                    <DialogHeader>
                                        <DialogTitle>{t('assets.disposeAsset')}</DialogTitle>
                                        <DialogDescription>{t('assets.disposeDesc')}</DialogDescription>
                                    </DialogHeader>
                                    <form onSubmit={handleDispose} className="space-y-4">
                                        <div>
                                            <Label>{t('assets.disposalDate')}</Label>
                                            <Input
                                                type="date"
                                                value={disposeForm.data.disposal_date}
                                                onChange={(e) => disposeForm.setData('disposal_date', e.target.value)}
                                                required
                                            />
                                            {disposeForm.errors.disposal_date && <p className="text-sm text-destructive mt-1">{disposeForm.errors.disposal_date}</p>}
                                        </div>
                                        <div>
                                            <Label>{t('assets.disposalMethod')}</Label>
                                            <Select value={disposeForm.data.disposal_method} onValueChange={(val) => disposeForm.setData('disposal_method', val)}>
                                                <SelectTrigger>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="sold">{t('assets.disposal.sold')}</SelectItem>
                                                    <SelectItem value="scrapped">{t('assets.disposal.scrapped')}</SelectItem>
                                                    <SelectItem value="donated">{t('assets.disposal.donated')}</SelectItem>
                                                    <SelectItem value="traded_in">{t('assets.disposal.tradedIn')}</SelectItem>
                                                    <SelectItem value="stolen">{t('assets.disposal.stolen')}</SelectItem>
                                                    <SelectItem value="other">{t('assets.disposal.other')}</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div>
                                            <Label>{t('assets.disposalAmount')}</Label>
                                            <Input
                                                type="number"
                                                step="0.01"
                                                value={disposeForm.data.disposal_amount}
                                                onChange={(e) => disposeForm.setData('disposal_amount', e.target.value)}
                                                placeholder="0.00"
                                            />
                                            {disposeForm.errors.disposal_amount && <p className="text-sm text-destructive mt-1">{disposeForm.errors.disposal_amount}</p>}
                                        </div>
                                        {proceeds > 0 && (
                                            <div>
                                                <Label>{t('assets.disposalAccount')}</Label>
                                                <Select value={disposeForm.data.disposal_account_id} onValueChange={(val) => disposeForm.setData('disposal_account_id', val)}>
                                                    <SelectTrigger>
                                                        <SelectValue placeholder={t('assets.disposalAccountPlaceholder')} />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {proceedsAccounts.map((account) => (
                                                            <SelectItem key={account.id} value={String(account.id)}>
                                                                {account.code} - {account.name}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                                {disposeForm.errors.disposal_account_id && <p className="text-sm text-destructive mt-1">{disposeForm.errors.disposal_account_id}</p>}
                                            </div>
                                        )}
                                        <div className="rounded-md border p-3 text-sm space-y-1">
                                            <div className="flex justify-between">
                                                <span className="text-muted-foreground">{t('assets.bookValue')}</span>
                                                <span>{formatCurrency(bookValue)}</span>
                                            </div>
                                            <div className="flex justify-between font-medium">
                                                <span>{gainLoss >= 0 ? t('assets.disposalGain') : t('assets.disposalLoss')}</span>
                                                <span className={gainLoss >= 0 ? 'text-green-600' : 'text-red-600'}>{formatCurrency(Math.abs(gainLoss))}</span>
                                            </div>
                                            <p className="text-xs text-muted-foreground">{t('assets.disposalPostingNote')}</p>
                                        </div>
                                        <div>
                                            <Label>{t('assets.disposalNotes')}</Label>
                                            <Textarea
                                                value={disposeForm.data.disposal_notes}
                                                onChange={(e) => disposeForm.setData('disposal_notes', e.target.value)}
                                            />
                                        </div>
                                        <DialogFooter>
                                            <Button type="button" variant="outline" onClick={() => setDisposeOpen(false)}>
                                                {t('common.cancel')}
                                            </Button>
                                            <Button type="submit" disabled={disposeForm.processing}>
                                                {t('assets.confirmDispose')}
                                            </Button>
                                        </DialogFooter>
                                    </form>
                                </DialogContent>
                            </Dialog>
                        )}
                        {can('assets.edit') && (
                        <Button variant="outline" asChild>
                            <Link href={route('assets.edit', asset.id)}>
                                <Pencil className="mr-2 h-4 w-4" />
                                {t('common.edit')}
                            </Link>
                        </Button>
                        )}
                        {can('assets.delete') && (
                        <Button variant="destructive" onClick={handleDelete}>
                            <Trash2 className="mr-2 h-4 w-4" />
                            {t('common.delete')}
                        </Button>
                        )}
                    </div>
                </div>

                {asset.disposal_date && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('assets.disposalDetails')}</CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4 md:grid-cols-5 text-sm">
                            <div>
                                <div className="text-muted-foreground">{t('assets.disposalDate')}</div>
                                <div className="font-medium">{formatDate(asset.disposal_date)}</div>
                            </div>
                            <div>
                                <div className="text-muted-foreground">{t('assets.disposalMethod')}</div>
                                <div className="font-medium">{asset.disposal_method ? t(`assets.disposal.${methodKey[asset.disposal_method] ?? 'other'}`) : '-'}</div>
                            </div>
                            <div>
                                <div className="text-muted-foreground">{t('assets.disposalAmount')}</div>
                                <div className="font-medium">
                                    {formatCurrency(asset.disposal_amount ?? 0)}
                                    {asset.disposal_account && <span className="text-muted-foreground"> ({asset.disposal_account.code})</span>}
                                </div>
                            </div>
                            <div>
                                <div className="text-muted-foreground">
                                    {(asset.disposal_gain_loss ?? 0) >= 0 ? t('assets.disposalGain') : t('assets.disposalLoss')}
                                </div>
                                <div className={`font-medium ${(asset.disposal_gain_loss ?? 0) >= 0 ? 'text-green-600' : 'text-red-600'}`}>
                                    {formatCurrency(Math.abs(asset.disposal_gain_loss ?? 0))}
                                </div>
                            </div>
                            <div>
                                <div className="text-muted-foreground">{t('assets.disposalJournal')}</div>
                                <div className="font-medium">
                                    {asset.disposal_journal ? (
                                        <Link className="underline" href={route('accounting.journals.show', asset.disposal_journal.id)}>
                                            {asset.disposal_journal.number}
                                        </Link>
                                    ) : '-'}
                                </div>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {/* Statistics Cards */}
                <div className="grid gap-4 md:grid-cols-4">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.purchaseCost')}</CardTitle>
                            <DollarSign className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(asset.purchase_cost)}</div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.bookValue')}</CardTitle>
                            <Building className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(asset.current_book_value)}</div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.accumulatedDepreciation')}</CardTitle>
                            <TrendingDown className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(asset.accumulated_depreciation)}</div>
                            <div className="w-full bg-gray-200 rounded-full h-2 mt-2">
                                <div
                                    className="bg-blue-600 h-2 rounded-full"
                                    style={{ width: `${Math.min(depreciationProgress, 100)}%` }}
                                />
                            </div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">{t('assets.remainingLife')}</CardTitle>
                            <Calendar className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{asset.remaining_useful_life_months} {t('assets.months')}</div>
                            <p className="text-xs text-muted-foreground">
                                {t('assets.of')} {asset.useful_life_months} {t('assets.months')}
                            </p>
                        </CardContent>
                    </Card>
                </div>

                <Tabs defaultValue="details" className="space-y-4">
                    <TabsList>
                        <TabsTrigger value="details">{t('assets.details')}</TabsTrigger>
                        <TabsTrigger value="depreciation">{t('assets.depreciationHistory')}</TabsTrigger>
                        <TabsTrigger value="maintenance">{t('assets.maintenanceHistory')}</TabsTrigger>
                    </TabsList>

                    <TabsContent value="details" className="space-y-4">
                        <div className="grid gap-4 md:grid-cols-2">
                            <Card>
                                <CardHeader>
                                    <CardTitle>{t('assets.basicInfo')}</CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-3">
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.serialNumber')}</span>
                                        <span>{asset.serial_number || '-'}</span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.model')}</span>
                                        <span>{asset.model || '-'}</span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.manufacturer')}</span>
                                        <span>{asset.manufacturer || '-'}</span>
                                    </div>
                                    <Separator />
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.category')}</span>
                                        <span>{asset.category?.name || '-'}</span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.location')}</span>
                                        <span>{asset.location?.name || '-'}</span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.supplier')}</span>
                                        <span>{asset.supplier?.name || '-'}</span>
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader>
                                    <CardTitle>{t('assets.depreciationInfo')}</CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-3">
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.method')}</span>
                                        <span>{asset.depreciation_method_label}</span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.usefulLife')}</span>
                                        <span>{asset.useful_life_months} {t('assets.months')}</span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.salvageValue')}</span>
                                        <span>{formatCurrency(asset.salvage_value)}</span>
                                    </div>
                                    <Separator />
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.purchaseDate')}</span>
                                        <span>{formatDate(asset.purchase_date)}</span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.inServiceDate')}</span>
                                        <span>{asset.in_service_date ? formatDate(asset.in_service_date) : '-'}</span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{t('assets.warrantyExpiry')}</span>
                                        <span>{asset.warranty_expiry || '-'}</span>
                                    </div>
                                </CardContent>
                            </Card>

                            {asset.notes && (
                                <Card className="md:col-span-2">
                                    <CardHeader>
                                        <CardTitle>{t('assets.notes')}</CardTitle>
                                    </CardHeader>
                                    <CardContent>
                                        <p className="whitespace-pre-wrap">{asset.notes}</p>
                                    </CardContent>
                                </Card>
                            )}
                        </div>
                    </TabsContent>

                    <TabsContent value="depreciation">
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('assets.depreciationHistory')}</CardTitle>
                                <CardDescription>{t('assets.depreciationHistoryDesc')}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                {asset.depreciations.length > 0 ? (
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('assets.period')}</TableHead>
                                                <TableHead className="text-right">{t('assets.openingValue')}</TableHead>
                                                <TableHead className="text-right">{t('assets.depreciationAmount')}</TableHead>
                                                <TableHead className="text-right">{t('assets.accumulated')}</TableHead>
                                                <TableHead className="text-right">{t('assets.closingValue')}</TableHead>
                                                <TableHead>{t('common.status')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {asset.depreciations.map((dep) => (
                                                <TableRow key={dep.id}>
                                                    <TableCell>{dep.period_year}-{String(dep.period_month).padStart(2, '0')}</TableCell>
                                                    <TableCell className="text-right">{formatCurrency(dep.opening_book_value)}</TableCell>
                                                    <TableCell className="text-right">{formatCurrency(dep.depreciation_amount)}</TableCell>
                                                    <TableCell className="text-right">{formatCurrency(dep.accumulated_depreciation)}</TableCell>
                                                    <TableCell className="text-right">{formatCurrency(dep.closing_book_value)}</TableCell>
                                                    <TableCell>
                                                        <Badge variant={dep.status === 'posted' ? 'default' : 'secondary'}>
                                                            {dep.status}
                                                        </Badge>
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                ) : (
                                    <div className="text-center py-8 text-muted-foreground">
                                        {t('assets.noDepreciationHistory')}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    <TabsContent value="maintenance">
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('assets.maintenanceHistory')}</CardTitle>
                                <CardDescription>{t('assets.maintenanceHistoryDesc')}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                {asset.maintenances.length > 0 ? (
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('common.date')}</TableHead>
                                                <TableHead>{t('assets.maintenanceType')}</TableHead>
                                                <TableHead>{t('common.title')}</TableHead>
                                                <TableHead className="text-right">{t('assets.cost')}</TableHead>
                                                <TableHead>{t('common.status')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {asset.maintenances.map((m) => (
                                                <TableRow key={m.id}>
                                                    <TableCell>{formatDate(m.maintenance_date)}</TableCell>
                                                    <TableCell className="capitalize">{m.maintenance_type}</TableCell>
                                                    <TableCell>{m.title}</TableCell>
                                                    <TableCell className="text-right">{formatCurrency(m.cost)}</TableCell>
                                                    <TableCell>
                                                        <Badge variant={m.status === 'completed' ? 'default' : 'secondary'}>
                                                            {m.status}
                                                        </Badge>
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                ) : (
                                    <div className="text-center py-8 text-muted-foreground">
                                        {t('assets.noMaintenanceHistory')}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>
                </Tabs>
            </div>
        </DashboardLayout>
    )
}
