export function formatCurrency(amount: number | string): string {
    const value = typeof amount === 'string' ? parseFloat(amount) : amount

    return new Intl.NumberFormat('en-MY', {
        style: 'currency',
        currency: 'MYR',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(isNaN(value) ? 0 : value)
}

export function formatDate(date: string | Date | null | undefined): string {
    if (!date) return '-'
    const d = typeof date === 'string' ? new Date(date) : date
    return new Intl.DateTimeFormat('en-MY', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    }).format(d)
}

// G4-04: receipt payment methods, including CHIP's (keep in step with App\Support\PaymentMethods).
const PAYMENT_METHOD_LABELS: Record<string, string> = {
    cash: 'Cash',
    bank_transfer: 'Bank Transfer',
    cheque: 'Cheque',
    credit_card: 'Credit Card',
    fpx: 'FPX',
    duitnow_qr: 'DuitNow QR',
    card: 'Card',
    ewallet: 'e-Wallet',
    online: 'Online payment',
}

export function paymentMethodLabel(method: string | null | undefined): string {
    if (!method) return '-'
    return PAYMENT_METHOD_LABELS[method] ?? method.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())
}
