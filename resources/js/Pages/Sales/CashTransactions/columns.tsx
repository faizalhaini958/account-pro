import { TableRowAction } from '@/Components/TableRowAction'
import { ColumnDef } from "@tanstack/react-table"
import { Button } from "@/Components/ui/button"
import { Badge } from "@/Components/ui/badge"
import { router } from "@inertiajs/react"
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu"
import { MoreHorizontal, Eye, Trash2, TrendingUp, TrendingDown, FileText, CheckCircle, XCircle } from "lucide-react"
import { formatCurrency } from "@/lib/format"
import { format } from "date-fns"
import { useTranslation } from "react-i18next"
import { usePermissions } from "@/hooks/use-permissions"
import { ReceiptPreviewDialog } from "./ReceiptPreviewDialog"

interface CashTransaction {
    id: number
    number: string
    type: "cash_sale" | "cash_expense"
    date: string
    description: string
    amount: number
    tax_amount: number
    total: number
    payment_method: string
    reference_number: string | null
    status: "draft" | "posted" | "void"
    receipt_url: string | null
    receipt_filename: string | null
    balance_due: number
    payment_status: "unpaid" | "partial" | "paid" | null
    customer?: { id: number; name: string }
    supplier?: { id: number; name: string }
    expense_category?: { id: number; name: string }
    product?: { id: number; name: string }
    bank_account?: { id: number; bank_name: string; account_number: string }
}

const getStatusBadge = (status: string, t: (key: string, fallback: string) => string) => {
    switch (status) {
        case "posted":
            return <Badge className="bg-green-100 text-green-800 hover:bg-green-100">{t("cashTransactions.confirmed", "Confirmed")}</Badge>
        case "void":
            return <Badge variant="destructive">{t("cashTransactions.cancelled", "Cancelled")}</Badge>
        default:
            return <Badge variant="secondary">{t("cashTransactions.awaitingConfirmation", "Awaiting confirmation")}</Badge>
    }
}

const StatusCell = ({ status }: { status: string }) => {
    const { t } = useTranslation()
    return getStatusBadge(status, t)
}

const TypeBadge = ({ type }: { type: string }) => {
    const { t } = useTranslation()
    if (type === "cash_sale") {
        return (
            <Badge className="bg-green-100 text-green-800 hover:bg-green-100">
                <TrendingUp className="mr-1 h-3 w-3" />
                {t("cashTransactions.cashSale", "Cash Receipt")}
            </Badge>
        )
    }
    return (
        <Badge className="bg-red-100 text-red-800 hover:bg-red-100">
            <TrendingDown className="mr-1 h-3 w-3" />
            {t("cashTransactions.cashExpense", "Cash Payment")}
        </Badge>
    )
}

// A credit sale (hutang): how much is still owed, or Paid once collected in full.
const PaymentCell = ({ tx }: { tx: CashTransaction }) => {
    const { t } = useTranslation()
    if (tx.payment_method !== "credit") {
        return <>{formatPaymentMethod(tx.payment_method)}</>
    }
    const badge =
        tx.status === "void" ? null
        : tx.payment_status === "paid" ? (
            <Badge className="bg-green-100 text-green-800 hover:bg-green-100">{t("cashTransactions.creditPaid", "Paid")}</Badge>
        ) : tx.payment_status === "partial" ? (
            <Badge className="bg-amber-100 text-amber-800 hover:bg-amber-100">{t("cashTransactions.creditPartial", "Partly paid")}</Badge>
        ) : (
            <Badge className="bg-amber-100 text-amber-800 hover:bg-amber-100">{t("cashTransactions.creditUnpaid", "Unpaid")}</Badge>
        )
    return (
        <div className="space-y-1">
            <div className="flex items-center gap-2">
                {t("paymentMethods.credit", "Credit (Hutang)")}
                {badge}
            </div>
            {tx.status !== "void" && tx.balance_due > 0 && (
                <div className="text-xs text-muted-foreground">
                    {t("cashTransactions.balanceDue", "Balance due")}: {formatCurrency(tx.balance_due)}
                </div>
            )}
        </div>
    )
}

const ReceiptCell = ({ tx }: { tx: CashTransaction }) => {
    const { t } = useTranslation()
    if (!tx.receipt_url) return <span className="text-muted-foreground">-</span>

    return <ReceiptPreviewDialog url={tx.receipt_url} filename={tx.receipt_filename} transactionNumber={tx.number}>
        <Button type="button" variant="link" size="sm" className="h-auto gap-1 p-0">
            <FileText className="h-4 w-4" />
            <span>{t('common.view', 'View')}</span>
        </Button>
    </ReceiptPreviewDialog>
}

const formatPaymentMethod = (method: string) => {
    return method
        .split("_")
        .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
        .join(" ")
}

export const columns = (onViewDetails: (id: number) => void): ColumnDef<CashTransaction>[] => [
    {
        accessorKey: "number",
        header: "Number",
        cell: ({ row }) => (
            <button
                type="button"
                onClick={() => onViewDetails(row.original.id)}
                className="font-medium text-primary hover:underline"
            >
                {row.getValue("number")}
            </button>
        ),
    },
    {
        accessorKey: "type",
        header: "Type",
        cell: ({ row }) => <TypeBadge type={row.getValue("type")} />,
    },
    {
        accessorKey: "date",
        header: "Date",
        cell: ({ row }) => format(new Date(row.getValue("date")), "dd MMM yyyy"),
    },
    {
        accessorKey: "description",
        header: "Description",
        cell: ({ row }) => (
            <div className="max-w-[200px] truncate" title={row.getValue("description")}>
                {row.getValue("description")}
            </div>
        ),
    },
    {
        id: "party",
        header: "Customer/Supplier",
        cell: ({ row }) => {
            const tx = row.original
            if (tx.type === "cash_sale" && tx.customer) {
                return tx.customer.name
            }
            if (tx.type === "cash_expense" && tx.supplier) {
                return tx.supplier.name
            }
            return <span className="text-muted-foreground">-</span>
        },
    },
    {
        accessorKey: "payment_method",
        header: "Payment",
        cell: ({ row }) => <PaymentCell tx={row.original} />,
    },
    {
        accessorKey: "total",
        header: () => <div className="text-right">Total</div>,
        cell: ({ row }) => {
            const tx = row.original
            const isExpense = tx.type === "cash_expense"
            return (
                <div className={`text-right font-medium ${isExpense ? "text-red-600" : "text-green-600"}`}>
                    {isExpense ? "-" : "+"}
                    {formatCurrency(tx.total)}
                </div>
            )
        },
    },
    {
        accessorKey: "status",
        header: "Status",
        cell: ({ row }) => <StatusCell status={row.getValue("status")} />,
    },
    {
        id: "receipt",
        header: "Receipt",
        cell: ({ row }) => <ReceiptCell tx={row.original} />,
    },
    {
        id: "actions",
        cell: ({ row }) => <ActionsCell tx={row.original} onViewDetails={onViewDetails} />,
    },
]

function ActionsCell({ tx, onViewDetails }: { tx: CashTransaction; onViewDetails: (id: number) => void }) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const handleDelete = () => {
        if (confirm("Are you sure you want to delete this transaction?")) {
            router.delete(route("sales.cash-transactions.destroy", tx.id))
        }
    }
    const handlePost = () => router.post(route("sales.cash-transactions.post", tx.id))
    const handleVoid = () => {
        if (confirm("Are you sure you want to void this transaction?")) {
            router.post(route("sales.cash-transactions.void", tx.id))
        }
    }

    return (
                <div className="flex items-center justify-end gap-1"><TableRowAction kind="view" label={t('cashTransactions.viewDetails', 'Lihat Butiran')} onClick={() => onViewDetails(tx.id)} />{tx.status === 'draft' && can('sales.delete') && <TableRowAction kind="delete" label={t('common.delete', 'Padam')} onClick={handleDelete} />}<DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="ghost" className="h-8 w-8 p-0">
                            <span className="sr-only">{t("cashTransactions.openMenu", "Buka menu")}</span>
                            <MoreHorizontal className="h-4 w-4" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuLabel>{t("cashTransactions.actions", "Tindakan")}</DropdownMenuLabel>
                        <DropdownMenuItem onSelect={() => onViewDetails(tx.id)}>
                                <Eye className="mr-2 h-4 w-4" />
                                {t("cashTransactions.viewDetails", "Lihat Butiran")}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        {tx.status === "draft" && (
                            <>
                                {can('sales.approve') && (
                                <DropdownMenuItem onClick={handlePost}>
                                    <CheckCircle className="mr-2 h-4 w-4" />
                                    {t(tx.type === "cash_sale" ? "cashTransactions.confirmSale" : "cashTransactions.confirmExpense", tx.type === "cash_sale" ? "Confirm sale" : "Confirm expense")}
                                </DropdownMenuItem>
                                )}
                                {can('sales.delete') && (
                                <DropdownMenuItem onClick={handleDelete} className="text-destructive">
                                    <Trash2 className="mr-2 h-4 w-4" />
                                    {t("common.delete", "Padam")}
                                </DropdownMenuItem>
                                )}
                            </>
                        )}
                        {tx.status === "posted" && can('sales.approve') && (
                            <DropdownMenuItem onClick={handleVoid} className="text-destructive">
                                <XCircle className="mr-2 h-4 w-4" />
                                {t("cashTransactions.voidTransaction", "Batalkan Transaksi")}
                            </DropdownMenuItem>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu></div>
    )
}
