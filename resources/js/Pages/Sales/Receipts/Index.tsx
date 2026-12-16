import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { DataTable } from "@/Components/ui/data-table"
import { columns } from "./columns"
import { Button } from "@/Components/ui/button"
import { Plus, CalendarIcon, Loader2, Paperclip } from "lucide-react"
import { useState, useEffect } from "react"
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
import { Popover, PopoverContent, PopoverTrigger } from "@/Components/ui/popover"
import { Calendar } from "@/Components/ui/calendar"
import { cn } from "@/lib/utils"
import { format } from "date-fns"
import axios from "axios"
import { formatCurrency } from "@/lib/format"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { toYmd } from "@/lib/date"
import { usePermissions } from "@/hooks/use-permissions"

type Invoice = {
    id: number
    reference_number: string
    date: string
    due_date: string
    total: number
    outstanding_amount: number
}

type CreditSale = {
    id: number
    number: string
    balance_due: number
}

interface IndexProps {
    receipts: any
    customers: Array<{ id: number, name: string; phone?: string | null }>
    bankAccounts: Array<{ id: number, bank_name: string, account_number: string, name: string }>
}

export default function Index({ receipts, customers, bankAccounts }: IndexProps) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [open, setOpen] = useState(false)
    const [dateOpen, setDateOpen] = useState(false)
    const [outstandingInvoices, setOutstandingInvoices] = useState<Invoice[]>([])
    const [outstandingCreditSales, setOutstandingCreditSales] = useState<CreditSale[]>([])
    const [allocations, setAllocations] = useState<Record<number, string>>({})
    const [isLoadingInvoices, setIsLoadingInvoices] = useState(false)
    const [invoiceLoadError, setInvoiceLoadError] = useState(false)
    const [invoiceLoadAttempt, setInvoiceLoadAttempt] = useState(0)

    const { data, setData, post, transform, processing, errors, reset, clearErrors } = useForm({
        customer_id: "",
        bank_account_id: "",
        date: new Date(),
        reference_number: "",
        amount: "",
        notes: "",
        payment_method: "Bank Transfer",
        allocations: [] as { invoice_id: number, amount: number }[],
        evidence: null as File | null,
    })

    const selectedCustomerId = data.customer_id
    const totalAmount = Number(data.amount) || 0

    useEffect(() => {
        const controller = new AbortController()
        setAllocations({})
        setOutstandingInvoices([])
        setOutstandingCreditSales([])
        setInvoiceLoadError(false)
        if (selectedCustomerId && open) {
            setIsLoadingInvoices(true)
            Promise.all([
                axios.get<Invoice[]>(route('sales.customers.outstanding-invoices', selectedCustomerId), { signal: controller.signal }),
                axios.get<CreditSale[]>(route('sales.customers.outstanding-credit-sales', selectedCustomerId), { signal: controller.signal }),
            ])
                .then(([invoices, creditSales]) => {
                    setOutstandingInvoices(invoices.data)
                    setOutstandingCreditSales(creditSales.data)
                })
                .catch(error => {
                    if (error.code !== 'ERR_CANCELED') {
                        console.error("Failed to fetch invoices", error)
                        setInvoiceLoadError(true)
                    }
                })
                .finally(() => { if (!controller.signal.aborted) setIsLoadingInvoices(false) })
        } else {
            setIsLoadingInvoices(false)
        }
        return () => controller.abort()
    }, [selectedCustomerId, open, invoiceLoadAttempt])

    const handleOpenChange = (nextOpen: boolean) => {
        setOpen(nextOpen)
        if (!nextOpen) {
            setDateOpen(false)
            reset()
            clearErrors()
            setAllocations({})
        }
    }

    const handleAutoAllocate = () => {
        let remaining = totalAmount
        const newAllocations: Record<number, string> = {}

        outstandingInvoices.forEach(invoice => {
            if (remaining > 0) {
                const allocate = Math.min(parseFloat(invoice.outstanding_amount.toString()), remaining)
                newAllocations[invoice.id] = allocate.toFixed(2)
                remaining -= allocate
            }
        })

        setAllocations(newAllocations)
    }

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()

        const allocationsArray = Object.entries(allocations).map(([invoiceId, amount]) => ({
            invoice_id: parseInt(invoiceId),
            amount: Number(amount),
        })).filter(a => a.amount > 0)

        // Send local calendar dates; Date objects serialise as UTC (a day early before 08:00 MYT).
        transform((d) => ({ ...d, amount: Number(d.amount), allocations: allocationsArray, date: toYmd(d.date) }))
        post(route('sales.receipts.store'), {
            forceFormData: true,
            onSuccess: () => {
                handleOpenChange(false)
            },
        })
    }

    const totalAllocated = Math.round(Object.values(allocations).reduce((a, b) => a + (Number(b) || 0), 0) * 100) / 100
    const unallocated = Math.round((totalAmount - totalAllocated) * 100) / 100
    const hasExcessAllocation = outstandingInvoices.some(invoice => Number(allocations[invoice.id] || 0) > Number(invoice.outstanding_amount))

    return (
        <DashboardLayout header={t('receipts.title')}>
            <Head title={t('receipts.title')} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                <div className="flex items-center justify-between space-y-2">
                    <h2 className="text-3xl font-bold tracking-tight">{t('receipts.title')}</h2>
                    <div className="flex items-center space-x-2">
                        <Dialog open={open} onOpenChange={handleOpenChange}>
                            {can('sales.create') && (
                            <DialogTrigger asChild>
                                <Button>
                                    <Plus className="mr-2 h-4 w-4" />
                                    {t('receipts.create')}
                                </Button>
                            </DialogTrigger>
                            )}
                            <DialogContent className="flex max-h-[min(92vh,900px)] w-[calc(100vw-2rem)] max-w-3xl flex-col gap-0 overflow-hidden p-0">
                                <DialogHeader className="shrink-0 border-b px-6 py-5 pr-12">
                                    <DialogTitle className="text-xl">{t('receipts.create')}</DialogTitle>
                                    <DialogDescription>
                                        {t('receipts.formDescription')}
                                    </DialogDescription>
                                </DialogHeader>
                                <form onSubmit={handleSubmit} className="flex min-h-0 flex-1 flex-col">
                                  <div className="min-h-0 flex-1 space-y-7 overflow-y-auto px-6 py-6">
                                    <section className="space-y-4" aria-label="Receipt details">
                                      <h3 className="text-sm font-semibold text-foreground">{t('receipts.details')}</h3>
                                      <div className="grid grid-cols-1 gap-x-5 gap-y-4 sm:grid-cols-2">
                                        <div className="space-y-2">
                                            <Label htmlFor="customer_id">{t('sales.customer')} <span className="text-destructive">*</span></Label>
                                            <select
                                                id="customer_id"
                                                value={data.customer_id}
                                                onChange={(event) => setData("customer_id", event.target.value)}
                                                disabled={!customers?.length}
                                                className="flex h-9 w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-1 focus:ring-ring disabled:cursor-not-allowed disabled:opacity-50"
                                            >
                                                <option value="" disabled>{t('receipts.selectCustomer')}</option>
                                                {customers?.map((customer) => (
                                                    <option key={customer.id} value={customer.id.toString()}>
                                                        {customer.phone ? `${customer.phone} · ` : ''}{customer.name}
                                                    </option>
                                                ))}
                                            </select>
                                            {!customers?.length && (
                                                <p className="text-sm text-muted-foreground">
                                                    {t('receipts.noActiveCustomers')}{' '}
                                                    <Link href={route('sales.customers.index')} className="underline underline-offset-2">
                                                        {t('receipts.manageCustomers')}
                                                    </Link>
                                                </p>
                                            )}
                                            {errors.customer_id && <p className="text-sm text-red-500">{errors.customer_id}</p>}
                                        </div>

                                        <div className="space-y-2">
                                            <Label htmlFor="bank_account_id">{t('receipts.account')} <span className="text-destructive">*</span></Label>
                                            <select
                                                id="bank_account_id"
                                                value={data.bank_account_id}
                                                onChange={(event) => setData("bank_account_id", event.target.value)}
                                                disabled={!bankAccounts?.length}
                                                className="flex h-9 w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-1 focus:ring-ring disabled:cursor-not-allowed disabled:opacity-50"
                                            >
                                                <option value="" disabled>{t('receipts.selectAccount')}</option>
                                                {bankAccounts?.map((account) => (
                                                    <option key={account.id} value={account.id.toString()}>
                                                        {account.bank_name} - {account.name}{account.account_number ? ` (${account.account_number})` : ''}
                                                    </option>
                                                ))}
                                            </select>
                                            {!bankAccounts?.length && (
                                                <p className="text-sm text-muted-foreground">
                                                    {t('receipts.noActiveAccounts')}{' '}
                                                    <Link href={route('accounting.bank-accounts.index')} className="underline underline-offset-2">
                                                        {t('receipts.manageAccounts')}
                                                    </Link>
                                                </p>
                                            )}
                                            {errors.bank_account_id && <p className="text-sm text-red-500">{errors.bank_account_id}</p>}
                                        </div>

                                        <div className="space-y-2">
                                            <Label id="receipt-date-label">{t('sales.date')} <span className="text-destructive">*</span></Label>
                                            <Popover open={dateOpen} onOpenChange={setDateOpen}>
                                                <PopoverTrigger asChild>
                                                    <Button
                                                        variant={"outline"}
                                                        type="button"
                                                        aria-labelledby="receipt-date-label"
                                                        className={cn(
                                                            "w-full pl-3 text-left font-normal",
                                                            !data.date && "text-muted-foreground"
                                                        )}
                                                    >
                                                        {data.date ? (
                                                            format(data.date, "PPP")
                                                        ) : (
                                                            <span>Pick a date</span>
                                                        )}
                                                        <CalendarIcon className="ml-auto h-4 w-4 opacity-50" />
                                                    </Button>
                                                </PopoverTrigger>
                                                <PopoverContent className="w-auto p-0" align="start">
                                                    <Calendar
                                                        mode="single"
                                                        selected={data.date}
                                                        onSelect={(date) => { if (date) { setData("date", date); setDateOpen(false) } }}
                                                        initialFocus
                                                    />
                                                </PopoverContent>
                                            </Popover>
                                            {errors.date && <p className="text-sm text-red-500">{errors.date}</p>}
                                        </div>

                                        <div className="space-y-2">
                                            <Label htmlFor="reference_number">{t('receipts.reference')}</Label>
                                            <Input
                                                id="reference_number"
                                                value={data.reference_number}
                                                onChange={(e) => setData("reference_number", e.target.value)}
                                            />
                                            {errors.reference_number && <p className="text-sm text-red-500">{errors.reference_number}</p>}
                                        </div>

                                        <div className="space-y-2">
                                            <Label htmlFor="amount">{t('receipts.amountReceived')} <span className="text-destructive">*</span></Label>
                                            <Input
                                                type="number"
                                                step="0.01"
                                                min="0.01"
                                                inputMode="decimal"
                                                id="amount"
                                                placeholder="0.00"
                                                value={data.amount}
                                                onChange={(e) => setData("amount", e.target.value)}
                                            />
                                            {errors.amount && <p className="text-sm text-red-500">{errors.amount}</p>}
                                        </div>

                                        <div className="space-y-2">
                                            <Label id="receipt-method-label">{t('receipts.paymentMethod')} <span className="text-destructive">*</span></Label>
                                            <Select
                                                value={data.payment_method}
                                                onValueChange={(val) => setData("payment_method", val)}
                                            >
                                                <SelectTrigger id="payment_method" aria-labelledby="receipt-method-label">
                                                    <SelectValue placeholder="Select payment method" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="Bank Transfer">Bank Transfer</SelectItem>
                                                    <SelectItem value="Cash">Cash</SelectItem>
                                                    <SelectItem value="Cheque">Cheque</SelectItem>
                                                    <SelectItem value="Credit Card">Credit Card</SelectItem>
                                                    <SelectItem value="DuitNow/QR">DuitNow/QR</SelectItem>
                                                </SelectContent>
                                            </Select>
                                            {errors.payment_method && <p className="text-sm text-red-500">{errors.payment_method}</p>}
                                        </div>

                                      </div>
                                    </section>

                                    <section className="space-y-4 border-t pt-6" aria-label="Invoice allocation">
                                        <div className="flex flex-wrap items-start justify-between gap-3">
                                            <div>
                                                <h3 className="text-sm font-semibold">{t('receipts.allocateInvoices')}</h3>
                                                <p className="mt-1 text-sm text-muted-foreground">{t('receipts.allocationHelp')}</p>
                                            </div>
                                            {selectedCustomerId && outstandingInvoices.length > 0 && (
                                                <Button type="button" variant="secondary" size="sm" onClick={handleAutoAllocate} disabled={totalAmount <= 0 || isLoadingInvoices}>
                                                    {t('receipts.autoAllocate')}
                                                </Button>
                                            )}
                                        </div>

                                        {!selectedCustomerId ? (
                                            <div className="rounded-md border border-dashed px-4 py-5 text-sm text-muted-foreground">{t('receipts.selectCustomerFirst')}</div>
                                        ) : isLoadingInvoices ? (
                                                <div className="text-center py-4 flex items-center justify-center">
                                                    <Loader2 className="h-6 w-6 animate-spin mr-2" />
                                                    {t('common.loading')}
                                                </div>
                                            ) : invoiceLoadError ? (
                                                <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border border-destructive/30 px-4 py-3 text-sm" role="alert">
                                                    <span>{t('receipts.invoiceLoadError')}</span>
                                                    <Button type="button" variant="outline" size="sm" onClick={() => setInvoiceLoadAttempt(attempt => attempt + 1)}>{t('receipts.retry')}</Button>
                                                </div>
                                            ) : outstandingInvoices.length === 0 ? (
                                                <div className="rounded-md border border-dashed px-4 py-5 text-sm text-muted-foreground">{t('receipts.noInvoices')}. {!outstandingCreditSales.length && t('receipts.customerCredit')}</div>
                                            ) : (
                                                <div className="space-y-4">
                                                    <div className="overflow-x-auto rounded-md border"><Table>
                                                        <TableHeader>
                                                            <TableRow>
                                                                <TableHead>{t('invoices.number')}</TableHead>
                                                                <TableHead>{t('sales.date')}</TableHead>
                                                                <TableHead className="text-right">{t('sales.amount')}</TableHead>
                                                                <TableHead className="text-right">{t('receipts.outstanding')}</TableHead>
                                                                <TableHead className="w-[150px] text-right">{t('receipts.allocation')}</TableHead>
                                                            </TableRow>
                                                        </TableHeader>
                                                        <TableBody>
                                                            {outstandingInvoices.map(invoice => (
                                                                <TableRow key={invoice.id}>
                                                                    <TableCell className="font-medium">{invoice.reference_number}</TableCell>
                                                                    <TableCell className="whitespace-nowrap">{format(new Date(`${invoice.date.slice(0, 10)}T00:00:00`), 'dd/MM/yyyy')}</TableCell>
                                                                    <TableCell className="text-right">{formatCurrency(parseFloat(invoice.total.toString()))}</TableCell>
                                                                    <TableCell className="text-right font-bold text-red-600">
                                                                        {formatCurrency(parseFloat(invoice.outstanding_amount.toString()))}
                                                                    </TableCell>
                                                                    <TableCell>
                                                                        <Input
                                                                            type="number"
                                                                            step="0.01"
                                                                            min="0"
                                                                            max={invoice.outstanding_amount}
                                                                            aria-label={`Allocate to ${invoice.reference_number}`}
                                                                            className="text-right h-8"
                                                                            value={allocations[invoice.id] ?? ''}
                                                                            onChange={(e) => setAllocations(prev => ({ ...prev, [invoice.id]: e.target.value }))}
                                                                        />
                                                                    </TableCell>
                                                                </TableRow>
                                                            ))}
                                                        </TableBody>
                                                    </Table></div>

                                                    <div className="grid gap-2 rounded-md bg-muted/50 p-4 text-sm sm:grid-cols-3">
                                                        <div className="flex justify-between gap-3">
                                                            <span>{t('receipts.receivedAmount')}:</span>
                                                            <span className="font-bold">{formatCurrency(totalAmount)}</span>
                                                        </div>
                                                        <div className="flex justify-between gap-3">
                                                            <span>{t('receipts.allocated')}:</span>
                                                            <span className={cn("font-bold", totalAllocated > totalAmount ? "text-red-500" : "text-green-600")}>
                                                                {formatCurrency(totalAllocated)}
                                                            </span>
                                                        </div>
                                                        <div className="flex justify-between gap-3">
                                                            <span>{t('receipts.unallocated')}:</span>
                                                            <span className={cn("font-bold", unallocated < 0 && "text-destructive")}>{formatCurrency(unallocated)}</span>
                                                        </div>
                                                    </div>
                                                    {hasExcessAllocation && <p role="alert" className="text-sm text-destructive">{t('receipts.exceedsInvoice')}</p>}
                                                    {unallocated < 0 && <p role="alert" className="text-sm text-destructive">{t('receipts.exceedsReceipt')}</p>}
                                                </div>
                                            )}
                                        {outstandingCreditSales.length > 0 && (
                                            <div className="space-y-3 rounded-md border border-amber-500/40 bg-amber-500/5 p-4">
                                                <p className="text-sm font-semibold">{t('receipts.creditSalesHeading')}</p>
                                                <p className="text-sm text-muted-foreground">{t('receipts.creditSalesHelp')}</p>
                                                <ul className="space-y-2">
                                                    {outstandingCreditSales.map(sale => (
                                                        <li key={sale.id} className="flex flex-wrap items-center justify-between gap-2 text-sm">
                                                            <span>{sale.number} · {t('cashTransactions.balanceDue')}: {formatCurrency(Number(sale.balance_due))}</span>
                                                            <Link className="font-medium text-primary underline underline-offset-2" href={route('sales.cash-transactions.index', { type: 'credit', search: sale.number })}>
                                                                {t('receipts.openCreditSale')}
                                                            </Link>
                                                        </li>
                                                    ))}
                                                </ul>
                                            </div>
                                        )}
                                    </section>

                                    <section className="grid gap-4 border-t pt-6 sm:grid-cols-2" aria-label="Additional details">
                                        <div className="space-y-2">
                                            <Label htmlFor="notes">{t('quotations.notes')} (optional)</Label>
                                            <Textarea id="notes" className="min-h-24 resize-y" value={data.notes} onChange={(e) => setData("notes", e.target.value)} />
                                            {errors.notes && <p role="alert" className="text-sm text-destructive">{errors.notes}</p>}
                                        </div>
                                        <div className="space-y-2">
                                            <Label htmlFor="receipt-evidence" className="flex items-center gap-2"><Paperclip className="h-4 w-4" />{t('receipts.evidence')}</Label>
                                            <Input id="receipt-evidence" type="file" accept=".jpg,.jpeg,.png,.pdf" onChange={e => setData('evidence', e.target.files?.[0] ?? null)} />
                                            <p className="text-xs text-muted-foreground">{t('receipts.fileHelp')}</p>
                                            {errors.evidence && <p role="alert" className="text-sm text-destructive">{errors.evidence}</p>}
                                        </div>
                                    </section>
                                  </div>

                                    <DialogFooter className="shrink-0 items-center gap-3 border-t bg-background px-6 py-4 sm:space-x-0">
                                        <p className="mr-auto text-xs text-muted-foreground">{t('receipts.requiredFields')}</p>
                                        <Button type="button" variant="outline" onClick={() => handleOpenChange(false)}>
                                            {t('common.cancel')}
                                        </Button>
                                        <Button type="submit" disabled={processing || isLoadingInvoices || invoiceLoadError || !data.customer_id || !data.bank_account_id || totalAmount <= 0 || unallocated < 0 || hasExcessAllocation}>
                                            {processing && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                                            {t('receipts.create')}
                                        </Button>
                                    </DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>
                    </div>
                </div>

                <div className="hidden h-full flex-1 flex-col space-y-8 md:flex">
                    <DataTable
                        columns={columns}
                        data={receipts.data}
                    />
                </div>
            </div>
        </DashboardLayout>
    )
}
