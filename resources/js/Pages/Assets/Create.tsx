import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, useForm, router } from "@inertiajs/react"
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
import { todayYmd } from "@/lib/date"

interface Props {
    categories: { id: number; name: string; code: string; depreciation_method: string; useful_life_years: number; salvage_value_percent: number }[]
    locations: { id: number; name: string; code: string }[]
    suppliers: { id: number; name: string }[]
    users: { id: number; name: string }[]
    assetAccounts: { id: number; code: string; name: string }[]
    expenseAccounts: { id: number; code: string; name: string }[]
    fundingAccounts: { id: number; code: string; name: string }[]
    suggestedCode: string
}

export default function Create({ categories, locations, suppliers, users, assetAccounts, expenseAccounts, fundingAccounts, suggestedCode }: Props) {
    const { t } = useTranslation()

    const { data, setData, post, processing, errors } = useForm({
        asset_code: suggestedCode,
        name: '',
        description: '',
        serial_number: '',
        model: '',
        manufacturer: '',
        barcode: '',
        asset_category_id: '',
        asset_location_id: '',
        purchase_date: todayYmd(),
        in_service_date: '',
        purchase_cost: '',
        supplier_id: '',
        purchase_invoice_no: '',
        warranty_expiry: '',
        depreciation_method: 'straight_line',
        useful_life_months: '60',
        salvage_value: '0',
        depreciation_rate: '',
        asset_account_id: '',
        acquisition_method: 'paid',
        acquisition_account_id: '',
        depreciation_account_id: '',
        accumulated_depreciation_account_id: '',
        assigned_to: '',
        assigned_department: '',
        notes: '',
    })

    const handleCategoryChange = (categoryId: string) => {
        setData('asset_category_id', categoryId)

        // Auto-fill depreciation settings from category
        const category = categories.find(c => c.id.toString() === categoryId)
        if (category) {
            setData(prev => ({
                ...prev,
                asset_category_id: categoryId,
                depreciation_method: category.depreciation_method || 'straight_line',
                useful_life_months: category.useful_life_years ? (category.useful_life_years * 12).toString() : prev.useful_life_months,
            }))
        }
    }

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        post(route('assets.store'))
    }

    return (
        <DashboardLayout header={t('assets.createTitle')}>
            <Head title={t('assets.createTitle')} />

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
                            <h2 className="text-3xl font-bold tracking-tight">{t('assets.createTitle')}</h2>
                            <p className="text-muted-foreground">{t('assets.createDesc')}</p>
                        </div>
                    </div>
                </div>

                <form onSubmit={handleSubmit} className="space-y-6">
                    <div className="grid gap-6 lg:grid-cols-3">
                        {/* Basic Information */}
                        <Card className="lg:col-span-2">
                            <CardHeader>
                                <CardTitle>{t('assets.basicInfo')}</CardTitle>
                                <CardDescription>{t('assets.basicInfoDesc')}</CardDescription>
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
                                        <Select value={data.asset_category_id} onValueChange={handleCategoryChange}>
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

                        {/* Purchase Information */}
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('assets.purchaseInfo')}</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div>
                                    <Label htmlFor="purchase_date">{t('assets.purchaseDate')} *</Label>
                                    <Input
                                        id="purchase_date"
                                        type="date"
                                        value={data.purchase_date}
                                        onChange={(e) => setData('purchase_date', e.target.value)}
                                        required
                                    />
                                    {errors.purchase_date && <p className="text-sm text-red-500 mt-1">{errors.purchase_date}</p>}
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
                                    {errors.purchase_cost && <p className="text-sm text-red-500 mt-1">{errors.purchase_cost}</p>}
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
                                <div>
                                    <Label htmlFor="purchase_invoice_no">{t('assets.invoiceNo')}</Label>
                                    <Input
                                        id="purchase_invoice_no"
                                        value={data.purchase_invoice_no}
                                        onChange={(e) => setData('purchase_invoice_no', e.target.value)}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="warranty_expiry">{t('assets.warrantyExpiry')}</Label>
                                    <Input
                                        id="warranty_expiry"
                                        value={data.warranty_expiry}
                                        onChange={(e) => setData('warranty_expiry', e.target.value)}
                                        placeholder="e.g., 2 years"
                                    />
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
                        />

                        {/* Depreciation Settings */}
                        <Card className="lg:col-span-2">
                            <CardHeader>
                                <CardTitle>{t('assets.depreciationSettings')}</CardTitle>
                                <CardDescription>{t('assets.depreciationSettingsDesc')}</CardDescription>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div className="grid gap-4 md:grid-cols-3">
                                    <div>
                                        <Label htmlFor="depreciation_method">{t('assets.depreciationMethod')} *</Label>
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
                                        <Label htmlFor="useful_life_months">{t('assets.usefulLife')} *</Label>
                                        <Input
                                            id="useful_life_months"
                                            type="number"
                                            value={data.useful_life_months}
                                            onChange={(e) => setData('useful_life_months', e.target.value)}
                                            required
                                        />
                                        <p className="text-xs text-muted-foreground mt-1">{t('assets.inMonths')}</p>
                                        {errors.useful_life_months && <p className="text-sm text-red-500 mt-1">{errors.useful_life_months}</p>}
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
                                {data.depreciation_method === 'declining_balance' && (
                                    <div className="w-1/3">
                                        <Label htmlFor="depreciation_rate">{t('assets.depreciationRate')}</Label>
                                        <Input
                                            id="depreciation_rate"
                                            type="number"
                                            step="0.01"
                                            value={data.depreciation_rate}
                                            onChange={(e) => setData('depreciation_rate', e.target.value)}
                                            placeholder="20"
                                        />
                                        <p className="text-xs text-muted-foreground mt-1">{t('assets.percentPerYear')}</p>
                                    </div>
                                )}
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
                            {t('assets.saveAsset')}
                        </Button>
                    </div>
                </form>
            </div>
        </DashboardLayout>
    )
}
