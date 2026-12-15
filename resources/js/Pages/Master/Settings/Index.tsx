import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, useForm, usePage } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Button } from "@/Components/ui/button"
import { Card, CardContent, CardHeader, CardTitle, CardDescription } from "@/Components/ui/card"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { useRef, useState } from "react"
import { Loader2, Camera, PenTool, Trash2, Upload, FileSignature } from "lucide-react"
import { Avatar, AvatarFallback, AvatarImage } from "@/Components/ui/avatar"
import { COUNTRIES, MALAYSIA_CITIES_BY_STATE, MALAYSIA_STATES } from "@/lib/address-options"

type GlRole = 'ar_account' | 'ap_account' | 'sales_account' | 'tax_payable' | 'inventory' | 'cogs_account' | 'sales_returns_account'

interface Props {
    tenant: any
    coa_assets: any[]
    coa_income: any[]
    coa_liabilities: any[]
    coa_cogs: any[]
    gl_settings: Record<GlRole, string>
    payment_reminders: boolean
}

export default function Index({ tenant, coa_assets, coa_income, coa_liabilities, coa_cogs, gl_settings, payment_reminders }: Props) {
    const { t } = useTranslation()
    const setupRequired = usePage<any>().props.auth?.company_setup_step === 'company'
    const [processing, setProcessing] = useState(false)
    const [logoPreview, setLogoPreview] = useState<string | null>(null)
    const [signaturePreview, setSignaturePreview] = useState<string | null>(null)
    const fileInputRef = useRef<HTMLInputElement>(null)
    const signatureInputRef = useRef<HTMLInputElement>(null)

    const { data, setData, post, errors } = useForm({
        name: tenant.name || "",
        email: tenant.email || "",
        phone: tenant.phone || "",
        address_1: tenant.address_1 || "",
        address_2: tenant.address_2 || "",
        city: tenant.city || "",
        state: tenant.state || "",
        postcode: tenant.postcode || "",
        country: tenant.country || "Malaysia",
        website: tenant.website || "",
        sst_number: tenant.sst_number || "",
        sst_rate: tenant.sst_rate || 6.00,
        logo: null as File | null,
        remove_logo: false,
        signature: null as File | null,
        signature_name: tenant.signature_name || "",
        remove_signature: false,
        gl_settings: {
            ar_account: gl_settings?.ar_account ?? '',
            ap_account: gl_settings?.ap_account ?? '',
            sales_account: gl_settings?.sales_account ?? '',
            tax_payable: gl_settings?.tax_payable ?? '',
            inventory: gl_settings?.inventory ?? '',
            cogs_account: gl_settings?.cogs_account ?? '',
            sales_returns_account: gl_settings?.sales_returns_account ?? '',
        } as Record<GlRole, string>,
    })

    const handleLogoChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0]
        if (file) {
            setData("logo", file)
            setData("remove_logo", false)
            const reader = new FileReader()
            reader.onloadend = () => {
                setLogoPreview(reader.result as string)
            }
            reader.readAsDataURL(file)
        }
    }

    const handleSignatureChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0]
        if (file) {
            setData("signature", file)
            setData("remove_signature", false)
            const reader = new FileReader()
            reader.onloadend = () => {
                setSignaturePreview(reader.result as string)
            }
            reader.readAsDataURL(file)
        }
    }

    const handleRemoveSignature = () => {
        setData("signature", null)
        setData("remove_signature", true)
        setSignaturePreview(null)
    }

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        setProcessing(true)
        post(route('master.settings.update'), {
            onFinish: () => setProcessing(false),
            forceFormData: true,
        })
    }

    return (
        <DashboardLayout header={t('settings.title')}>
            <Head title={t('settings.title')} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                <div className="mx-auto max-w-screen-2xl w-full">
                    <form onSubmit={handleSubmit} className="space-y-6">
                        <Tabs defaultValue="profile" className="w-full">
                            <TabsList className="w-full justify-start border-b rounded-none p-0 h-auto bg-transparent">
                                <TabsTrigger
                                    value="profile"
                                    className="rounded-none border-b-2 border-transparent data-[state=active]:border-primary data-[state=active]:bg-transparent px-4 py-2"
                                >
                                    {t('settings.companyProfile')}
                                </TabsTrigger>
                                <TabsTrigger
                                    value="accounting"
                                    className="rounded-none border-b-2 border-transparent data-[state=active]:border-primary data-[state=active]:bg-transparent px-4 py-2"
                                >
                                    {t('settings.accountingTax')}
                                </TabsTrigger>
                                <TabsTrigger
                                    value="signature"
                                    className="rounded-none border-b-2 border-transparent data-[state=active]:border-primary data-[state=active]:bg-transparent px-4 py-2"
                                >
                                    <FileSignature className="w-4 h-4 mr-2" />
                                    Digital Signature
                                </TabsTrigger>
                            </TabsList>

                            <div className="mt-6">
                                <TabsContent value="profile" className="mt-0 space-y-6">
                                    <Card>
                                        <CardHeader>
                                            <CardTitle>{t('settings.companyInfo')}</CardTitle>
                                            <CardDescription>
                                                {t('settings.companyInfoDesc')}
                                            </CardDescription>
                                        </CardHeader>
                                        {/* ... content ... */}
                                        <CardContent className="space-y-4">
                                            {/* Logo Section */}
                                            {/* Logo Section */}
                                            <div className="flex items-center gap-6 pb-6 border-b">
                                                <div
                                                    onClick={() => fileInputRef.current?.click()}
                                                    className="cursor-pointer group relative"
                                                >
                                                    <Avatar className="h-24 w-24 border-2 border-muted">
                                                        <AvatarImage src={data.remove_logo ? undefined : (logoPreview || tenant.logo_url)} className="object-cover" />
                                                        <AvatarFallback className="text-xl font-bold bg-primary/10 text-primary">
                                                            {data.name.substring(0, 2).toUpperCase()}
                                                        </AvatarFallback>
                                                    </Avatar>
                                                    <div className="absolute inset-0 bg-black/40 flex items-center justify-center opacity-0 group-hover:opacity-100 rounded-full transition-opacity">
                                                        <Camera className="text-white h-6 w-6" />
                                                    </div>
                                                </div>
                                                <div className="space-y-1">
                                                    <h3 className="font-medium leading-none">{t('settings.companyLogo')}</h3>
                                                    <p className="text-sm text-muted-foreground">
                                                        Click the avatar to upload a new logo.
                                                    </p>
                                                    <div className="flex gap-2">
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            type="button"
                                                            onClick={() => fileInputRef.current?.click()}
                                                        >
                                                            Upload New
                                                        </Button>
                                                        {!data.remove_logo && (logoPreview || tenant.logo_url) && (
                                                            <Button
                                                                variant="ghost"
                                                                size="sm"
                                                                type="button"
                                                                className="text-red-500 hover:text-red-600 hover:bg-red-50"
                                                                onClick={() => {
                                                                    setData("logo", null);
                                                                    setData("remove_logo", true);
                                                                    setLogoPreview(null);
                                                                    if (fileInputRef.current) fileInputRef.current.value = "";
                                                                }}
                                                            >
                                                                Remove
                                                            </Button>
                                                        )}
                                                    </div>
                                                </div>
                                                <input
                                                    type="file"
                                                    ref={fileInputRef}
                                                    className="hidden"
                                                    accept="image/*"
                                                    onChange={handleLogoChange}
                                                />
                                            </div>

                                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                                <div className="space-y-2">
                                                    <Label>{t('settings.companyName')}</Label>
                                                    <Input
                                                        value={data.name}
                                                        onChange={e => setData("name", e.target.value)}
                                                    />
                                                    {errors.name && <p className="text-sm text-red-500">{errors.name}</p>}
                                                </div>
                                                <div className="space-y-2">
                                                    <Label>{t('settings.registrationNo')}</Label>
                                                    <Input disabled value={tenant.ssm_number || ''} placeholder={t('settings.setDuringOnboarding')} />
                                                </div>
                                            </div>

                                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                                <div className="space-y-2">
                                                    <Label>{t('settings.email')}</Label>
                                                    <Input
                                                        type="email"
                                                        value={data.email}
                                                        onChange={e => setData("email", e.target.value)}
                                                    />
                                                </div>
                                                <div className="space-y-2">
                                                    <Label>{t('settings.phone')}{setupRequired && ' *'}</Label>
                                                    <Input
                                                        value={data.phone}
                                                        onChange={e => setData("phone", e.target.value)}
                                                        required={setupRequired}
                                                    />
                                                    {errors.phone && <p className="text-sm text-red-500">{errors.phone}</p>}
                                                </div>
                                            </div>

                                            <div className="space-y-2">
                                                <Label>{t('settings.address')}{setupRequired && ' *'}</Label>
                                                <div className="space-y-2">
                                                    <Input
                                                        value={data.address_1}
                                                        onChange={e => setData("address_1", e.target.value)}
                                                        placeholder="Address Line 1"
                                                        required={setupRequired}
                                                    />
                                                    {errors.address_1 && <p className="text-sm text-red-500">{errors.address_1}</p>}
                                                    <Input
                                                        value={data.address_2}
                                                        onChange={e => setData("address_2", e.target.value)}
                                                        placeholder="Address Line 2 (Optional)"
                                                    />
                                                    <div className="grid grid-cols-3 gap-2">
                                                        <Input
                                                            value={data.postcode}
                                                            onChange={e => setData("postcode", e.target.value)}
                                                            placeholder="Postcode"
                                                            required={setupRequired}
                                                        />
                                                        <Input
                                                            value={data.city}
                                                            onChange={e => setData("city", e.target.value)}
                                                            placeholder="City"
                                                            required={setupRequired}
                                                            list={data.country === 'Malaysia' && data.state ? 'settings-city-suggestions' : undefined}
                                                        />
                                                        {data.country === 'Malaysia' && data.state && (
                                                            <datalist id="settings-city-suggestions">
                                                                {(MALAYSIA_CITIES_BY_STATE[data.state] || []).map(city => <option key={city} value={city} />)}
                                                            </datalist>
                                                        )}
                                                        {data.country === 'Malaysia' ? (
                                                            <Select value={data.state} onValueChange={value => setData(previous => ({ ...previous, state: value, city: previous.state === value ? previous.city : '' }))} required={setupRequired}>
                                                                <SelectTrigger aria-label="State"><SelectValue placeholder="State" /></SelectTrigger>
                                                                <SelectContent>
                                                                    {data.state && !MALAYSIA_STATES.includes(data.state) && <SelectItem value={data.state}>{data.state}</SelectItem>}
                                                                    {MALAYSIA_STATES.map(state => <SelectItem key={state} value={state}>{state}</SelectItem>)}
                                                                </SelectContent>
                                                            </Select>
                                                        ) : (
                                                            <Input value={data.state} onChange={e => setData('state', e.target.value)} placeholder="State" required={setupRequired} />
                                                        )}
                                                    </div>
                                                    {(errors.postcode || errors.city || errors.state) && (
                                                        <p className="text-sm text-red-500">
                                                            {[errors.postcode, errors.city, errors.state].filter(Boolean).join(' ')}
                                                        </p>
                                                    )}
                                                    <Select value={data.country} onValueChange={value => setData(previous => ({ ...previous, country: value, state: previous.country === value ? previous.state : '', city: previous.country === value ? previous.city : '' }))}>
                                                        <SelectTrigger aria-label="Country"><SelectValue placeholder="Country" /></SelectTrigger>
                                                        <SelectContent>
                                                            {data.country && !COUNTRIES.includes(data.country) && <SelectItem value={data.country}>{data.country}</SelectItem>}
                                                            {COUNTRIES.map(country => <SelectItem key={country} value={country}>{country}</SelectItem>)}
                                                        </SelectContent>
                                                    </Select>
                                                    {errors.country && <p className="text-sm text-red-500">{errors.country}</p>}
                                                </div>
                                            </div>

                                            <div className="space-y-2">
                                                <Label>{t('settings.website')}</Label>
                                                <Input
                                                    value={data.website}
                                                    onChange={e => setData("website", e.target.value)}
                                                    placeholder="https://..."
                                                />
                                                {errors.website && <p className="text-sm text-red-500">{errors.website}</p>}
                                            </div>
                                        </CardContent>
                                    </Card>
                                </TabsContent>

                                <TabsContent value="accounting" className="mt-0 space-y-6">
                                    <Card>
                                        <CardHeader>
                                            <CardTitle>{t('settings.paymentReminders', 'Peringatan bayaran')}</CardTitle>
                                            <CardDescription>
                                                {t('settings.paymentRemindersDesc2', 'Jadual peringatan, saluran (e-mel / WhatsApp) dan susunan kata mesej kepada pelanggan.')}
                                            </CardDescription>
                                        </CardHeader>
                                        <CardContent>
                                            {/* G2-02: settings and wording live on their own pages. */}
                                            <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4">
                                                <span className="text-sm">
                                                    {payment_reminders
                                                        ? t('settings.paymentRemindersOn', 'Peringatan automatik: HIDUP')
                                                        : t('settings.paymentRemindersOff', 'Peringatan automatik: MATI')}
                                                </span>
                                                <div className="flex gap-2">
                                                    <Button type="button" variant="outline" size="sm" asChild>
                                                        <Link href={route('master.settings.reminders')}>{t('settings.reminderSettings', 'Tetapan peringatan')}</Link>
                                                    </Button>
                                                    <Button type="button" variant="outline" size="sm" asChild>
                                                        <Link href={route('master.settings.message-templates')}>{t('settings.messageTemplates', 'Templat mesej')}</Link>
                                                    </Button>
                                                </div>
                                            </div>
                                        </CardContent>
                                    </Card>

                                    <Card>
                                        <CardHeader>
                                            <CardTitle>{t('settings.taxSettings')}</CardTitle>
                                        </CardHeader>
                                        <CardContent className="space-y-4">
                                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                                <div className="space-y-2">
                                                    <Label>{t('settings.sstNumber')}</Label>
                                                    <Input
                                                        value={data.sst_number}
                                                        onChange={e => setData("sst_number", e.target.value)}
                                                    />
                                                </div>
                                                <div className="space-y-2">
                                                    <Label>{t('settings.defaultTaxRate')}</Label>
                                                    <Input
                                                        type="number"
                                                        step="0.01"
                                                        value={data.sst_rate}
                                                        onChange={e => setData("sst_rate", Number(e.target.value))}
                                                    />
                                                </div>
                                            </div>
                                        </CardContent>
                                    </Card>

                                    <Card>
                                        <CardHeader>
                                            <CardTitle>{t('settings.glMapping')}</CardTitle>
                                            <CardDescription>
                                                {t('settings.glMappingDesc')}
                                            </CardDescription>
                                        </CardHeader>
                                        <CardContent className="space-y-4">
                                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                                {([
                                                    ['ar_account', 'settings.arAccount', coa_assets],
                                                    ['sales_account', 'settings.salesAccount', coa_income],
                                                    ['tax_payable', 'settings.taxAccount', coa_liabilities],
                                                    ['ap_account', 'settings.apAccount', coa_liabilities],
                                                    ['inventory', 'settings.inventoryAccount', coa_assets],
                                                    ['cogs_account', 'settings.cogsAccount', coa_cogs],
                                                    ['sales_returns_account', 'settings.salesReturnsAccount', coa_income],
                                                ] as [GlRole, string, any[]][]).map(([role, label, accounts]) => (
                                                    <div className="space-y-2" key={role}>
                                                        <Label>{t(label)}</Label>
                                                        <Select
                                                            value={data.gl_settings[role]}
                                                            onValueChange={val => setData('gl_settings', { ...data.gl_settings, [role]: val })}
                                                        >
                                                            <SelectTrigger>
                                                                <SelectValue placeholder={t('settings.selectAccount')} />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                {accounts.map((acc: any) => (
                                                                    <SelectItem key={acc.id} value={acc.code}>
                                                                        {acc.code} - {acc.name}
                                                                    </SelectItem>
                                                                ))}
                                                            </SelectContent>
                                                        </Select>
                                                        {(errors as Record<string, string>)[`gl_settings.${role}`] && (
                                                            <p className="text-sm text-destructive">{(errors as Record<string, string>)[`gl_settings.${role}`]}</p>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                        </CardContent>
                                    </Card>
                                </TabsContent>

                                {/* Digital Signature Tab */}
                                <TabsContent value="signature" className="mt-0 space-y-6">
                                    <Card>
                                        <CardHeader>
                                            <CardTitle className="flex items-center gap-2">
                                                <FileSignature className="h-5 w-5" />
                                                Company Signature
                                            </CardTitle>
                                            <CardDescription>
                                                Upload your company's authorized signature. This signature will be used across all invoices, quotations, and other documents created under this company.
                                            </CardDescription>
                                        </CardHeader>
                                        <CardContent className="space-y-6">
                                            {/* Current Signature Display */}
                                            {(signaturePreview || (tenant.signature_url && !data.remove_signature)) && (
                                                <div className="border rounded-lg p-4 bg-muted/30">
                                                    <p className="text-sm font-medium mb-3">Current Signature:</p>
                                                    <div className="flex items-start gap-4">
                                                        <div className="border bg-white rounded-md p-4 flex-shrink-0">
                                                            <img
                                                                src={signaturePreview || tenant.signature_url}
                                                                alt="Company Signature"
                                                                className="max-w-[250px] max-h-[100px] object-contain"
                                                            />
                                                        </div>
                                                        <div className="flex-1">
                                                            {(data.signature_name || tenant.signature_name) && (
                                                                <p className="text-sm text-muted-foreground">
                                                                    Authorized Signatory: <strong>{data.signature_name || tenant.signature_name}</strong>
                                                                </p>
                                                            )}
                                                            <Button
                                                                type="button"
                                                                variant="destructive"
                                                                size="sm"
                                                                className="mt-3"
                                                                onClick={handleRemoveSignature}
                                                            >
                                                                <Trash2 className="w-4 h-4 mr-2" />
                                                                Remove Signature
                                                            </Button>
                                                        </div>
                                                    </div>
                                                </div>
                                            )}

                                            {/* Upload Section */}
                                            <div className="space-y-4">
                                                <div className="space-y-2">
                                                    <Label htmlFor="signature-upload">
                                                        {(signaturePreview || tenant.signature_url) && !data.remove_signature
                                                            ? "Replace Signature"
                                                            : "Upload Signature Image"
                                                        }
                                                    </Label>
                                                    <div className="flex items-center gap-4">
                                                        <Input
                                                            id="signature-upload"
                                                            type="file"
                                                            ref={signatureInputRef}
                                                            accept="image/png,image/jpeg,image/jpg,image/svg+xml"
                                                            onChange={handleSignatureChange}
                                                            className="max-w-md"
                                                        />
                                                    </div>
                                                    <p className="text-sm text-muted-foreground">
                                                        Accepted formats: PNG, JPG, SVG (max 2MB). Recommended size: 300x150 pixels with transparent background.
                                                    </p>
                                                    {errors.signature && <p className="text-sm text-red-500">{errors.signature}</p>}
                                                </div>

                                                <div className="space-y-2">
                                                    <Label htmlFor="signature-name">Authorized Signatory Name *</Label>
                                                    <Input
                                                        id="signature-name"
                                                        type="text"
                                                        value={data.signature_name}
                                                        onChange={e => setData("signature_name", e.target.value)}
                                                        placeholder="e.g., Ahmad bin Abdullah"
                                                        className="max-w-md"
                                                    />
                                                    <p className="text-sm text-muted-foreground">
                                                        This name will appear below the signature on documents.
                                                    </p>
                                                    {errors.signature_name && <p className="text-sm text-red-500">{errors.signature_name}</p>}
                                                </div>
                                            </div>

                                            {/* Info Box */}
                                            <div className="bg-blue-50 dark:bg-blue-950 border border-blue-200 dark:border-blue-800 rounded-lg p-4">
                                                <h4 className="font-medium text-blue-900 dark:text-blue-100 mb-2">How it works</h4>
                                                <ul className="text-sm text-blue-800 dark:text-blue-200 space-y-1">
                                                    <li>• This signature will be automatically applied to all documents (invoices, quotations, etc.)</li>
                                                    <li>• Each company has its own separate signature</li>
                                                    <li>• You can also add individual signatures per document if needed</li>
                                                    <li>• The signature will appear in PDFs and printed documents</li>
                                                </ul>
                                            </div>
                                        </CardContent>
                                    </Card>
                                </TabsContent>
                            </div>

                        </Tabs>

                        <div className="flex justify-end space-x-4">
                            <Button type="button" variant="outline" onClick={() => window.history.back()}>
                                {t('master.cancel')}
                            </Button>
                            <Button type="submit" disabled={processing}>
                                {processing && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                                {t('settings.save')}
                            </Button>
                        </div>
                    </form>
                </div>
            </div>
        </DashboardLayout>
    )
}
