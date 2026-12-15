import type { ReactNode } from "react"
import { useTranslation } from "react-i18next"
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from "@/Components/ui/dialog"

interface ReceiptPreviewDialogProps {
    url: string
    filename: string | null
    transactionNumber: string
    children: ReactNode
}

export function ReceiptPreviewDialog({ url, filename, transactionNumber, children }: ReceiptPreviewDialogProps) {
    const { t } = useTranslation()
    const isPdf = filename?.toLowerCase().endsWith('.pdf') ?? false
    const title = filename || t('cashTransactions.receipt', 'Receipt / Document')

    return (
        <Dialog>
            <DialogTrigger asChild>{children}</DialogTrigger>
            <DialogContent className="max-h-[90vh] max-w-5xl overflow-hidden">
                <DialogHeader className="pr-8">
                    <DialogTitle className="break-all">{title}</DialogTitle>
                    <DialogDescription>{t('cashTransactions.receipt', 'Receipt / Document')} · {transactionNumber}</DialogDescription>
                </DialogHeader>
                <div className="flex min-h-0 items-center justify-center overflow-auto rounded-md border bg-muted/30">
                    {isPdf ? (
                        <iframe src={url} title={title} className="h-[70vh] w-full bg-background" />
                    ) : (
                        <img src={url} alt={title} className="max-h-[70vh] max-w-full object-contain" />
                    )}
                </div>
            </DialogContent>
        </Dialog>
    )
}
