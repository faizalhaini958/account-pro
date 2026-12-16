import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { DataTable } from "@/Components/ui/data-table"
import { productColumns } from "./columns"
import { EditProductModal } from "./EditProductModal"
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
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Checkbox } from "@/Components/ui/checkbox"
import { usePermissions } from "@/hooks/use-permissions"
import { formatCurrency } from "@/lib/format"

export default function Index({ products, categories, editingProductId = null }: { products: any; categories: any[]; editingProductId?: number | null }) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [open, setOpen] = useState(false)
    const [editingId, setEditingId] = useState<number | null>(editingProductId)
    const [viewingId, setViewingId] = useState<number | null>(null)
    const editingProduct = products.data.find((product: { id: number }) => product.id === editingId)
    const viewingProduct = products.data.find((product: { id: number }) => product.id === viewingId)
    const closeEdit = () => {
        setEditingId(null)
        if (editingProductId && window.location.pathname.endsWith(`/products/${editingProductId}/edit`)) {
            router.get(route('master.products.index'))
        }
    }
    const [importOpen, setImportOpen] = useState(false)
    const [importFile, setImportFile] = useState<File | null>(null)
    const [importError, setImportError] = useState("")
    const [importing, setImporting] = useState(false)
    const { data, setData, post, processing, errors, reset } = useForm({
        name: "",
        sku: "",
        type: "product",
        retail_price: "",
        purchase_cost: "",
        description: "",
        track_inventory: true,
        current_stock: "0",
        is_active: true,
        product_category_id: "",
    })

    const handleBulkDelete = (selectedProducts: any[]) => {
        if (confirm(t('master.bulkDeleteConfirm', { count: selectedProducts.length }))) {
            const ids = selectedProducts.map(p => p.id)
            router.delete(route('master.products.destroy', ids[0]), {
                data: { ids },
                preserveScroll: true,
            })
        }
    }

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        post(route('master.products.store'), {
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
        router.post(route('inventory.products.import'), { file: importFile }, {
            forceFormData: true,
            onError: (errors) => setImportError(errors.file || "Import failed."),
            onSuccess: () => { setImportOpen(false); setImportFile(null) },
            onFinish: () => setImporting(false),
        })
    }

    return (
        <DashboardLayout header={t('products.title')}>
            <Head title={t('products.title')} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                <div className="flex items-center justify-between space-y-2">
                    <h2 className="text-3xl font-bold tracking-tight">{t('products.title')}</h2>
                    <div className="flex items-center space-x-2">
                        {can('inventory.create') && <Dialog open={importOpen} onOpenChange={setImportOpen}>
                            <DialogTrigger asChild><Button variant="outline"><Upload className="mr-2 h-4 w-4" />Import CSV / Excel</Button></DialogTrigger>
                            <DialogContent>
                                <DialogHeader><DialogTitle>Import inventory</DialogTitle><DialogDescription>Download a template, fill one item per row, then upload it. Existing SKUs and invalid rows stop the whole import. Opening stock creates stock and ledger entries.</DialogDescription></DialogHeader>
                                <div className="flex gap-4 text-sm">
                                    <a className="underline" href={route('inventory.products.import-template', 'xlsx')}>Excel template</a>
                                    <a className="underline" href={route('inventory.products.import-template', 'csv')}>CSV template</a>
                                </div>
                                <form onSubmit={handleImport} className="space-y-4">
                                    <div><Label htmlFor="inventory-file">Completed template</Label><Input id="inventory-file" type="file" accept=".csv,.xls,.xlsx" required onChange={(e) => setImportFile(e.target.files?.[0] || null)} /></div>
                                    {importError && <p className="text-sm text-red-500" role="alert">{importError}</p>}
                                    <DialogFooter><Button type="submit" disabled={!importFile || importing}>{importing ? 'Importing…' : 'Import items'}</Button></DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>}
                        <Dialog open={open} onOpenChange={setOpen}>
                            {can('inventory.create') && (
                            <DialogTrigger asChild>
                                <Button>
                                    <Plus className="mr-2 h-4 w-4" />
                                    {t('products.new')}
                                </Button>
                            </DialogTrigger>
                            )}
                            <DialogContent className="max-w-2xl max-h-[90vh] overflow-y-auto">
                                <DialogHeader>
                                    <DialogTitle>{t('products.createTitle')}</DialogTitle>
                                    <DialogDescription>
                                        {t('products.createDesc')}
                                    </DialogDescription>
                                </DialogHeader>
                                <form onSubmit={handleSubmit} className="space-y-4">
                                    <div className="space-y-4">
                                        <div>
                                            <Label htmlFor="name">{t('products.name')} *</Label>
                                            <Input
                                                id="name"
                                                value={data.name}
                                                onChange={(e) => setData("name", e.target.value)}
                                                placeholder={t('products.namePlaceholder')}
                                                required
                                            />
                                            {errors.name && <p className="text-sm text-red-500">{errors.name}</p>}
                                        </div>

                                        <div className="grid grid-cols-2 gap-4">
                                            <div>
                                                <Label htmlFor="sku">{t('products.sku')}</Label>
                                                <Input
                                                    id="sku"
                                                    value={data.sku}
                                                    onChange={(e) => setData("sku", e.target.value)}
                                                    placeholder={t('products.skuPlaceholder')}
                                                />
                                                {errors.sku && <p className="text-sm text-red-500">{errors.sku}</p>}
                                            </div>

                                            <div>
                                                <Label htmlFor="type">{t('products.type')}</Label>
                                                <Select value={data.type} onValueChange={(val) => setData("type", val)}>
                                                    <SelectTrigger>
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="product">{t('products.type.product')}</SelectItem>
                                                        <SelectItem value="service">{t('products.type.service')}</SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        </div>

                                        <div className="grid grid-cols-2 gap-4">
                                            <div>
                                                <Label htmlFor="retail_price">{t('products.retailPrice')} *</Label>
                                                <Input
                                                    id="retail_price"
                                                    type="number"
                                                    step="0.01"
                                                    value={data.retail_price}
                                                    onChange={(e) => setData("retail_price", e.target.value)}
                                                    required
                                                />
                                                {errors.retail_price && <p className="text-sm text-red-500">{errors.retail_price}</p>}
                                            </div>

                                            <div>
                                                <Label htmlFor="purchase_cost">{t('products.purchaseCost')} *</Label>
                                                <Input
                                                    id="purchase_cost"
                                                    type="number"
                                                    step="0.01"
                                                    value={data.purchase_cost}
                                                    onChange={(e) => setData("purchase_cost", e.target.value)}
                                                    required
                                                />
                                                {errors.purchase_cost && <p className="text-sm text-red-500">{errors.purchase_cost}</p>}
                                            </div>
                                        </div>

                                        <div>
                                            <Label htmlFor="description">{t('products.description')}</Label>
                                            <Textarea
                                                id="description"
                                                value={data.description}
                                                onChange={(e) => setData("description", e.target.value)}
                                                placeholder={t('products.descriptionPlaceholder')}
                                                rows={2}
                                            />
                                        </div>

                                        {data.type === "product" && <div className="flex items-center space-x-2">
                                            <Checkbox
                                                id="track_inventory"
                                                checked={data.track_inventory}
                                                onCheckedChange={(checked) => setData("track_inventory", !!checked)}
                                            />
                                            <Label htmlFor="track_inventory">{t('products.trackInventory')}</Label>
                                        </div>}

                                        <div>
                                            <Label htmlFor="product_category_id">{t('products.category')}</Label>
                                            <Select
                                                value={data.product_category_id || "none"}
                                                onValueChange={(val) => setData("product_category_id", val === "none" ? "" : val)}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue placeholder={t('products.selectCategory')} />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="none">{t('inventoryValuation.uncategorized', 'Uncategorized')}</SelectItem>
                                                    {categories?.map((cat: any) => (
                                                        <SelectItem key={cat.id} value={cat.id.toString()}>
                                                            {cat.name}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>

                                        {data.type === "product" && data.track_inventory && (
                                            <div>
                                                <Label htmlFor="current_stock">{t('products.currentStock')}</Label>
                                                <Input
                                                    id="current_stock"
                                                    type="number"
                                                    value={data.current_stock}
                                                    onChange={(e) => setData("current_stock", e.target.value)}
                                                />
                                            </div>
                                        )}

                                        <div className="flex items-center space-x-2">
                                            <Checkbox
                                                id="is_active"
                                                checked={data.is_active}
                                                onCheckedChange={(checked) => setData("is_active", !!checked)}
                                            />
                                            <Label htmlFor="is_active">{t('master.isActive')}</Label>
                                        </div>
                                    </div>

                                    <DialogFooter>
                                        <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                            {t('master.cancel')}
                                        </Button>
                                        <Button type="submit" disabled={processing}>
                                            {t('products.createTitle')}
                                        </Button>
                                    </DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>
                    </div>
                </div>

                <div className="hidden h-full flex-1 flex-col space-y-8 md:flex">
                    <DataTable
                        columns={productColumns(categories, (product) => setViewingId(product.id), (product) => setEditingId(product.id))}
                        data={products.data}
                        onBulkDelete={can('inventory.delete') ? handleBulkDelete : undefined}
                    />
                </div>
                {editingProduct && <EditProductModal key={editingProduct.id} product={editingProduct} categories={categories} onClose={closeEdit} />}
                <Dialog open={!!viewingProduct} onOpenChange={(isOpen) => { if (!isOpen) setViewingId(null) }}>
                    <DialogContent className="max-w-lg">
                        <DialogHeader>
                            <DialogTitle>{viewingProduct?.name}</DialogTitle>
                            <DialogDescription>{t('products.details', 'Product Details')}</DialogDescription>
                        </DialogHeader>
                        {viewingProduct && <dl className="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                            <div><dt className="text-muted-foreground">{t('products.category')}</dt><dd>{categories.find((category) => category.id === viewingProduct.category_id)?.name ?? t('inventoryValuation.uncategorized', 'Uncategorized')}</dd></div>
                            <div><dt className="text-muted-foreground">{t('products.type')}</dt><dd>{t(`products.type.${viewingProduct.type}`)}</dd></div>
                            <div><dt className="text-muted-foreground">{t('products.sku')}</dt><dd>{viewingProduct.sku || '—'}</dd></div>
                            <div><dt className="text-muted-foreground">{t('master.status')}</dt><dd>{viewingProduct.is_active ? t('master.isActive') : t('master.inactive')}</dd></div>
                            <div><dt className="text-muted-foreground">{t('products.retailPrice')}</dt><dd>{formatCurrency(Number(viewingProduct.retail_price))}</dd></div>
                            <div><dt className="text-muted-foreground">{t('products.purchaseCost')}</dt><dd>{formatCurrency(Number(viewingProduct.purchase_cost))}</dd></div>
                            {viewingProduct.type === 'product' && viewingProduct.track_inventory && <div><dt className="text-muted-foreground">{t('products.currentStock')}</dt><dd>{Number(viewingProduct.current_stock)}</dd></div>}
                            {viewingProduct.description && <div className="col-span-2"><dt className="text-muted-foreground">{t('products.description')}</dt><dd className="whitespace-pre-wrap">{viewingProduct.description}</dd></div>}
                        </dl>}
                    </DialogContent>
                </Dialog>
            </div>
        </DashboardLayout>
    )
}
