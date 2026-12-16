import { TableRowAction } from '@/Components/TableRowAction'
"use client"

import { Link, useForm as useInertiaForm } from "@inertiajs/react"
import { ColumnDef } from "@tanstack/react-table"
import { Badge } from "@/Components/ui/badge"
import { Checkbox } from "@/Components/ui/checkbox"
import { Button } from "@/Components/ui/button"
import { MoreHorizontal, ArrowUpDown } from "lucide-react"
import { formatCurrency } from "@/lib/format"
import { format } from "date-fns"
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu"
import { useTranslation } from "react-i18next"
import { usePermissions } from "@/hooks/use-permissions"
import { cn } from "@/lib/utils"

export type PurchaseInvoice = {
    id: number
    date: string
    due_date: string
    number: string
    supplier_invoice_number: string | null
    total: number
    outstanding_amount: number
    status: 'draft' | 'posted' | 'partial' | 'paid' | 'void' | 'overdue'
    supplier: {
        name: string
    }
}

export const columns: ColumnDef<PurchaseInvoice>[] = [

    {
        accessorKey: "date",
        header: ({ column }) => {
            const { t } = useTranslation()
            return (
                <Button
                    variant="ghost"
                    onClick={() => column.toggleSorting(column.getIsSorted() === "asc")}
                >
                    {t('purchaseInvoices.date')}
                    <ArrowUpDown className="ml-2 h-4 w-4" />
                </Button>
            )
        },
        cell: ({ row }) => {
            const date = new Date(row.getValue("date"))
            return <div>{format(date, "dd/MM/yyyy")}</div>
        },
    },
    {
        accessorKey: "number",
        header: ({ column }) => {
            const { t } = useTranslation()
            return t('purchaseInvoices.number')
        },
        cell: ({ row }) => (
            <div>
                <div className="font-mono font-medium">{row.original.number}</div>
                {row.original.supplier_invoice_number && (
                    <div className="text-xs text-muted-foreground">{row.original.supplier_invoice_number}</div>
                )}
            </div>
        ),
    },
    {
        accessorKey: "supplier.name",
        header: ({ column }) => {
            const { t } = useTranslation()
            return t('purchaseInvoices.supplier')
        },
    },
    {
        accessorKey: "due_date",
        header: ({ column }) => {
            const { t } = useTranslation()
            return t('purchaseInvoices.dueDate')
        },
        cell: ({ row }) => {
            const date = new Date(row.getValue("due_date"))
            return <div className="text-muted-foreground text-sm">{format(date, "dd/MM/yyyy")}</div>
        }
    },
    {
        accessorKey: "total",
        header: ({ column }) => {
            const { t } = useTranslation()
            return (
                <div className="text-right">
                    <Button
                        variant="ghost"
                        onClick={() => column.toggleSorting(column.getIsSorted() === "asc")}
                    >
                        {t('purchaseInvoices.grandTotal').replace(':', '')}
                        <ArrowUpDown className="ml-2 h-4 w-4" />
                    </Button>
                </div>
            )
        },
        cell: ({ row }) => {
            const amount = parseFloat(row.getValue("total"))
            return <div className="text-right font-medium">{formatCurrency(amount)}</div>
        },
    },
    {
        accessorKey: "outstanding_amount",
        header: () => {
            const { t } = useTranslation()
            return <div className="text-right">{t('purchaseInvoices.balanceDue')}</div>
        },
        cell: ({ row }) => {
            const balance = Number(row.original.outstanding_amount)
            const isOpen = row.original.status === 'posted' || row.original.status === 'partial'
            return <div className={cn('text-right font-medium', isOpen && balance > 0 ? 'text-foreground' : 'text-muted-foreground')}>
                {isOpen || row.original.status === 'paid' ? formatCurrency(balance) : '—'}
            </div>
        },
    },
    {
        accessorKey: "status",
        header: ({ column }) => {
            const { t } = useTranslation()
            return t('purchaseInvoices.status')
        },
        cell: ({ row }) => {
            const status = row.original.status
            const variants: Record<string, string> = {
                draft: "bg-gray-100 text-gray-800 hover:bg-gray-100",
                posted: "bg-blue-100 text-blue-800 hover:bg-blue-100",
                partial: "bg-[hsl(var(--chart-4)/0.12)] text-foreground hover:bg-[hsl(var(--chart-4)/0.16)]",
                paid: "bg-green-100 text-green-800 hover:bg-green-100",
                void: "bg-red-100 text-red-800 hover:bg-red-100",
                overdue: "bg-orange-100 text-orange-800 hover:bg-orange-100",
            }
            return <Badge className={variants[status] || "bg-gray-100"}>{status.toUpperCase()}</Badge>
        },
    },
    {
        id: "actions",
        cell: ({ row }) => {
            const invoice = row.original

            return <ActionCell invoice={invoice} />
        },
    },
]

const ActionCell = ({ invoice }: { invoice: PurchaseInvoice }) => {
    const { delete: destroy, post } = useInertiaForm({})
    const { t } = useTranslation()
    const { can } = usePermissions()

    const handleDelete = () => {
        if (confirm(t('purchaseInvoices.deleteConfirmation'))) {
            destroy(route("purchase.invoices.destroy", invoice.id))
        }
    }

    const handlePost = () => {
        if (confirm(t('purchaseInvoices.postConfirmation'))) {
            post(route("purchase.invoices.post", invoice.id))
        }
    }

    const handleVoid = () => {
        if (confirm(t('purchaseInvoices.voidConfirmation'))) {
            post(route("purchase.invoices.void", invoice.id))
        }
    }

    const canPay = (invoice.status === 'posted' || invoice.status === 'partial')
        && Number(invoice.outstanding_amount) > 0 && can('purchases.create')
    const hasActions = (invoice.status === 'draft' && (can('purchases.edit') || can('purchases.approve') || can('purchases.delete')))
        || (invoice.status === 'posted' && can('purchases.approve'))
    if (!hasActions && !canPay) return null

    return (
        <div className="flex items-center justify-end gap-2">
        {canPay && (
            <Button asChild size="sm" variant="outline">
                <Link href={route('purchase.payments.index', { invoice: invoice.id })}>{t('purchaseInvoices.pay')}</Link>
            </Button>
        )}
        {hasActions && <div className="flex items-center justify-end gap-1">{invoice.status === 'draft' && can('purchases.edit') && <TableRowAction kind="edit" label={t('common.edit')} href={route('purchase.invoices.edit', invoice.id)} />}{invoice.status === 'draft' && can('purchases.delete') && <TableRowAction kind="delete" label={t('common.delete')} onClick={handleDelete} />}<DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" className="h-8 w-8 p-0">
                    <span className="sr-only">Open menu</span>
                    <MoreHorizontal className="h-4 w-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuLabel>{t('master.actions')}</DropdownMenuLabel>
                {invoice.status === 'draft' && (
                    <>
                        {can('purchases.edit') && (
                        <DropdownMenuItem asChild>
                            <Link href={route('purchase.invoices.edit', invoice.id)}>{t('common.edit')}</Link>
                        </DropdownMenuItem>
                        )}
                        {can('purchases.approve') && (
                        <DropdownMenuItem onClick={handlePost}>
                            {t('purchaseInvoices.post')}
                        </DropdownMenuItem>
                        )}
                        {can('purchases.delete') && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem onClick={handleDelete} className="text-red-600 focus:text-red-600">
                                    {t('common.delete')}
                                </DropdownMenuItem>
                            </>
                        )}
                    </>
                )}
                {invoice.status === 'posted' && can('purchases.approve') && (
                    <>
                        <DropdownMenuItem onClick={handleVoid} className="text-red-600 focus:text-red-600">
                            {t('purchaseInvoices.void')}
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu></div>}
        </div>
    )
}
