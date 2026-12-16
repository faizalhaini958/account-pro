import { AddressSuggestions } from "@/Components/AddressSuggestions"
import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { DataTable } from "@/Components/ui/data-table"
import { customerColumns, type Customer } from "./columns"
import { CustomerDetailsModal } from "./CustomerDetailsModal"
import { Button } from "@/Components/ui/button"
import { Plus, Upload } from "lucide-react"
import { useState } from "react"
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
import { Switch } from "@/Components/ui/switch"
import { usePermissions } from "@/hooks/use-permissions"

export default function Index({ customers, filters }: { customers: any; filters: { search: string } }) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [open, setOpen] = useState(false)
    const [search, setSearch] = useState(filters.search ?? '')
    const [importOpen, setImportOpen] = useState(false)
    const [importFile, setImportFile] = useState<File | null>(null)
    const [importError, setImportError] = useState("")
    const [importing, setImporting] = useState(false)
    const [selectedCustomer, setSelectedCustomer] = useState<Customer | null>(null)
    const [customerMode, setCustomerMode] = useState<'view' | 'edit'>('view')
    const { data, setData, post, processing, errors, reset } = useForm({
        name: "",
        code: "",
        email: "",
        phone: "",
        address: "",
        city: "",
        state: "",
        postal_code: "",
        country: "Malaysia",
        tax_identification_number: "",
        credit_limit: "",
        credit_days: "",
        is_active: true,
    })

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        post(route('master.customers.store'), {
            onSuccess: () => {
                setOpen(false)
                reset()
            },
        })
    }

    const handleImport = (e: React.FormEvent) => {
        e.preventDefault()
        if (!importFile) return
        setImportError("")
        setImporting(true)
        router.post(route('sales.customers.import'), { file: importFile }, {
            forceFormData: true,
            onError: (errors) => setImportError(errors.file || t('customers.importFailed')),
            onSuccess: () => { setImportOpen(false); setImportFile(null) },
            onFinish: () => setImporting(false),
        })
    }

    return (
        <DashboardLayout header={t('customers.title')}>
            <Head title={t('customers.title')} />
            {selectedCustomer && <CustomerDetailsModal
                key={`${selectedCustomer.id}-${customerMode}`}
                customer={selectedCustomer}
                mode={customerMode}
                onModeChange={setCustomerMode}
                onClose={() => setSelectedCustomer(null)}
            />}

            <div className="flex-1 space-y-4 p-8 pt-6">
                <div className="flex items-center justify-between space-y-2">
                    <h2 className="text-3xl font-bold tracking-tight">{t('customers.title')}</h2>
                    <div className="flex items-center space-x-2">
                        {can('sales.create') && <Dialog open={importOpen} onOpenChange={setImportOpen}>
                            <DialogTrigger asChild><Button variant="outline"><Upload className="mr-2 h-4 w-4" />{t('customers.importButton')}</Button></DialogTrigger>
                            <DialogContent>
                                <DialogHeader><DialogTitle>{t('customers.importTitle')}</DialogTitle><DialogDescription>{t('customers.importDescription')}</DialogDescription></DialogHeader>
                                <div className="flex gap-4 text-sm">
                                    <a className="underline" href={route('sales.customers.import-template', 'xlsx')}>{t('customers.excelTemplate')}</a>
                                    <a className="underline" href={route('sales.customers.import-template', 'csv')}>{t('customers.csvTemplate')}</a>
                                </div>
                                <form onSubmit={handleImport} className="space-y-4">
                                    <div><Label htmlFor="customer-import-file">{t('customers.completedTemplate')}</Label><Input id="customer-import-file" type="file" accept=".csv,.xls,.xlsx" required onChange={(e) => setImportFile(e.target.files?.[0] || null)} /></div>
                                    {importError && <p className="text-sm text-red-500" role="alert">{importError}</p>}
                                    <DialogFooter><Button type="submit" disabled={!importFile || importing}>{importing ? t('customers.importing') : t('customers.importTitle')}</Button></DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>}
                        <Dialog open={open} onOpenChange={setOpen}>
                            {can('sales.create') && (
                            <DialogTrigger asChild>
                                <Button>
                                    <Plus className="mr-2 h-4 w-4" />
                                    {t('customers.new')}
                                </Button>
                            </DialogTrigger>
                            )}
                            <DialogContent className="max-w-3xl max-h-[90vh] overflow-y-auto">
                                <DialogHeader>
                                    <DialogTitle>{t('customers.createTitle')}</DialogTitle>
                                    <DialogDescription>
                                        {t('customers.createDesc')}
                                    </DialogDescription>
                                </DialogHeader>
                                <form onSubmit={handleSubmit} className="space-y-6">
                                    <div className="space-y-4">
                                        <div className="grid grid-cols-2 gap-4">
                                            <div className="col-span-2">
                                                <Label htmlFor="phone">{t('customers.phone')} *</Label>
                                                <Input
                                                    id="phone"
                                                    type="tel"
                                                    required
                                                    value={data.phone}
                                                    onChange={(e) => setData("phone", e.target.value)}
                                                />
                                                {errors.phone && <p className="text-sm text-red-500">{errors.phone}</p>}
                                            </div>

                                            <div className="col-span-2">
                                                <Label htmlFor="name">{t('customers.name')} *</Label>
                                                <Input
                                                    id="name"
                                                    value={data.name}
                                                    onChange={(e) => setData("name", e.target.value)}
                                                    required
                                                />
                                                {errors.name && <p className="text-sm text-red-500">{errors.name}</p>}
                                            </div>

                                            <div>
                                                <Label htmlFor="code">{t('customers.code')}</Label>
                                                <Input
                                                    id="code"
                                                    value={data.code}
                                                    onChange={(e) => setData("code", e.target.value)}
                                                    placeholder={t('customers.codePlaceholder')}
                                                />
                                                {errors.code && <p className="text-sm text-red-500">{errors.code}</p>}
                                            </div>

                                            <div>
                                                <Label htmlFor="tax_identification_number">{t('customers.taxId')}</Label>
                                                <Input
                                                    id="tax_identification_number"
                                                    value={data.tax_identification_number}
                                                    onChange={(e) => setData("tax_identification_number", e.target.value)}
                                                />
                                            </div>

                                            <div>
                                                <Label htmlFor="email">{t('customers.email')}</Label>
                                                <Input
                                                    id="email"
                                                    type="email"
                                                    value={data.email}
                                                    onChange={(e) => setData("email", e.target.value)}
                                                />
                                                {errors.email && <p className="text-sm text-red-500">{errors.email}</p>}
                                            </div>


                                            <div className="col-span-2">
                                                <AddressSuggestions prefix="customer-create" country={data.country} state={data.state} />
                                                <Label htmlFor="address">{t('customers.address')}</Label>
                                                <Textarea
                                                    id="address"
                                                    value={data.address}
                                                    onChange={(e) => setData("address", e.target.value)}
                                                    rows={2}
                                                />
                                            </div>

                                            <div>
                                                <Label htmlFor="city">{t('customers.city')}</Label>
                                                <Input
                                                    id="city"
                                                    list="customer-create-cities"
                                                    value={data.city}
                                                    onChange={(e) => setData("city", e.target.value)}
                                                />
                                            </div>

                                            <div>
                                                <Label htmlFor="postal_code">{t('customers.postalCode')}</Label>
                                                <Input
                                                    id="postal_code"
                                                    value={data.postal_code}
                                                    onChange={(e) => setData("postal_code", e.target.value)}
                                                />
                                            </div>

                                            <div>
                                                <Label htmlFor="state">{t('customers.state')}</Label>
                                                <Input
                                                    id="state"
                                                    list="customer-create-states"
                                                    value={data.state}
                                                    onChange={(e) => setData("state", e.target.value)}
                                                />
                                            </div>

                                            <div>
                                                <Label htmlFor="country">{t('customers.country')}</Label>
                                                <Input
                                                    id="country"
                                                    list="customer-create-countries"
                                                    value={data.country}
                                                    onChange={(e) => setData("country", e.target.value)}
                                                />
                                            </div>

                                            <div>
                                                <Label htmlFor="credit_limit">{t('customers.creditLimit')}</Label>
                                                <Input
                                                    id="credit_limit"
                                                    type="number"
                                                    value={data.credit_limit}
                                                    onChange={(e) => setData("credit_limit", e.target.value)}
                                                />
                                            </div>

                                            <div>
                                                <Label htmlFor="credit_days">{t('customers.creditDays')}</Label>
                                                <Input
                                                    id="credit_days"
                                                    type="number"
                                                    value={data.credit_days}
                                                    onChange={(e) => setData("credit_days", e.target.value)}
                                                />
                                            </div>

                                            <div className="col-span-2 flex items-center space-x-2">
                                                <Switch
                                                    id="is_active"
                                                    checked={data.is_active}
                                                    onCheckedChange={(checked) => setData("is_active", checked)}
                                                />
                                                <Label htmlFor="is_active">{t('master.isActiveStatus')}</Label>
                                            </div>
                                        </div>
                                    </div>

                                    <DialogFooter>
                                        <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                            {t('master.cancel')}
                                        </Button>
                                        <Button type="submit" disabled={processing}>
                                            {t('customers.createTitle')}
                                        </Button>
                                    </DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>
                    </div>
                </div>

                <form className="flex gap-2" onSubmit={(e) => {
                    e.preventDefault()
                    router.get(route('master.customers.index'), search.trim() ? { search: search.trim() } : {}, { preserveState: true })
                }}>
                    <Input aria-label="Search customers by phone or name" placeholder="Search phone number or name" value={search} onChange={(e) => setSearch(e.target.value)} />
                    <Button type="submit">Search</Button>
                </form>
                <div className="h-full flex-1 flex-col space-y-8">
                    <DataTable
                        columns={customerColumns(
                            customer => { setSelectedCustomer(customer); setCustomerMode('view') },
                            customer => { setSelectedCustomer(customer); setCustomerMode('edit') },
                        )}
                        data={customers.data}
                    />
                    <div className="flex items-center justify-between text-sm text-muted-foreground">
                        <span>{customers.total} customers</span>
                        <div className="flex gap-2">
                            {customers.prev_page_url && <Link href={customers.prev_page_url} preserveState><Button variant="outline">Previous</Button></Link>}
                            {customers.next_page_url && <Link href={customers.next_page_url} preserveState><Button variant="outline">Next</Button></Link>}
                        </div>
                    </div>
                </div>
            </div>
        </DashboardLayout>
    )
}
