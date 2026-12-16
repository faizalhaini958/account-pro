import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/Components/ui/dialog"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { useTranslation } from "react-i18next"
import { useState } from "react"
import axios from "axios"
import { Loader2 } from "lucide-react"
import { useToast } from "@/hooks/use-toast"
import { AddressSuggestions } from "@/Components/AddressSuggestions"

export interface QuickSupplier {
    id: number
    name: string
    company_name?: string | null
    payment_terms?: number | null
}

interface CreateSupplierModalProps {
    open: boolean
    onOpenChange: (open: boolean) => void
    onSuccess: (supplier: QuickSupplier) => void
}

const emptySupplier = {
    name: "",
    company_name: "",
    email: "",
    phone: "",
    address: "",
    city: "",
    state: "",
    country: "Malaysia",
    tax_id: "",
    payment_terms: "",
}

/**
 * Quick-create a supplier from a purchase form without leaving it. The full form
 * (bank details, notes, …) stays on the Suppliers page.
 */
export function CreateSupplierModal({ open, onOpenChange, onSuccess }: CreateSupplierModalProps) {
    const { t } = useTranslation()
    const { toast } = useToast()
    const [processing, setProcessing] = useState(false)
    const [errors, setErrors] = useState<Record<string, string[]>>({})
    const [data, setData] = useState(emptySupplier)

    const handleChange = (field: keyof typeof emptySupplier, value: string) => {
        setData(prev => ({ ...prev, [field]: value }))
        if (errors[field]) {
            setErrors(prev => {
                const next = { ...prev }
                delete next[field]
                return next
            })
        }
    }

    const handleSubmit = async (e: React.FormEvent) => {
        // The modal can sit inside another form (the credit purchase): keep its submit to itself.
        e.preventDefault()
        e.stopPropagation()
        setProcessing(true)
        setErrors({})

        try {
            const response = await axios.post(route('purchase.suppliers.store'), {
                ...data,
                payment_terms: data.payment_terms === "" ? null : Number(data.payment_terms),
            }, {
                headers: { Accept: 'application/json' },
            })

            toast({
                title: t('common.success'),
                description: t('suppliers.createTitle') + ' ' + t('common.success'),
            })
            onSuccess(response.data)
            setData(emptySupplier)
        } catch (error: any) {
            if (error.response?.status === 422) {
                setErrors(error.response.data.errors ?? {})
            } else {
                toast({
                    title: t('common.error'),
                    description: t('common.error'),
                    variant: "destructive",
                })
                console.error(error)
            }
        } finally {
            setProcessing(false)
        }
    }

    const fieldError = (field: string) =>
        errors[field] ? <p className="text-sm text-red-500">{errors[field][0]}</p> : null

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-w-2xl max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('suppliers.createTitle')}</DialogTitle>
                    <DialogDescription>{t('suppliers.createDesc')}</DialogDescription>
                </DialogHeader>
                <form onSubmit={handleSubmit} className="space-y-6">
                    <div className="grid grid-cols-2 gap-4">
                        <div className="col-span-2 space-y-2">
                            <Label htmlFor="quick_supplier_name">{t('suppliers.contactName')} *</Label>
                            <Input
                                id="quick_supplier_name"
                                value={data.name}
                                onChange={(e) => handleChange("name", e.target.value)}
                                required
                                autoFocus
                            />
                            {fieldError("name")}
                        </div>

                        <div className="col-span-2 space-y-2">
                            <Label htmlFor="quick_supplier_company">{t('suppliers.companyName')}</Label>
                            <Input
                                id="quick_supplier_company"
                                value={data.company_name}
                                onChange={(e) => handleChange("company_name", e.target.value)}
                            />
                            {fieldError("company_name")}
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="quick_supplier_email">{t('suppliers.email')}</Label>
                            <Input
                                id="quick_supplier_email"
                                type="email"
                                value={data.email}
                                onChange={(e) => handleChange("email", e.target.value)}
                            />
                            {fieldError("email")}
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="quick_supplier_phone">{t('suppliers.phone')}</Label>
                            <Input
                                id="quick_supplier_phone"
                                value={data.phone}
                                onChange={(e) => handleChange("phone", e.target.value)}
                            />
                            {fieldError("phone")}
                        </div>

                        <div className="col-span-2 space-y-2">
                            <AddressSuggestions prefix="quick-supplier" country={data.country} state={data.state} />
                            <Label htmlFor="quick_supplier_address">{t('suppliers.address')}</Label>
                            <Textarea
                                id="quick_supplier_address"
                                value={data.address}
                                onChange={(e) => handleChange("address", e.target.value)}
                                rows={2}
                            />
                            {fieldError("address")}
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="quick_supplier_country">{t('suppliers.country')}</Label>
                            <Input id="quick_supplier_country" list="quick-supplier-countries" value={data.country} onChange={(e) => handleChange("country", e.target.value)} />
                            {fieldError("country")}
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="quick_supplier_state">{t('suppliers.state')}</Label>
                            <Input id="quick_supplier_state" list="quick-supplier-states" value={data.state} onChange={(e) => handleChange("state", e.target.value)} />
                            {fieldError("state")}
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="quick_supplier_city">{t('suppliers.city')}</Label>
                            <Input id="quick_supplier_city" list="quick-supplier-cities" value={data.city} onChange={(e) => handleChange("city", e.target.value)} />
                            {fieldError("city")}
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="quick_supplier_tax_id">{t('suppliers.taxId')}</Label>
                            <Input
                                id="quick_supplier_tax_id"
                                value={data.tax_id}
                                onChange={(e) => handleChange("tax_id", e.target.value)}
                            />
                            {fieldError("tax_id")}
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="quick_supplier_payment_terms">{t('suppliers.paymentTerms')}</Label>
                            <Input
                                id="quick_supplier_payment_terms"
                                type="number"
                                min={0}
                                value={data.payment_terms}
                                onChange={(e) => handleChange("payment_terms", e.target.value)}
                            />
                            {fieldError("payment_terms")}
                        </div>
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                            {t('suppliers.create')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    )
}
