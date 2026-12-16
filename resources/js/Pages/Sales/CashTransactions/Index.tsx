import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, useForm, router } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { DataTable } from "@/Components/ui/data-table"
import { columns } from "./columns"
import { Button } from "@/Components/ui/button"
import {
    Plus,
    CalendarIcon,
    Loader2,
    Upload,
    Banknote,
    TrendingUp,
    TrendingDown,
    DollarSign,
    Receipt,
    PlusCircle,
    HandCoins,
    ChevronDown,
} from "lucide-react"
import { CreateCustomerModal } from "@/Components/Sales/CreateCustomerModal"
import { useRef, useState } from "react"
import { TransactionDetails, type ShowProps } from "./Show"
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/Components/ui/select"
import { Popover, PopoverContent, PopoverTrigger } from "@/Components/ui/popover"
import { Calendar } from "@/Components/ui/calendar"
import { cn } from "@/lib/utils"
import { format } from "date-fns"
import { formatCurrency } from "@/lib/format"
import { Card, CardContent, CardHeader, CardTitle } from "@/Components/ui/card"
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs"
import { Badge } from "@/Components/ui/badge"
import { usePermissions } from "@/hooks/use-permissions"
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from "@/Components/ui/collapsible"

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
    customer?: { id: number; name: string; phone?: string | null }
    supplier?: { id: number; name: string }
    expense_category?: { id: number; name: string }
    product?: { id: number; name: string }
    bank_account?: { id: number; bank_name: string; account_number: string }
}

interface Summary {
    total_sales: number
    total_expenses: number
    today_sales: number
    today_expenses: number
    outstanding_credit: number
    outstanding_credit_count: number
}

interface IndexProps {
    transactions: {
        data: CashTransaction[]
        links: any
        meta: any
    }
    summary: Summary
    filters: {
        type?: string
        search?: string
    }
    customers: Array<{ id: number; name: string; phone?: string | null }>
    suppliers: Array<{ id: number; name: string }>
    products: Array<{ id: number; name: string; category_id: number | null; retail_price?: number; sst_applicable?: boolean; track_inventory: boolean; current_stock: string | number }>
    productCategories: Array<{ id: number; name: string; parent_id: number | null }>
    expenseCategories: Array<{ id: number; name: string }>
    bankAccounts: Array<{ id: number; bank_name: string; name: string; account_number: string }>
    sstRate: number
}

// Select value standing for "no bank account": the money goes through Cash in Hand (1101).
const CASH_IN_HAND = "_cash_in_hand_"

export default function Index({
    transactions,
    summary,
    filters,
    customers,
    suppliers,
    products,
    productCategories,
    expenseCategories,
    bankAccounts,
    sstRate,
}: IndexProps) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [open, setOpen] = useState(false)
    const [detailsId, setDetailsId] = useState<number | null>(null)
    const [details, setDetails] = useState<ShowProps | null>(null)
    const [detailsError, setDetailsError] = useState(false)
    const detailsRequest = useRef(0)

    const loadDetails = async (id: number) => {
        const request = ++detailsRequest.current
        setDetailsError(false)
        try {
            const response = await fetch(route("sales.cash-transactions.show", id), {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
            })
            if (!response.ok) throw new Error(`Unable to load transaction: ${response.status}`)
            const result: ShowProps = await response.json()
            if (request === detailsRequest.current) setDetails(result)
        } catch {
            if (request === detailsRequest.current) setDetailsError(true)
        }
    }

    const openDetails = (id: number) => {
        setDetailsId(id)
        setDetails(null)
        void loadDetails(id)
    }

    const closeDetails = () => {
        ++detailsRequest.current
        setDetailsId(null)
        setDetails(null)
    }
    // New customers added from the form join the list without reloading the page.
    const [customersList, setCustomersList] = useState(customers)
    const [showCreateCustomerModal, setShowCreateCustomerModal] = useState(false)
    const [transactionType, setTransactionType] = useState<"cash_sale" | "cash_expense">("cash_sale")
    const [receiptFile, setReceiptFile] = useState<File | null>(null)
    const [moreDetailsOpen, setMoreDetailsOpen] = useState(false)
    const [unitPrice, setUnitPrice] = useState(0)
    const [productCategory, setProductCategory] = useState("all")

    const { data, setData, post, processing, errors, reset, progress, transform } = useForm({
        type: "cash_sale" as "cash_sale" | "cash_expense",
        date: new Date(),
        description: "",
        amount: 0,
        tax_amount: 0,
        payment_method: "cash",
        bank_account_id: "",
        reference_number: "",
        notes: "",
        customer_id: "",
        product_id: "",
        quantity: 1,
        supplier_id: "",
        expense_category_id: "",
        receipt: null as File | null,
    })

    const isCredit = data.payment_method === "credit"
    const isProductSale = transactionType === "cash_sale" && !!data.product_id
    const productMatchesCategory = (product: IndexProps["products"][number], category: string) => {
        if (category === "all") return true
        if (category === "uncategorized") return product.category_id == null

        let categoryId = product.category_id
        const visited = new Set<number>()
        while (categoryId != null && !visited.has(categoryId)) {
            if (categoryId.toString() === category) return true
            visited.add(categoryId)
            categoryId = productCategories.find((item) => item.id === categoryId)?.parent_id ?? null
        }
        return false
    }
    const filteredProducts = products.filter((product) => productMatchesCategory(product, productCategory))

    const handleProductCategoryChange = (category: string) => {
        setProductCategory(category)
        const selectedProduct = products.find((product) => product.id.toString() === data.product_id)
        if (selectedProduct && !productMatchesCategory(selectedProduct, category)) {
            setUnitPrice(0)
            setData({ ...data, product_id: "", quantity: 1, description: "", amount: 0, tax_amount: 0 })
        }
    }

    const productAmounts = (price: number, quantity: number, hasSst: boolean) => {
        const amount = Math.round(price * quantity * 100) / 100
        const tax_amount = hasSst ? Math.round(amount * (Number(sstRate) || 0)) / 100 : 0
        return { amount, tax_amount }
    }

    // Non-cash methods must name a bank account; with only one set up, pick it for the user.
    // A credit sale (hutang) has no money coming in yet, so it has no To Account.
    const handlePaymentMethodChange = (method: string) => {
        const bankAccountId = method === "credit"
            ? ""
            : method !== "cash" && !data.bank_account_id && bankAccounts.length === 1
                ? bankAccounts[0].id.toString()
                : data.bank_account_id
        setData({ ...data, payment_method: method, bank_account_id: bankAccountId })
    }

    // Credit is only for receipts: a payment switched to falls back to cash.
    const handleTransactionTypeChange = (type: "cash_sale" | "cash_expense") => {
        setTransactionType(type)
        setData({ ...data, type, payment_method: type === "cash_expense" && isCredit ? "cash" : data.payment_method })
    }

    const handleProductChange = (productId: string) => {
        const product = products.find((p) => p.id.toString() === productId)
        if (product) {
            const qty = Number(data.quantity) || 1
            const price = Number(product.retail_price) || 0
            setUnitPrice(price)
            setData({
                ...data,
                product_id: productId,
                quantity: qty,
                description: product.name,
                ...productAmounts(price, qty, !!product.sst_applicable),
            })
        } else {
            setData("product_id", productId)
        }
    }

    const handleFileChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0] || null
        setReceiptFile(file)
        setData("receipt", file)
    }

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        if (processing) return

        // P4-01: useForm's post (not router.post) so validation errors reach `errors` and
        // `processing` blocks a double submit. transform() sends only the fields for this type.
        transform((d) => {
            const payload: Record<string, unknown> = {
                type: d.type,
                date: format(d.date, "yyyy-MM-dd"),
                description: d.description,
                amount: d.amount,
                tax_amount: d.tax_amount,
                payment_method: d.payment_method,
            }
            if (d.bank_account_id && d.payment_method !== "credit") payload.bank_account_id = d.bank_account_id
            if (d.reference_number) payload.reference_number = d.reference_number
            if (d.notes) payload.notes = d.notes
            if (d.type === "cash_sale") {
                if (d.customer_id) payload.customer_id = d.customer_id
                if (d.product_id) {
                    payload.product_id = d.product_id
                    payload.quantity = Number(d.quantity)
                }
            } else {
                if (d.supplier_id) payload.supplier_id = d.supplier_id
                if (d.expense_category_id) payload.expense_category_id = d.expense_category_id
            }
            if (receiptFile) payload.receipt = receiptFile
            return payload as typeof d
        })

        post(route("sales.cash-transactions.store"), {
            forceFormData: true,
            onSuccess: () => {
                setOpen(false)
                reset()
                setReceiptFile(null)
                setMoreDetailsOpen(false)
                setUnitPrice(0)
                setProductCategory("all")
            },
        })
    }

    // Errors for fields that have no message under them in the form.
    const shownInline = ["date", "description", "amount", "payment_method", "bank_account_id", "customer_id", "quantity", "receipt"]
    const otherErrors = Object.entries(errors as Record<string, string>).filter(([key]) => !shownInline.includes(key))

    const handleFilterChange = (type: string) => {
        router.get(route("sales.cash-transactions.index"), { type: type && type !== "all" ? type : undefined }, { preserveState: true })
    }

    const total = data.amount + data.tax_amount

    return (
        <DashboardLayout header={t("cashTransactions.title", "Cash Transactions")}>
            <Head title={t("cashTransactions.title", "Cash Transactions")} />

            <CreateCustomerModal
                open={showCreateCustomerModal}
                onOpenChange={setShowCreateCustomerModal}
                onSuccess={(newCustomer) => {
                    setCustomersList((prev) =>
                        [...prev, { id: newCustomer.id, name: newCustomer.name, phone: newCustomer.phone }].sort((a, b) => a.name.localeCompare(b.name)),
                    )
                    setData("customer_id", newCustomer.id.toString())
                    setShowCreateCustomerModal(false)
                }}
            />

            <div className="flex-1 space-y-4 p-8 pt-6">
                {/* Header */}
                <div className="flex items-center justify-between space-y-2">
                    <h2 className="text-3xl font-bold tracking-tight">
                        {t("cashTransactions.title", "Cash Transactions")}
                    </h2>
                    <Dialog open={open} onOpenChange={setOpen}>
                        {can('sales.create') && (
                        <DialogTrigger asChild>
                            <Button>
                                <Plus className="mr-2 h-4 w-4" />
                                {t("cashTransactions.create", "New Transaction")}
                            </Button>
                        </DialogTrigger>
                        )}
                        <DialogContent className="flex max-h-[90vh] max-w-2xl flex-col gap-0 overflow-hidden p-0">
                            <DialogHeader className="shrink-0 px-6 pb-3 pt-6 pr-12">
                                <DialogTitle>{t("cashTransactions.create", "New Cash Transaction")}</DialogTitle>
                                <DialogDescription>
                                    {transactionType === "cash_sale"
                                        ? t("cashTransactions.createDescription", "Save a cash sale without an invoice, then Post it to record income in the ledger.")
                                        : t("cashTransactions.createExpenseDescription", "Save a cash expense, then Post it to record the expense in the ledger.")}
                                </DialogDescription>
                            </DialogHeader>
                            <form onSubmit={handleSubmit} className="flex min-h-0 flex-1 flex-col overflow-hidden">
                                <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-6 py-4">
                                    {otherErrors.length > 0 && (
                                        <div className="rounded-md border border-destructive/50 bg-destructive/10 p-3 text-sm text-destructive">
                                            <ul className="list-disc pl-4 space-y-1">
                                                {otherErrors.map(([key, message]) => <li key={key}>{message}</li>)}
                                            </ul>
                                        </div>
                                    )}
                                    {/* Transaction Type Toggle */}
                                    <div className="flex gap-2">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            className={cn(
                                                "flex-1",
                                                transactionType === "cash_sale"
                                                    ? "border-green-600 bg-green-600 text-white hover:bg-green-700 hover:text-white"
                                                    : "border-green-600/40 text-green-600 hover:bg-green-600/10 hover:text-green-600"
                                            )}
                                            onClick={() => handleTransactionTypeChange("cash_sale")}
                                        >
                                            <TrendingUp className="mr-2 h-4 w-4" />
                                            {t("cashTransactions.cashSale", "Cash Receipt")}
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            className={cn(
                                                "flex-1",
                                                transactionType === "cash_expense"
                                                    ? "border-red-600 bg-red-600 text-white hover:bg-red-700 hover:text-white"
                                                    : "border-red-600/40 text-red-600 hover:bg-red-600/10 hover:text-red-600"
                                            )}
                                            onClick={() => handleTransactionTypeChange("cash_expense")}
                                        >
                                            <TrendingDown className="mr-2 h-4 w-4" />
                                            {t("cashTransactions.cashExpense", "Cash Payment")}
                                        </Button>
                                    </div>
                                    <section className="space-y-4">
                                        <h3 className="text-sm font-semibold">{t("cashTransactions.transactionSection")}</h3>
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            {/* Date */}
                                            <div className="space-y-2">
                                                <Label>{t("common.date", "Date")}</Label>
                                                <Popover>
                                                    <PopoverTrigger asChild>
                                                        <Button
                                                            variant="outline"
                                                            className={cn(
                                                                "w-full justify-start text-left font-normal",
                                                                !data.date && "text-muted-foreground"
                                                            )}
                                                        >
                                                            <CalendarIcon className="mr-2 h-4 w-4" />
                                                            {data.date ? format(data.date, "PPP") : t("common.selectDate", "Select date")}
                                                        </Button>
                                                    </PopoverTrigger>
                                                    <PopoverContent className="w-auto p-0">
                                                        <Calendar
                                                            mode="single"
                                                            selected={data.date}
                                                            onSelect={(date) => setData("date", date || new Date())}
                                                            initialFocus
                                                        />
                                                    </PopoverContent>
                                                </Popover>
                                                {errors.date && <p className="text-sm text-destructive">{errors.date}</p>}
                                            </div>
                                            {transactionType === "cash_sale" ? (
                                                <div className="space-y-2">
                                                    <Label>
                                                        {t("sales.customer", "Customer")}{" "}
                                                        {isCredit ? "*" : `(${t("common.optional", "Optional")})`}
                                                    </Label>
                                                    <Select
                                                        value={data.customer_id}
                                                        onValueChange={(v) => {
                                                            if (v === "_new_") {
                                                                setShowCreateCustomerModal(true)
                                                            } else {
                                                                setData("customer_id", v)
                                                            }
                                                        }}
                                                    >
                                                        <SelectTrigger>
                                                            <SelectValue placeholder={t("sales.selectCustomer", "Select customer")} />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="_new_" className="text-primary font-medium bg-primary/10 hover:bg-primary/20 cursor-pointer">
                                                                <span className="flex items-center">
                                                                    <PlusCircle className="w-4 h-4 mr-2" />
                                                                    {t("customers.new", "New Customer")}
                                                                </span>
                                                            </SelectItem>
                                                            {customersList.map((customer) => (
                                                                <SelectItem key={customer.id} value={customer.id.toString()}>
                                                                    {customer.phone ? `${customer.phone} · ` : ''}{customer.name}
                                                                </SelectItem>
                                                            ))}
                                                        </SelectContent>
                                                    </Select>
                                                    {errors.customer_id && <p className="text-sm text-destructive">{errors.customer_id}</p>}
                                                </div>
                                            ) : (
                                                <div className="space-y-2">
                                                    <Label>{t("purchases.supplier", "Supplier")} ({t("common.optional", "Optional")})</Label>
                                                    <Select value={data.supplier_id} onValueChange={(v) => setData("supplier_id", v)}>
                                                        <SelectTrigger>
                                                            <SelectValue placeholder={t("purchases.selectSupplier", "Select supplier")} />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {suppliers.map((supplier) => (
                                                                <SelectItem key={supplier.id} value={supplier.id.toString()}>
                                                                    {supplier.name}
                                                                </SelectItem>
                                                            ))}
                                                        </SelectContent>
                                                    </Select>
                                                </div>
                                            )}
                                        </div>
                                    </section>

                                    <section className="space-y-4">
                                        <h3 className="text-sm font-semibold">{t("cashTransactions.itemSection")}</h3>
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            {transactionType === "cash_sale" ? (
                                                <>
                                                    <div className="space-y-2">
                                                        <Label>{t("products.category", "Category")}</Label>
                                                        <Select value={productCategory} onValueChange={handleProductCategoryChange}>
                                                            <SelectTrigger>
                                                                <SelectValue />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                <SelectItem value="all">{t("inventoryValuation.showAll", "Show all")}</SelectItem>
                                                                {productCategories.map((category) => (
                                                                    <SelectItem key={category.id} value={category.id.toString()}>{category.name}</SelectItem>
                                                                ))}
                                                                {products.some((product) => product.category_id == null) && (
                                                                    <SelectItem value="uncategorized">{t("inventoryValuation.uncategorized", "Uncategorized")}</SelectItem>
                                                                )}
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label>{t("inventory.product", "Product")} ({t("common.optional", "Optional")})</Label>
                                                        <Select value={data.product_id} onValueChange={handleProductChange}>
                                                            <SelectTrigger>
                                                                <SelectValue placeholder={t("inventory.selectProduct", "Select product")} />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                {filteredProducts.length === 0 && (
                                                                    <div className="px-2 py-1.5 text-sm text-muted-foreground">
                                                                        {t("cashTransactions.noProductsInCategory", "No products in this category")}
                                                                    </div>
                                                                )}
                                                                {filteredProducts.map((product) => (
                                                                    <SelectItem key={product.id} value={product.id.toString()}>
                                                                        <span className="flex w-full items-center justify-between gap-4">
                                                                            <span>{product.name}</span>
                                                                            {product.track_inventory && (
                                                                                <span className={cn("shrink-0 text-xs", Number(product.current_stock) <= 0 ? "text-destructive" : "text-muted-foreground")}>
                                                                                    {Number(product.current_stock) <= 0
                                                                                        ? t("cashTransactions.noStock", "No stock")
                                                                                        : t("cashTransactions.stockLeft", "{{count}} left", { count: Number(product.current_stock) })}
                                                                                </span>
                                                                            )}
                                                                        </span>
                                                                    </SelectItem>
                                                                ))}
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                    {data.product_id && (
                                                        <div className="space-y-2">
                                                            {/* Cash sales of stock products reduce stock on confirmation. */}
                                                            <Label>{t("common.quantity", "Quantity")}</Label>
                                                            <Input
                                                                type="number"
                                                                min="1"
                                                                step="1"
                                                                inputMode="numeric"
                                                                value={data.quantity || ""}
                                                                onChange={(e) => {
                                                                    const raw = e.target.value
                                                                    if (raw !== "" && !/^[1-9]\d*$/.test(raw)) return
                                                                    const qty = raw === "" ? 0 : Number(raw)
                                                                    const product = products.find((p) => p.id.toString() === data.product_id)
                                                                    setData({
                                                                        ...data,
                                                                        quantity: qty,
                                                                        ...(product ? productAmounts(unitPrice, qty, !!product.sst_applicable) : {}),
                                                                    })
                                                                }}
                                                                required
                                                            />
                                                            {errors.quantity && <p className="text-sm text-destructive">{errors.quantity}</p>}
                                                        </div>
                                                    )}
                                                </>
                                            ) : (
                                                <div className="space-y-2">
                                                    <Label>{t("purchases.expenseCategory", "Expense Category")}</Label>
                                                    <Select
                                                        value={data.expense_category_id}
                                                        onValueChange={(v) => setData("expense_category_id", v)}
                                                    >
                                                        <SelectTrigger>
                                                            <SelectValue placeholder={t("purchases.selectCategory", "Select category")} />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {expenseCategories.map((category) => (
                                                                <SelectItem key={category.id} value={category.id.toString()}>
                                                                    {category.name}
                                                                </SelectItem>
                                                            ))}
                                                        </SelectContent>
                                                    </Select>
                                                </div>
                                            )}
                                            {/* Description */}
                                            <div className="space-y-2 sm:col-span-2">
                                                <Label>{t("common.description", "Description")} *</Label>
                                                <Input
                                                    value={data.description}
                                                    onChange={(e) => setData("description", e.target.value)}
                                                    placeholder={t("cashTransactions.descriptionPlaceholder", "Enter transaction description")}
                                                    required
                                                />
                                                {errors.description && <p className="text-sm text-destructive">{errors.description}</p>}
                                            </div>
                                        </div>
                                    </section>

                                    <section className="space-y-4">
                                        <h3 className="text-sm font-semibold">{t("cashTransactions.paymentSection")}</h3>
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            {/* Payment Method */}
                                            <div className="space-y-2">
                                                <Label>{t("common.paymentMethod", "Payment Method")}</Label>
                                                <Select value={data.payment_method} onValueChange={handlePaymentMethodChange}>
                                                    <SelectTrigger>
                                                        <SelectValue placeholder={t("common.selectPaymentMethod", "Select method")} />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="cash">{t("paymentMethods.cash", "Cash")}</SelectItem>
                                                        <SelectItem value="bank_transfer">{t("paymentMethods.bankTransfer", "Bank Transfer")}</SelectItem>
                                                        <SelectItem value="cheque">{t("paymentMethods.cheque", "Cheque")}</SelectItem>
                                                        <SelectItem value="credit_card">{t("paymentMethods.creditCard", "Credit Card")}</SelectItem>
                                                        <SelectItem value="e_wallet">{t("paymentMethods.eWallet", "E-Wallet")}</SelectItem>
                                                        {transactionType === "cash_sale" && (
                                                            <SelectItem value="credit">{t("paymentMethods.credit", "Credit (Hutang)")}</SelectItem>
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                                {isCredit && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {t("cashTransactions.creditHint", "The customer pays later. Record each payment on the receipt once it is confirmed.")}
                                                    </p>
                                                )}
                                                {errors.payment_method && <p className="text-sm text-destructive">{errors.payment_method}</p>}
                                            </div>
                                            {/* To Account (receipt) / From Account (payment): where the money lands or leaves */}
                                            {!isCredit && (
                                            <div className="space-y-2">
                                                <Label>
                                                    {transactionType === "cash_sale"
                                                        ? t("cashTransactions.toAccount", "To Account")
                                                        : t("cashTransactions.fromAccount", "From Account")}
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
                                                {bankAccounts.length === 0 && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {t("cashTransactions.noBankAccounts", "No bank accounts yet. Add one under Accounting → Bank Reconciliation.")}
                                                    </p>
                                                )}
                                                {errors.bank_account_id && <p className="text-sm text-destructive">{errors.bank_account_id}</p>}
                                            </div>
                                            )}
                                            {/* Reference Number */}
                                            <div className="space-y-2 sm:col-span-2">
                                                <Label>{t("common.referenceNumber", "Reference Number")}</Label>
                                                <Input
                                                    value={data.reference_number}
                                                    onChange={(e) => setData("reference_number", e.target.value)}
                                                    placeholder={t("common.referenceNumberPlaceholder", "Receipt/Invoice #")}
                                                />
                                            </div>
                                        </div>
                                    </section>

                                    <section className="space-y-4">
                                        <h3 className="text-sm font-semibold">{t("cashTransactions.amountSection")}</h3>
                                        {/* Amount and Tax */}
                                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                            <div className="space-y-2">
                                                <Label>{t(isProductSale ? "cashTransactions.unitPrice" : "cashTransactions.price")} *</Label>
                                                <Input
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    value={isProductSale ? unitPrice : data.amount}
                                                    onChange={(e) => {
                                                        const price = parseFloat(e.target.value) || 0
                                                        if (isProductSale) {
                                                            const product = products.find((p) => p.id.toString() === data.product_id)
                                                            setUnitPrice(price)
                                                            setData({ ...data, ...productAmounts(price, Number(data.quantity) || 0, !!product?.sst_applicable) })
                                                        } else {
                                                            setData("amount", price)
                                                        }
                                                    }}
                                                    required
                                                />
                                                {errors.amount && <p className="text-sm text-destructive">{errors.amount}</p>}
                                            </div>
                                            <div className="space-y-2">
                                                <Label>{t("common.tax", "Tax Amount")}</Label>
                                                <Input
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    value={data.tax_amount}
                                                    onChange={(e) => setData("tax_amount", parseFloat(e.target.value) || 0)}
                                                />
                                            </div>
                                            <div className="space-y-2">
                                                <Label>{t("common.total", "Total")}</Label>
                                                <div className="h-10 px-3 py-2 bg-muted rounded-md flex items-center font-medium">
                                                    {formatCurrency(total)}
                                                </div>
                                            </div>
                                        </div>
                                    </section>

                                    {/* Receipt Upload */}
                                    <div className="space-y-2">
                                        <Label>{t("cashTransactions.uploadReceipt", "Upload Receipt/Document")}</Label>
                                        <div className="border-2 border-dashed rounded-lg p-4 text-center">
                                            <input
                                                type="file"
                                                accept=".jpg,.jpeg,.png,.pdf"
                                                onChange={handleFileChange}
                                                className="hidden"
                                                id="receipt-upload"
                                            />
                                            <label htmlFor="receipt-upload" className="cursor-pointer">
                                                <Upload className="mx-auto h-8 w-8 text-muted-foreground mb-2" />
                                                <p className="text-sm text-muted-foreground">
                                                    {receiptFile
                                                        ? receiptFile.name
                                                        : t("cashTransactions.dropReceipt", "Click to upload receipt (JPG, PNG, PDF up to 5MB)")}
                                                </p>
                                            </label>
                                            {receiptFile && (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    className="mt-2"
                                                    onClick={() => {
                                                        setReceiptFile(null)
                                                        setData("receipt", null)
                                                    }}
                                                >
                                                    {t("common.remove", "Remove")}
                                                </Button>
                                            )}
                                        </div>
                                        {progress && (
                                            <div className="w-full bg-gray-200 rounded-full h-2.5">
                                                <div
                                                    className="bg-primary h-2.5 rounded-full"
                                                    style={{ width: `${progress.percentage}%` }}
                                                ></div>
                                            </div>
                                        )}
                                        {errors.receipt && <p className="text-sm text-destructive">{errors.receipt}</p>}
                                    </div>
                                    <Collapsible open={moreDetailsOpen} onOpenChange={setMoreDetailsOpen}>
                                        <CollapsibleTrigger asChild>
                                            <Button type="button" variant="outline" className="w-full justify-between">
                                                <span>{t("cashTransactions.moreDetails")}</span>
                                                <ChevronDown className={cn("h-4 w-4 transition-transform", moreDetailsOpen && "rotate-180")} />
                                            </Button>
                                        </CollapsibleTrigger>
                                        <CollapsibleContent className="space-y-4 pt-4">
                                            {/* Notes */}
                                            <div className="space-y-2">
                                                <Label>{t("common.notes", "Notes")}</Label>
                                                <Textarea
                                                    value={data.notes}
                                                    onChange={(e) => setData("notes", e.target.value)}
                                                    placeholder={t("common.notesPlaceholder", "Additional notes...")}
                                                    rows={2}
                                                />
                                            </div>
                                        </CollapsibleContent>
                                    </Collapsible>
                                </div>
                                <DialogFooter className="shrink-0 border-t bg-background px-6 py-4">
                                    <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                        {t("common.cancel", "Cancel")}
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {processing && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                                        {t("cashTransactions.saveDraft", "Save for review")}
                                    </Button>
                                </DialogFooter>
                            </form>
                        </DialogContent>
                    </Dialog>
                </div>

                <p className="text-sm text-muted-foreground">
                    {t("cashTransactions.summaryHint", "Jumlah ini termasuk transaksi yang menunggu pengesahan. Sahkan untuk merekod dalam buku akaun.")}
                </p>
                {/* Summary Cards */}
                <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-5">
                    <Card className="border-[hsl(var(--chart-2)/0.3)] bg-[hsl(var(--chart-2)/0.06)]">
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                {t("cashTransactions.totalSales", "Total Sales")}
                            </CardTitle>
                            <TrendingUp className="h-4 w-4 text-chart-2" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(summary.total_sales)}</div>
                        </CardContent>
                    </Card>
                    <Card className="border-[hsl(var(--destructive)/0.3)] bg-[hsl(var(--destructive)/0.06)]">
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                {t("cashTransactions.totalExpenses", "Total Expenses")}
                            </CardTitle>
                            <TrendingDown className="h-4 w-4 text-destructive" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(summary.total_expenses)}</div>
                        </CardContent>
                    </Card>
                    <Card className="border-[hsl(var(--chart-3)/0.3)] bg-[hsl(var(--chart-3)/0.06)]">
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                {t("cashTransactions.todaySales", "Today's Sales")}
                            </CardTitle>
                            <DollarSign className="h-4 w-4 text-chart-3" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(summary.today_sales)}</div>
                        </CardContent>
                    </Card>
                    <Card className="border-[hsl(var(--chart-1)/0.3)] bg-[hsl(var(--chart-1)/0.06)]">
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                {t("cashTransactions.todayExpenses", "Today's Expenses")}
                            </CardTitle>
                            <Receipt className="h-4 w-4 text-chart-1" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(summary.today_expenses)}</div>
                        </CardContent>
                    </Card>
                    <Card
                        className="cursor-pointer border-[hsl(var(--chart-4)/0.3)] bg-[hsl(var(--chart-4)/0.06)] transition-colors hover:bg-[hsl(var(--chart-4)/0.1)]"
                        onClick={() => handleFilterChange("credit")}
                    >
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                {t("cashTransactions.outstandingCredit", "Outstanding Credit")}
                            </CardTitle>
                            <HandCoins className="h-4 w-4 text-chart-4" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{formatCurrency(summary.outstanding_credit)}</div>
                            <p className="text-xs text-muted-foreground">
                                {t("cashTransactions.outstandingCreditCount", "{{count}} receipts unpaid", { count: summary.outstanding_credit_count })}
                            </p>
                        </CardContent>
                    </Card>
                </div>

                {/* Filter Tabs */}
                <Tabs value={filters.type || "all"} onValueChange={handleFilterChange}>
                    <TabsList>
                        <TabsTrigger value="all">{t("common.all", "All")}</TabsTrigger>
                        <TabsTrigger value="cash_sale">
                            <TrendingUp className="mr-2 h-4 w-4 text-green-600" />
                            {t("cashTransactions.cashSales", "Cash Receipts")}
                        </TabsTrigger>
                        <TabsTrigger value="cash_expense">
                            <TrendingDown className="mr-2 h-4 w-4 text-red-600" />
                            {t("cashTransactions.cashExpenses", "Cash Payments")}
                        </TabsTrigger>
                        <TabsTrigger value="credit">
                            <HandCoins className="mr-2 h-4 w-4 text-amber-600" />
                            {t("cashTransactions.creditTab", "Credit (Hutang)")}
                        </TabsTrigger>
                    </TabsList>
                </Tabs>

                {/* Transactions Table */}
                <DataTable columns={columns(openDetails)} data={transactions.data} />
                <Dialog open={detailsId !== null} onOpenChange={(isOpen) => { if (!isOpen) closeDetails() }}>
                    <DialogContent className="flex max-h-[90vh] w-[calc(100vw-2rem)] max-w-6xl flex-col gap-0 overflow-hidden p-0">
                        <DialogHeader className="border-b px-6 py-4">
                            <DialogTitle>{t("cashTransactions.details", "Transaction Details")}</DialogTitle>
                        </DialogHeader>
                        <div className="min-h-0 overflow-y-auto">
                            {details && details.transaction.id === detailsId ? (
                                <TransactionDetails
                                    {...details}
                                    onClose={closeDetails}
                                    onRefresh={() => { if (detailsId !== null) void loadDetails(detailsId) }}
                                />
                            ) : detailsError ? (
                                <div className="space-y-3 p-6 text-sm">
                                    <p className="text-destructive">{t("cashTransactions.detailsLoadError", "Could not load transaction details. Please try again.")}</p>
                                    <Button variant="outline" onClick={() => { if (detailsId !== null) void loadDetails(detailsId) }}>
                                        {t("common.retry", "Try again")}
                                    </Button>
                                </div>
                            ) : (
                                <div className="flex items-center justify-center p-12"><Loader2 className="h-6 w-6 animate-spin" /></div>
                            )}
                        </div>
                    </DialogContent>
                </Dialog>
            </div>
        </DashboardLayout>
    )
}
