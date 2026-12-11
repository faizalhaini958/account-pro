import { ColumnDef } from "@tanstack/react-table"
import { Badge } from "@/Components/ui/badge"
import { Button } from "@/Components/ui/button"
import { Checkbox } from "@/Components/ui/checkbox"
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu"
import { MoreHorizontal, Pencil, Trash2, Eye } from "lucide-react"
import { Link, router } from "@inertiajs/react"
import { formatCurrency, formatDate } from "@/lib/format"
import { usePermissions } from "@/hooks/use-permissions"

export type Asset = {
    id: number
    asset_code: string
    name: string
    serial_number?: string
    purchase_date: string
    purchase_cost: number
    current_book_value: number
    accumulated_depreciation: number
    depreciation_method: string
    depreciation_method_label: string
    status: 'active' | 'inactive' | 'disposed' | 'sold' | 'written_off' | 'fully_depreciated'
    status_label: string
    category?: { id: number; name: string; code: string }
    location?: { id: number; name: string; code: string }
    assigned_user?: { id: number; name: string }
}

const statusColors: Record<string, string> = {
    active: 'bg-green-100 text-green-800',
    inactive: 'bg-gray-100 text-gray-800',
    disposed: 'bg-red-100 text-red-800',
    sold: 'bg-blue-100 text-blue-800',
    written_off: 'bg-orange-100 text-orange-800',
    fully_depreciated: 'bg-yellow-100 text-yellow-800',
}

export const columns: ColumnDef<Asset>[] = [
    {
        id: "select",
        header: ({ table }) => (
            <Checkbox
                checked={table.getIsAllPageRowsSelected()}
                onCheckedChange={(value) => table.toggleAllPageRowsSelected(!!value)}
                aria-label="Select all"
            />
        ),
        cell: ({ row }) => (
            <Checkbox
                checked={row.getIsSelected()}
                onCheckedChange={(value) => row.toggleSelected(!!value)}
                aria-label="Select row"
            />
        ),
        enableSorting: false,
        enableHiding: false,
    },
    {
        accessorKey: "asset_code",
        header: "Code",
        cell: ({ row }) => (
            <Link href={route('assets.show', row.original.id)} className="font-medium text-primary hover:underline">
                {row.getValue("asset_code")}
            </Link>
        ),
    },
    {
        accessorKey: "name",
        header: "Name",
        cell: ({ row }) => (
            <div>
                <div className="font-medium">{row.getValue("name")}</div>
                {row.original.serial_number && (
                    <div className="text-sm text-muted-foreground">S/N: {row.original.serial_number}</div>
                )}
            </div>
        ),
    },
    {
        accessorKey: "category.name",
        header: "Category",
        cell: ({ row }) => row.original.category?.name || "-",
    },
    {
        accessorKey: "location.name",
        header: "Location",
        cell: ({ row }) => row.original.location?.name || "-",
    },
    {
        accessorKey: "purchase_cost",
        header: () => <div className="text-right">Cost</div>,
        cell: ({ row }) => (
            <div className="text-right font-medium">
                {formatCurrency(row.getValue("purchase_cost"))}
            </div>
        ),
    },
    {
        accessorKey: "current_book_value",
        header: () => <div className="text-right">Book Value</div>,
        cell: ({ row }) => (
            <div className="text-right">
                {formatCurrency(row.getValue("current_book_value"))}
            </div>
        ),
    },
    {
        accessorKey: "status",
        header: "Status",
        cell: ({ row }) => {
            const status = row.original.status
            return (
                <Badge className={statusColors[status] || 'bg-gray-100 text-gray-800'}>
                    {row.original.status_label}
                </Badge>
            )
        },
    },
    {
        id: "actions",
        enableHiding: false,
        cell: ({ row }) => <AssetRowActions asset={row.original} />,
    },
]

function AssetRowActions({ asset }: { asset: Asset }) {
    const { can } = usePermissions()

    const handleDelete = () => {
        if (confirm("Are you sure you want to delete this asset?")) {
            router.delete(route('assets.destroy', asset.id))
        }
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" className="h-8 w-8 p-0">
                    <span className="sr-only">Open menu</span>
                    <MoreHorizontal className="h-4 w-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuLabel>Actions</DropdownMenuLabel>
                <DropdownMenuItem asChild>
                    <Link href={route('assets.show', asset.id)}>
                        <Eye className="mr-2 h-4 w-4" />
                        View
                    </Link>
                </DropdownMenuItem>
                {can('assets.edit') && (
                <DropdownMenuItem asChild>
                    <Link href={route('assets.edit', asset.id)}>
                        <Pencil className="mr-2 h-4 w-4" />
                        Edit
                    </Link>
                </DropdownMenuItem>
                )}
                {can('assets.delete') && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onClick={handleDelete} className="text-red-600">
                            <Trash2 className="mr-2 h-4 w-4" />
                            Delete
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    )
}
