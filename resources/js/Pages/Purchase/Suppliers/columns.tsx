import { TableRowAction } from '@/Components/TableRowAction'
"use client"

import { Link, useForm as useInertiaForm } from "@inertiajs/react"
import { ColumnDef } from "@tanstack/react-table"
import { Badge } from "@/Components/ui/badge"
import { Checkbox } from "@/Components/ui/checkbox"
import { Button } from "@/Components/ui/button"
import { MoreHorizontal, ArrowUpDown } from "lucide-react"
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu"
import { useTranslation } from "react-i18next";
import { usePermissions } from "@/hooks/use-permissions"

export type Supplier = {
    id: number
    name: string
    company_name?: string
    email?: string
    phone?: string
    city?: string
    is_active: boolean
}

export const columns: ColumnDef<Supplier>[] = [

    {
        accessorKey: "name",
        header: ({ column }) => {
            const { t } = useTranslation();
            return (
                <Button
                    variant="ghost"
                    onClick={() => column.toggleSorting(column.getIsSorted() === "asc")}
                >
                    {t('suppliers.contactName')}
                    <ArrowUpDown className="ml-2 h-4 w-4" />
                </Button>
            )
        },
        cell: ({ row }) => {
            const supplier = row.original
            return (
                <div>
                    <div className="font-medium">{supplier.name}</div>
                    {supplier.company_name && (
                        <div className="text-sm text-muted-foreground">{supplier.company_name}</div>
                    )}
                </div>
            )
        },
    },
    {
        accessorKey: "email",
        header: () => {
            const { t } = useTranslation();
            return t('suppliers.contact')
        },
        cell: ({ row }) => {
            const supplier = row.original
            return (
                <div className="text-sm">
                    <div>{supplier.email}</div>
                    <div className="text-muted-foreground">{supplier.phone}</div>
                </div>
            )
        },
    },
    {
        accessorKey: "city",
        header: () => {
            const { t } = useTranslation();
            return t('suppliers.location')
        },
    },
    {
        accessorKey: "is_active",
        header: () => {
            const { t } = useTranslation();
            return t('suppliers.status')
        },
        cell: ({ row }) => {
            const { t } = useTranslation();
            return row.original.is_active ?
                <Badge variant="outline" className="bg-green-50 text-green-700 border-green-200">{t('user.active')}</Badge> :
                <Badge variant="outline" className="bg-gray-50 text-gray-700 border-gray-200">Inactive</Badge>
        },
    },
    {
        id: "actions",
        cell: ({ row }) => {
            const supplier = row.original

            return <ActionCell supplier={supplier} />
        },
    },
]

const ActionCell = ({ supplier }: { supplier: Supplier }) => {
    const { delete: destroy } = useInertiaForm({})
    const { t } = useTranslation();
    const { can } = usePermissions()

    const handleDelete = () => {
        if (confirm(t('suppliers.deleteConfirmation'))) {
            destroy(route("purchase.suppliers.destroy", supplier.id))
        }
    }

    if (!can('purchases.edit') && !can('purchases.delete')) return null

    return (
        <div className="flex items-center justify-end gap-1">{can('purchases.edit') && <TableRowAction kind="edit" label={t('common.edit')} href={route('purchase.suppliers.edit', supplier.id)} />}{can('purchases.delete') && <TableRowAction kind="delete" label={t('common.delete')} onClick={handleDelete} />}</div>
    )
}
