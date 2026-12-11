import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import AcquisitionCard from "./AcquisitionCard"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { ArrowLeft, Save } from "lucide-react"
import { Separator } from "@/Components/ui/separator"
import { Asset } from "./columns"

interface Props {
    asset: Asset & {
        description?: string
        model?: string
        manufacturer?: string
        barcode?: string
        purchase_date: string
        in_service_date?: string
        purchase_cost: number
        supplier_id?: number
        purchase_invoice_no?: string
        warranty_expiry?: string
        depreciation_method: string
        useful_life_months: number
        salvage_value: number
        depreciation_rate?: number
        asset_account_id?: number
        acquisition_method?: string | null
        acquisition_account_id?: number | null
        depreciation_account_id?: number
        accumulated_depreciation_account_id?: number
        assigned_to?: number
        assigned_department?: string
        notes?: string
    }
    categories: { id: number; name: string; code: string }[]
    locations: { id: number; name: string; code: string }[]
    suppliers: { id: number; name: string }[]
    users: { id: number; name: string }[]
    assetAccounts: { id: number; code: string; name: string }[]
    expenseAccounts: { id: number; code: string; name: string }[]
    fundingAccounts: { id: number; code: string; name: string }[]
    ledgerLocked: boolean
}

export default function Edit({ asset, categories, locations, suppliers, users, assetAccounts, expenseAccounts, fundingAccounts, ledgerLocked }: Props) {
    const { t } = useTranslation()

    const { data, setData, patch, processing, errors } = useForm({
        asset_code: asset.asset_code,
        name: asset.name,
        description: asset.description || '',
        serial_number: asset.serial_number || '',
        model: asset.model || '',
        manufacturer: asset.manufacturer || '',
        barcode: asset.barcode || '',
        asset_category_id: asset.category?.id?.toString() || '',
        asset_location_id: asset.location?.id?.toString() || '',
        purchase_date: asset.purchase_date,
        in_service_date: asset.in_service_date || '',
        purchase_cost: asset.purchase_cost.toString(),
        supplier_id: asset.supplier_id?.toString() || '',
        purchase_invoice_no: asset.purchase_invoice_no || '',
        warranty_expiry: asset.warranty_expiry || '',
        depreciation_method: asset.depreciation_method,
        useful_life_months: asset.useful_life_months.toString(),
        salvage_value: asset.salvage_value.toString(),
        depreciation_rate: asset.depreciation_rate?.toString() || '',
        asset_account_id: asset.asset_account_id?.toString() || '',
        // Assets saved before purchases were posted have no method: nothing was posted for them.
        acquisition_method: asset.acquisition_method || 'recorded',
        acquisition_account_id: asset.acquisition_account_id?.toString() || '',
        depreciation_account_id: asset.depreciation_account_id?.toString() || '',
        accumulated_depreciation_account_id: asset.accumulated_depreciation_account_id?.toString() || '',
        assigned_to: asset.assigned_to?.toString() || '',
        assigned_department: asset.assigned_department || '',
        status: asset.status,
        notes: asset.notes || '',
    })

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        patch(route('assets.update', asset.id))
    }

    return (
        <DashboardLayout header={t('assets.editTitle')}>
            <Head title={`${t('assets.editTitle')} - ${asset.name}`} />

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
                            <h2 className="text-3xl font-bold tracking-tight">{t('assets.editTitle')}</h2>
                            <p className="text-muted-foreground">{asset.asset_code} - {asset.name}</p>
                        </div>
                    </div>
                </div>

                <form onSubmit={handleSubmit} className="space-y-6">
                    <div className="grid gap-6 lg:grid-cols-3">
                        {/* Basic Information */}
                        <Card className="lg:col-span-2">
                            <CardHeader>
                                <CardTitle>{t('assets.basicInfo')}</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div className="grid gap-4 md:grid-cols-2">
                                    <div>
                                        <Label htmlFor="asset_code">{t('assets.assetCode')} *</Label>
                                        <Input
                                            id="asset_code"
                                            value={data.asset_code}
                                            onChange={(e) => setData('asset_code', e.target.value)}
                                            required
                                        />
                                        {errors.asset_code && <p className="text-sm text-red-500 mt-1">{errors.asset_code}</p>}
                                    </div>
                                    <div>
                                        <Label htmlFor="name">{t('assets.name')} *</Label>
                                        <Input
                                            id="name"
                                            value={data.name}
                                            onChange={(e) => setData('name', e.target.value)}
                                            required
                                        />
                                        {errors.name && <p className="text-sm text-red-500 mt-1">{errors.name}</p>}
                                    </div>
                                </div>

                                <div className="grid gap-4 md:grid-cols-3">
                                    <div>
                                        <Label htmlFor="serial_number">{t('assets.serialNumber')}</Label>
                                        <Input
                                            id="serial_number"
                                            value={data.serial_number}
                                            onChange={(e) => setData('serial_number', e.target.value)}
                                        />
                                    </div>
                                    <div>
                                        <Label htmlFor="model">{t('assets.model')}</Label>
                                        <Input
                                            id="model"
                                            value={data.model}
                                            onChange={(e) => setData('model', e.target.value)}
                                        />
                                    </div>
                                    <div>
                                        <Label htmlFor="manufacturer">{t('assets.manufacturer')}</Label>
                                        <Input
                                            id="manufacturer"
                                            value={data.manufacturer}
                                            onChange={(e) => setData('manufacturer', e.target.value)}
                                        />
                                    </div>
                                </div>

                                <div className="grid gap-4 md:grid-cols-2">
                                    <div>
                                        <Label htmlFor="asset_category_id">{t('assets.category')}</Label>
                                        <Select value={data.asset_category_id} onValueChange={(val) => setData('asset_category_id', val)}>
                                            <SelectTrigger>
                                                <SelectValue placeholder={t('assets.selectCategory')} />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {categories.map((cat) => (
                                                    <SelectItem key={cat.id} value={cat.id.toString()}>
                                                        {cat.code} - {cat.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div>
                                        <Label htmlFor="asset_location_id">{t('assets.location')}</Label>
                                        <Select value={data.asset_location_id} onValueChange={(val) => setData('asset_location_id', val)}>
                                            <SelectTrigger>
                                                <SelectValue placeholder={t('assets.selectLocation')} />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {locations.map((loc) => (
                                                    <SelectItem key={loc.id} value={loc.id.toString()}>
                                                        {loc.code} - {loc.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                </div>

                                <div>
                                    <Label htmlFor="description">{t('assets.description')}</Label>
                                    <Textarea
                                        id="description"
                                        value={data.description}
                                        onChange={(e) => setData('description', e.target.value)}
                                        rows={3}
                                    />
                                </div>
                            </CardContent>
                        </Card>

                        {/* Status & Purchase Information */}
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('assets.purchaseInfo')}</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div>
                                    <Label htmlFor="status">{t('assets.status')}</Label>
                                    <Select value={data.status} onValueChange={(val) => setData('status', val as any)}>
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="active">{t('assets.status.active')}</SelectItem>
                                            <SelectItem value="inactive">{t('assets.status.inactive')}</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div>
                                    <Label htmlFor="purchase_date">{t('assets.purchaseDate')} *</Label>
                                    <Input
                                        id="purchase_date"
                                        type="date"
                                        value={data.purchase_date}
                                        onChange={(e) => setData('purchase_date', e.target.value)}
                                        required
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="in_service_date">{t('assets.inServiceDate')}</Label>
                                    <Input
                                        id="in_service_date"
                                        type="date"
                                        value={data.in_service_date}
                                        onChange={(e) => setData('in_service_date', e.target.value)}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="purchase_cost">{t('assets.purchaseCost')} *</Label>
                                    <Input
                                        id="purchase_cost"
                                        type="number"
                                        step="0.01"
                                        value={data.purchase_cost}
                                        onChange={(e) => setData('purchase_cost', e.target.value)}
                                        required
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="supplier_id">{t('assets.supplier')}</Label>
                                    <Select value={data.supplier_id} onValueChange={(val) => setData('supplier_id', val)}>
                                        <SelectTrigger>
                                            <SelectValue placeholder={t('assets.selectSupplier')} />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {suppliers.map((sup) => (
                                                <SelectItem key={sup.id} value={sup.id.toString()}>
                                                    {sup.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </CardContent>
                        </Card>

                        <AcquisitionCard
                            method={data.acquisition_method}
                            accountId={data.acquisition_account_id}
                            accounts={fundingAccounts}
                            onMethodChange={(val) => setData('acquisition_method', val)}
                            onAccountChange={(val) => setData('acquisition_account_id', val)}
                            errors={errors}
                            locked={ledgerLocked}
                        />

                        {/* Depreciation Settings */}
                        <Card className="lg:col-span-2">
                            <CardHeader>
                                <CardTitle>{t('assets.depreciationSettings')}</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div className="grid gap-4 md:grid-cols-3">
                                    <div>
                                        <Label htmlFor="depreciation_method">{t('assets.depreciationMethod')}</Label>
                                        <Select value={data.depreciation_method} onValueChange={(val) => setData('depreciation_method', val)}>
                                            <SelectTrigger>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="straight_line">{t('assets.methods.straightLine')}</SelectItem>
                                                <SelectItem value="declining_balance">{t('assets.methods.decliningBalance')}</SelectItem>
                                                <SelectItem value="sum_of_years">{t('assets.methods.sumOfYears')}</SelectItem>
                                                <SelectItem value="none">{t('assets.methods.none')}</SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div>
                                        <Label htmlFor="useful_life_months">{t('assets.usefulLife')}</Label>
                                        <Input
                                            id="useful_life_months"
                                            type="number"
                                            value={data.useful_life_months}
                                            onChange={(e) => setData('useful_life_months', e.target.value)}
                                        />
                                        <p className="text-xs text-muted-foreground mt-1">{t('assets.inMonths')}</p>
                                    </div>
                                    <div>
                                        <Label htmlFor="salvage_value">{t('assets.salvageValue')}</Label>
                                        <Input
                                            id="salvage_value"
                                            type="number"
                                            step="0.01"
                                            value={data.salvage_value}
                                            onChange={(e) => setData('salvage_value', e.target.value)}
                                        />
                                    </div>
                                </div>
                            </CardContent>
                        </Card>

                        {/* Assignment */}
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('assets.assignment')}</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div>
                                    <Label htmlFor="assigned_to">{t('assets.assignedTo')}</Label>
                                    <Select value={data.assigned_to} onValueChange={(val) => setData('assigned_to', val)}>
                                        <SelectTrigger>
                                            <SelectValue placeholder={t('assets.selectUser')} />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {users.map((user) => (
                                                <SelectItem key={user.id} value={user.id.toString()}>
                                                    {user.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div>
                                    <Label htmlFor="assigned_department">{t('assets.department')}</Label>
                                    <Input
                                        id="assigned_department"
                                        value={data.assigned_department}
                                        onChange={(e) => setData('assigned_department', e.target.value)}
                                    />
                                </div>
                                <Separator />
                                <div>
                                    <Label htmlFor="notes">{t('assets.notes')}</Label>
                                    <Textarea
                                        id="notes"
                                        value={data.notes}
                                        onChange={(e) => setData('notes', e.target.value)}
                                        rows={4}
                                    />
                                </div>
                            </CardContent>
                        </Card>
                    </div>

                    {/* Submit */}
                    <div className="flex justify-end gap-4">
                        <Button variant="outline" type="button" asChild>
                            <Link href={route('assets.index')}>{t('common.cancel')}</Link>
                        </Button>
                        <Button type="submit" disabled={processing}>
                            <Save className="mr-2 h-4 w-4" />
                            {t('assets.updateAsset')}
                        </Button>
                    </div>
                </form>
            </div>
        </DashboardLayout>
    )
}
