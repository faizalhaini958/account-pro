import { useForm as useInertiaForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { ColumnDef } from "@tanstack/react-table"
import { Badge } from "@/Components/ui/badge"
import { Checkbox } from "@/Components/ui/checkbox"
import { Button } from "@/Components/ui/button"
import { Eye, Pencil, Trash2, ArrowUpDown } from "lucide-react"
import { formatCurrency } from "@/lib/format"
import { usePermissions } from "@/hooks/use-permissions"

export type Product = {
    id: number
    name: string
    sku: string
    type: 'product' | 'service'
    retail_price: number
    purchase_cost: number
    current_stock: number
    is_active: boolean
    category_id: number | null
    description: string | null
    track_inventory: boolean
}

export const productColumns = (
    categories: Array<{ id: number; name: string }>,
    onView: (product: Product) => void,
    onEdit: (product: Product) => void,
): ColumnDef<Product>[] => [
    {
        accessorKey: "name",
        header: ({ column }) => {
            const { t } = useTranslation()
            return (
                <Button
                    variant="ghost"
                    onClick={() => column.toggleSorting(column.getIsSorted() === "asc")}
                >
                    {t('products.name')}
                    <ArrowUpDown className="ml-2 h-4 w-4" />
                </Button>
            )
        },
    },
    {
        accessorKey: "sku",
        header: () => {
            const { t } = useTranslation()
            return t('products.sku')
        },
        cell: ({ row }) => <span className="font-mono">{row.getValue("sku") || '-'}</span>
    },
    {
        accessorKey: "type",
        header: () => {
            const { t } = useTranslation()
            return t('products.type')
        },
        cell: ({ row }) => {
            const { t } = useTranslation()
            const type = row.getValue("type") as string
            return <span className="capitalize">{t(`products.type.${type}`)}</span>
        }
    },
    {
        accessorKey: "category_id",
        header: () => {
            const { t } = useTranslation()
            return t('products.category')
        },
        cell: ({ row }) => {
            const { t } = useTranslation()
            return categories.find((category) => category.id === row.original.category_id)?.name
                ?? t('inventoryValuation.uncategorized', 'Uncategorized')
        },
    },
    {
        accessorKey: "retail_price",
        header: ({ column }) => {
            const { t } = useTranslation()
            return <div className="text-right">{t('products.retailPrice')}</div>
        },
        cell: ({ row }) => {
            const amount = parseFloat(row.getValue("retail_price"))
            return <div className="text-right font-medium">{formatCurrency(amount)}</div>
        },
    },
    {
        accessorKey: "current_stock",
        header: ({ column }) => {
            const { t } = useTranslation()
            return <div className="text-right">{t('products.currentStock')}</div>
        },
        cell: ({ row }) => {
            if (row.original.type === 'service') return <div className="text-right">—</div>
            const stock = parseFloat(row.getValue("current_stock"))
            return <div className="text-right font-medium">{stock}</div>
        },
    },
    {
        accessorKey: "is_active",
        header: () => {
            const { t } = useTranslation()
            return t('master.status')
        },
        cell: ({ row }) => {
            const { t } = useTranslation()
            return (
                <Badge variant={row.getValue("is_active") ? "default" : "secondary"}>
                    {row.getValue("is_active") ? t('master.isActive') : t('master.inactive')}
                </Badge>
            )
        },
    },
    {
        id: "actions",
        cell: ({ row }) => {
            const product = row.original

            return <ActionCell product={product} onView={onView} onEdit={onEdit} />
        },
    },
]

const ActionCell = ({ product, onView, onEdit }: { product: Product; onView: (product: Product) => void; onEdit: (product: Product) => void }) => {
    const { delete: destroy } = useInertiaForm({})
    const { t } = useTranslation()
    const { can } = usePermissions()

    const handleDelete = () => {
        if (confirm(t('products.deleteConfirm'))) {
            destroy(route("master.products.destroy", product.id))
        }
    }

    return (
        <div className="flex items-center justify-end gap-1 whitespace-nowrap">
            <Button type="button" variant="ghost" size="icon" className="h-8 w-8" aria-label={t('common.view')} title={t('common.view')} onClick={() => onView(product)}>
                <Eye className="h-4 w-4" />
            </Button>
            {can('inventory.edit') && <Button type="button" variant="ghost" size="icon" className="h-8 w-8" aria-label={t('master.edit')} title={t('master.edit')} onClick={() => onEdit(product)}>
                <Pencil className="h-4 w-4" />
            </Button>}
            {can('inventory.delete') && <Button type="button" variant="ghost" size="icon" className="h-8 w-8 text-destructive hover:text-destructive" aria-label={t('master.delete')} title={t('master.delete')} onClick={handleDelete}>
                <Trash2 className="h-4 w-4" />
            </Button>}
        </div>
    )
}
