import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Button } from "@/Components/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Badge } from "@/Components/ui/badge"
import {
    ArrowLeft,
    TrendingUp,
    TrendingDown,
    FileText,
    Upload,
    Trash2,
    CheckCircle,
    XCircle,
    Loader2,
    Calendar,
    CreditCard,
    User,
    Building2,
    Tag,
    Receipt,
    Eye,
    HandCoins,
    Plus,
} from "lucide-react"
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/Components/ui/dialog"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/Components/ui/select"
import { formatCurrency } from "@/lib/format"
import { format } from "date-fns"
import { useState } from "react"
import { usePermissions } from "@/hooks/use-permissions"
import { ReceiptPreviewDialog } from "./ReceiptPreviewDialog"

export interface CashTransaction {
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
    notes: string | null
    status: "draft" | "posted" | "void"
    receipt_url: string | null
    receipt_filename: string | null
    amount_paid: number
    balance_due: number
    payment_status: "unpaid" | "partial" | "paid" | null
    payments?: CreditPayment[]
    created_at: string
    updated_at: string
    customer?: { id: number; name: string; email?: string }
    supplier?: { id: number; name: string; email?: string }
    expense_category?: { id: number; name: string }
    product?: { id: number; name: string }
    bank_account?: { id: number; bank_name: string; name: string; account_number: string }
    journal_entry?: {
        id: number
        number: string
        lines: Array<{
            id: number
            account: { id: number; code: string; name: string }
            type: "debit" | "credit"
            amount: number
        }>
    }
}

export interface BankAccount {
    id: number
    bank_name: string
    name: string
    account_number: string
}

interface CreditPayment {
    id: number
    date: string
    amount: number
    payment_method: string
    reference_number: string | null
    notes: string | null
    status: "posted" | "void"
    bank_account?: BankAccount | null
}

export interface ShowProps {
    transaction: CashTransaction
    bankAccounts: BankAccount[]
}

// Select value standing for "no bank account": the money goes through Cash in Hand (1101).
const CASH_IN_HAND = "_cash_in_hand_"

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

const formatPaymentMethod = (method: string) => {
    return method
        .split("_")
        .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
        .join(" ")
}

export default function Show({ transaction, bankAccounts }: ShowProps) {
    const { t } = useTranslation()

    return (
        <DashboardLayout header={t("cashTransactions.details", "Transaction Details")}>
            <Head title={`${transaction.number} - ${t("cashTransactions.title", "Cash Transaction")}`} />
            <TransactionDetails transaction={transaction} bankAccounts={bankAccounts} />
        </DashboardLayout>
    )
}

export function TransactionDetails({ transaction, bankAccounts, onClose, onRefresh }: ShowProps & { onClose?: () => void; onRefresh?: () => void }) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [uploading, setUploading] = useState(false)
    const isSale = transaction.type === "cash_sale"
    const isCredit = isSale && transaction.payment_method === "credit"
    const paymentMethodLabel = (method: string) =>
        method === "credit" ? t("paymentMethods.credit", "Credit (Hutang)") : formatPaymentMethod(method)

    const handlePost = () => {
        router.post(route("sales.cash-transactions.post", transaction.id), {}, { onSuccess: onRefresh })
    }

    const handleVoid = () => {
        if (confirm("Are you sure you want to void this transaction?")) {
            router.post(route("sales.cash-transactions.void", transaction.id), {}, { onSuccess: onRefresh })
        }
    }

    const handleDelete = () => {
        if (confirm("Are you sure you want to delete this transaction?")) {
            router.delete(route("sales.cash-transactions.destroy", transaction.id), { onSuccess: onClose })
        }
    }

    const handleUploadReceipt = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0]
        if (!file) return

        setUploading(true)
        const formData = new FormData()
        formData.append("receipt", file)

        router.post(route("sales.cash-transactions.upload-receipt", transaction.id), formData, {
            forceFormData: true,
            onSuccess: onRefresh,
            onFinish: () => setUploading(false),
        })
    }

    const handleRemoveReceipt = () => {
        if (confirm("Are you sure you want to remove this receipt?")) {
            router.delete(route("sales.cash-transactions.remove-receipt", transaction.id), { onSuccess: onRefresh })
        }
    }

    return (
            <div className="flex-1 space-y-6 p-4 sm:p-6">
                {/* Header */}
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-center gap-4">
                        {onClose ? <Button variant="outline" size="icon" onClick={onClose} aria-label={t("common.close", "Close")}><ArrowLeft className="h-4 w-4" /></Button> : <Link href={route("sales.cash-transactions.index")}>
                            <Button variant="outline" size="icon">
                                <ArrowLeft className="h-4 w-4" />
                            </Button>
                        </Link>}
                        <div>
                            <div className="flex flex-wrap items-center gap-3">
                                <h2 className="text-xl font-bold tracking-tight sm:text-2xl">{transaction.number}</h2>
                                {getStatusBadge(transaction.status, t)}
                                {isSale ? (
                                    <Badge className="bg-green-100 text-green-800 hover:bg-green-100">
                                        <TrendingUp className="mr-1 h-3 w-3" />
                                        {t("cashTransactions.cashSale", "Cash Receipt")}
                                    </Badge>
                                ) : (
                                    <Badge className="bg-red-100 text-red-800 hover:bg-red-100">
                                        <TrendingDown className="mr-1 h-3 w-3" />
                                        {t("cashTransactions.cashExpense", "Cash Payment")}
                                    </Badge>
                                )}
                            </div>
                            <p className="text-muted-foreground">{transaction.description}</p>
                        </div>
                    </div>
                    <div className="flex items-center gap-2">
                        {transaction.status === "draft" && (
                            <>
                                {can('sales.approve') && (
                                <Button onClick={handlePost}>
                                    <CheckCircle className="mr-2 h-4 w-4" />
                                    {t(isSale ? "cashTransactions.confirmSale" : "cashTransactions.confirmExpense", isSale ? "Confirm sale" : "Confirm expense")}
                                </Button>
                                )}
                                {can('sales.delete') && (
                                <Button variant="destructive" onClick={handleDelete}>
                                    <Trash2 className="mr-2 h-4 w-4" />
                                    {t("common.delete", "Delete")}
                                </Button>
                                )}
                            </>
                        )}
                        {transaction.status === "posted" && can('sales.approve') && (
                            <Button variant="destructive" onClick={handleVoid}>
                                <XCircle className="mr-2 h-4 w-4" />
                                {t("common.void", "Void")}
                            </Button>
                        )}
                    </div>
                </div>

                {transaction.status === "draft" && (
                    <p className="text-sm text-muted-foreground">
                        {t("cashTransactions.confirmHint", "This transaction is saved for review. Confirm it to include it in the totals and accounting records.")}
                    </p>
                )}

                <div className="grid gap-6 md:grid-cols-3">
                    {/* Transaction Details */}
                    <Card className="md:col-span-2">
                        <CardHeader>
                            <CardTitle>{t("cashTransactions.transactionDetails", "Transaction Details")}</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-6">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="flex items-center gap-3">
                                    <Calendar className="h-5 w-5 text-muted-foreground" />
                                    <div>
                                        <p className="text-sm text-muted-foreground">{t("common.date", "Date")}</p>
                                        <p className="font-medium">{format(new Date(transaction.date), "dd MMMM yyyy")}</p>
                                    </div>
                                </div>

                                <div className="flex items-center gap-3">
                                    <CreditCard className="h-5 w-5 text-muted-foreground" />
                                    <div>
                                        <p className="text-sm text-muted-foreground">{t("common.paymentMethod", "Payment Method")}</p>
                                        <p className="font-medium">{paymentMethodLabel(transaction.payment_method)}</p>
                                    </div>
                                </div>

                                {isSale && transaction.customer && (
                                    <div className="flex items-center gap-3">
                                        <User className="h-5 w-5 text-muted-foreground" />
                                        <div>
                                            <p className="text-sm text-muted-foreground">{t("sales.customer", "Customer")}</p>
                                            <p className="font-medium">{transaction.customer.name}</p>
                                        </div>
                                    </div>
                                )}

                                {!isSale && transaction.supplier && (
                                    <div className="flex items-center gap-3">
                                        <Building2 className="h-5 w-5 text-muted-foreground" />
                                        <div>
                                            <p className="text-sm text-muted-foreground">{t("purchases.supplier", "Supplier")}</p>
                                            <p className="font-medium">{transaction.supplier.name}</p>
                                        </div>
                                    </div>
                                )}

                                {!isSale && transaction.expense_category && (
                                    <div className="flex items-center gap-3">
                                        <Tag className="h-5 w-5 text-muted-foreground" />
                                        <div>
                                            <p className="text-sm text-muted-foreground">{t("purchases.expenseCategory", "Category")}</p>
                                            <p className="font-medium">{transaction.expense_category.name}</p>
                                        </div>
                                    </div>
                                )}

                                {isSale && transaction.product && (
                                    <div className="flex items-center gap-3">
                                        <Tag className="h-5 w-5 text-muted-foreground" />
                                        <div>
                                            <p className="text-sm text-muted-foreground">{t("inventory.product", "Product")}</p>
                                            <p className="font-medium">{transaction.product.name}</p>
                                        </div>
                                    </div>
                                )}

                                {(transaction.bank_account || transaction.payment_method === "cash") && (
                                    <div className="flex items-center gap-3">
                                        <Building2 className="h-5 w-5 text-muted-foreground" />
                                        <div>
                                            <p className="text-sm text-muted-foreground">
                                                {isSale
                                                    ? t("cashTransactions.toAccount", "To Account")
                                                    : t("cashTransactions.fromAccount", "From Account")}
                                            </p>
                                            <p className="font-medium">
                                                {transaction.bank_account
                                                    ? `${transaction.bank_account.name || transaction.bank_account.bank_name} · ${transaction.bank_account.bank_name} ${transaction.bank_account.account_number}`
                                                    : t("cashTransactions.cashInHand", "Cash in Hand")}
                                            </p>
                                        </div>
                                    </div>
                                )}

                                {transaction.reference_number && (
                                    <div className="flex items-center gap-3">
                                        <FileText className="h-5 w-5 text-muted-foreground" />
                                        <div>
                                            <p className="text-sm text-muted-foreground">{t("common.referenceNumber", "Reference")}</p>
                                            <p className="font-medium">{transaction.reference_number}</p>
                                        </div>
                                    </div>
                                )}
                            </div>

                            {transaction.notes && (
                                <div className="border-t pt-4">
                                    <p className="text-sm text-muted-foreground mb-1">{t("common.notes", "Notes")}</p>
                                    <p className="text-sm">{transaction.notes}</p>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    {/* Amount Summary */}
                    <div className="space-y-6">
                        {isCredit && <CreditPaymentsCard transaction={transaction} bankAccounts={bankAccounts} onRefresh={onRefresh} />}
                        <Card>
                            <CardHeader>
                                <CardTitle>{t("common.amount", "Amount")}</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3">
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">{t("common.subtotal", "Subtotal")}</span>
                                    <span>{formatCurrency(transaction.amount)}</span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">{t("common.tax", "Tax")}</span>
                                    <span>{formatCurrency(transaction.tax_amount)}</span>
                                </div>
                                <div className="flex justify-between border-t pt-3">
                                    <span className="font-semibold">{t("common.total", "Total")}</span>
                                    <span className={`text-xl font-bold ${isSale ? "text-green-600" : "text-red-600"}`}>
                                        {isSale ? "+" : "-"}
                                        {formatCurrency(transaction.total)}
                                    </span>
                                </div>
                            </CardContent>
                        </Card>

                        {/* Receipt Upload */}
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2">
                                    <Receipt className="h-5 w-5" />
                                    {t("cashTransactions.receipt", "Receipt / Document")}
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                {transaction.receipt_url ? (
                                    <div className="space-y-3">
                                        <div className="flex items-center gap-3 p-3 bg-muted rounded-lg">
                                            <FileText className="h-8 w-8 text-primary" />
                                            <div className="flex-1 min-w-0">
                                                <p className="font-medium truncate">{transaction.receipt_filename}</p>
                                                <p className="text-sm text-muted-foreground">Uploaded document</p>
                                            </div>
                                        </div>
                                        <div className="flex gap-2">
                                            <ReceiptPreviewDialog
                                                url={transaction.receipt_url}
                                                filename={transaction.receipt_filename}
                                                transactionNumber={transaction.number}
                                            >
                                                <Button variant="outline" className="flex-1">
                                                    <Eye className="mr-2 h-4 w-4" />
                                                    {t("common.view", "View")}
                                                </Button>
                                            </ReceiptPreviewDialog>
                                            {can('sales.edit') && (
                                            <Button variant="destructive" size="icon" onClick={handleRemoveReceipt}>
                                                <Trash2 className="h-4 w-4" />
                                            </Button>
                                            )}
                                        </div>
                                    </div>
                                ) : !can('sales.edit') ? (
                                    <p className="text-sm text-muted-foreground">{t("cashTransactions.noReceipt", "No receipt uploaded")}</p>
                                ) : (
                                    <div className="border-2 border-dashed rounded-lg p-6 text-center">
                                        <input
                                            type="file"
                                            accept=".jpg,.jpeg,.png,.pdf"
                                            onChange={handleUploadReceipt}
                                            className="hidden"
                                            id="receipt-upload"
                                            disabled={uploading}
                                        />
                                        <label htmlFor="receipt-upload" className="cursor-pointer">
                                            {uploading ? (
                                                <Loader2 className="mx-auto h-8 w-8 text-muted-foreground animate-spin" />
                                            ) : (
                                                <Upload className="mx-auto h-8 w-8 text-muted-foreground" />
                                            )}
                                            <p className="mt-2 text-sm text-muted-foreground">
                                                {uploading
                                                    ? t("common.uploading", "Uploading...")
                                                    : t("cashTransactions.uploadReceiptHint", "Click to upload receipt (JPG, PNG, PDF)")}
                                            </p>
                                        </label>
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                </div>

                {/* Journal Entry (if posted) */}
                {transaction.journal_entry && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t("accounting.journalEntry", "Journal Entry")}</CardTitle>
                            <CardDescription>
                                {t("accounting.journalEntryNumber", "Entry")}: {transaction.journal_entry.number}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <table className="w-full">
                                <thead>
                                    <tr className="border-b">
                                        <th className="text-left py-2">{t("accounting.account", "Account")}</th>
                                        <th className="text-right py-2">{t("accounting.debit", "Debit")}</th>
                                        <th className="text-right py-2">{t("accounting.credit", "Credit")}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {transaction.journal_entry.lines.map((line) => (
                                        <tr key={line.id} className="border-b">
                                            <td className="py-2">
                                                {line.account.code} - {line.account.name}
                                            </td>
                                            <td className="text-right py-2">
                                                {line.type === "debit" ? formatCurrency(line.amount) : "-"}
                                            </td>
                                            <td className="text-right py-2">
                                                {line.type === "credit" ? formatCurrency(line.amount) : "-"}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </CardContent>
                    </Card>
                )}
            </div>
    )
}

// Credit sale (hutang): what is owed, what was collected, and a way to record the next payment.
function CreditPaymentsCard({ transaction, bankAccounts, onRefresh }: { transaction: CashTransaction; bankAccounts: BankAccount[]; onRefresh?: () => void }) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [open, setOpen] = useState(false)
    const payments = transaction.payments ?? []
    const canCollect = transaction.status === "posted" && transaction.balance_due > 0 && can("sales.create")

    const { data, setData, post, processing, errors, reset, transform } = useForm({
        date: format(new Date(), "yyyy-MM-dd"),
        amount: Number(transaction.balance_due),
        payment_method: "cash",
        bank_account_id: "",
        reference_number: "",
        notes: "",
    })

    const openDialog = () => {
        reset()
        setData({
            date: format(new Date(), "yyyy-MM-dd"),
            amount: Number(transaction.balance_due),
            payment_method: "cash",
            bank_account_id: "",
            reference_number: "",
            notes: "",
        })
        setOpen(true)
    }

    const handlePaymentMethodChange = (method: string) => {
        const bankAccountId = method !== "cash" && !data.bank_account_id && bankAccounts.length === 1
            ? bankAccounts[0].id.toString()
            : data.bank_account_id
        setData({ ...data, payment_method: method, bank_account_id: bankAccountId })
    }

    const submit = (e: React.FormEvent) => {
        e.preventDefault()
        if (processing) return
        transform((d) => {
            const payload: Record<string, unknown> = { date: d.date, amount: d.amount, payment_method: d.payment_method }
            if (d.bank_account_id) payload.bank_account_id = d.bank_account_id
            if (d.reference_number) payload.reference_number = d.reference_number
            if (d.notes) payload.notes = d.notes
            return payload as typeof d
        })
        post(route("sales.cash-transactions.payments.store", transaction.id), {
            preserveScroll: true,
            onSuccess: () => { setOpen(false); onRefresh?.() },
        })
    }

    const voidPayment = (payment: CreditPayment) => {
        if (confirm(t("cashTransactions.voidPaymentConfirm", "Void this payment? The amount will be owed again."))) {
            router.post(route("sales.cash-transactions.payments.void", [transaction.id, payment.id]), {}, { preserveScroll: true, onSuccess: onRefresh })
        }
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <HandCoins className="h-5 w-5 text-amber-600" />
                    {t("cashTransactions.creditPayments", "Credit Payments")}
                </CardTitle>
                <CardDescription>
                    {transaction.status === "draft"
                        ? t("cashTransactions.creditConfirmFirst", "Confirm the sale before recording payments.")
                        : transaction.payment_status === "paid"
                            ? t("cashTransactions.creditPaidInFull", "Paid in full.")
                            : t("cashTransactions.creditOwed", "The customer still owes the balance below.")}
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-3">
                <div className="flex justify-between">
                    <span className="text-muted-foreground">{t("cashTransactions.amountPaid", "Paid")}</span>
                    <span>{formatCurrency(transaction.amount_paid)}</span>
                </div>
                <div className="flex justify-between border-t pt-3">
                    <span className="font-semibold">{t("cashTransactions.balanceDue", "Balance due")}</span>
                    <span className={`text-xl font-bold ${transaction.balance_due > 0 ? "text-amber-600" : "text-green-600"}`}>
                        {formatCurrency(transaction.balance_due)}
                    </span>
                </div>

                {payments.length > 0 && (
                    <ul className="divide-y border-t">
                        {payments.map((payment) => (
                            <li key={payment.id} className="flex items-center justify-between gap-2 py-2 text-sm">
                                <div className={payment.status === "void" ? "text-muted-foreground line-through" : ""}>
                                    <div className="font-medium">{formatCurrency(payment.amount)}</div>
                                    <div className="text-xs text-muted-foreground">
                                        {format(new Date(payment.date), "dd MMM yyyy")} · {formatPaymentMethod(payment.payment_method)}
                                        {payment.reference_number ? ` · ${payment.reference_number}` : ""}
                                    </div>
                                </div>
                                {payment.status === "void" ? (
                                    <Badge variant="destructive">{t("cashTransactions.cancelled", "Cancelled")}</Badge>
                                ) : can("sales.approve") && (
                                    <Button variant="ghost" size="icon" onClick={() => voidPayment(payment)} title={t("common.void", "Void")}>
                                        <XCircle className="h-4 w-4 text-destructive" />
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}

                {canCollect && (
                    <Button className="w-full" onClick={openDialog}>
                        <Plus className="mr-2 h-4 w-4" />
                        {t("cashTransactions.recordPayment", "Record payment")}
                    </Button>
                )}
            </CardContent>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t("cashTransactions.recordPayment", "Record payment")}</DialogTitle>
                        <DialogDescription>
                            {t("cashTransactions.recordPaymentHint", "Money the customer paid towards this credit sale.")}{" "}
                            {t("cashTransactions.balanceDue", "Balance due")}: {formatCurrency(transaction.balance_due)}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submit} className="space-y-4">
                        <div className="grid grid-cols-2 gap-4">
                            <div className="space-y-2">
                                <Label>{t("common.date", "Date")}</Label>
                                <Input type="date" value={data.date} onChange={(e) => setData("date", e.target.value)} required />
                                {errors.date && <p className="text-sm text-destructive">{errors.date}</p>}
                            </div>
                            <div className="space-y-2">
                                <Label>{t("common.amount", "Amount")} *</Label>
                                <Input
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    max={transaction.balance_due}
                                    value={data.amount}
                                    onChange={(e) => setData("amount", parseFloat(e.target.value) || 0)}
                                    required
                                />
                                {errors.amount && <p className="text-sm text-destructive">{errors.amount}</p>}
                            </div>
                        </div>
                        <div className="space-y-2">
                            <Label>{t("common.paymentMethod", "Payment Method")}</Label>
                            <Select value={data.payment_method} onValueChange={handlePaymentMethodChange}>
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="cash">{t("paymentMethods.cash", "Cash")}</SelectItem>
                                    <SelectItem value="bank_transfer">{t("paymentMethods.bankTransfer", "Bank Transfer")}</SelectItem>
                                    <SelectItem value="cheque">{t("paymentMethods.cheque", "Cheque")}</SelectItem>
                                    <SelectItem value="credit_card">{t("paymentMethods.creditCard", "Credit Card")}</SelectItem>
                                    <SelectItem value="e_wallet">{t("paymentMethods.eWallet", "E-Wallet")}</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-2">
                            <Label>
                                {t("cashTransactions.toAccount", "To Account")}
                                {data.payment_method !== "cash" && " *"}
                            </Label>
                            <Select
                                value={data.bank_account_id || (data.payment_method === "cash" ? CASH_IN_HAND : "")}
                                onValueChange={(v) => setData("bank_account_id", v === CASH_IN_HAND ? "" : v)}
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder={t("accounting.selectBankAccount", "Select bank account")} />
                                </SelectTrigger>
                                <SelectContent>
                                    {data.payment_method === "cash" && (
                                        <SelectItem value={CASH_IN_HAND}>{t("cashTransactions.cashInHand", "Cash in Hand")}</SelectItem>
                                    )}
                                    {bankAccounts.map((account) => (
                                        <SelectItem key={account.id} value={account.id.toString()}>
                                            {account.name || account.bank_name} · {account.bank_name} {account.account_number}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {errors.bank_account_id && <p className="text-sm text-destructive">{errors.bank_account_id}</p>}
                        </div>
                        <div className="space-y-2">
                            <Label>{t("common.referenceNumber", "Reference Number")}</Label>
                            <Input value={data.reference_number} onChange={(e) => setData("reference_number", e.target.value)} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                {t("common.cancel", "Cancel")}
                            </Button>
                            <Button type="submit" disabled={processing}>
                                {processing && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                                {t("cashTransactions.recordPayment", "Record payment")}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </Card>
    )
}
