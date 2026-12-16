import { useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { AddressSuggestions } from "@/Components/AddressSuggestions"
import { Button } from "@/Components/ui/button"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Switch } from "@/Components/ui/switch"
import { Textarea } from "@/Components/ui/textarea"
import { usePermissions } from "@/hooks/use-permissions"
import type { Customer } from "./columns"

interface Props {
    customer: Customer
    mode: 'view' | 'edit'
    onModeChange: (mode: 'view' | 'edit') => void
    onClose: () => void
}

export function CustomerDetailsModal({ customer, mode, onModeChange, onClose }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const editing = mode === 'edit'
    const { data, setData, put, processing, errors } = useForm({
        name: customer.name || '',
        code: customer.code || '',
        email: customer.email || '',
        phone: customer.phone || '',
        address: customer.address || '',
        city: customer.city || '',
        state: customer.state || '',
        postal_code: customer.postal_code || '',
        country: customer.country || 'Malaysia',
        tax_identification_number: customer.tax_identification_number || '',
        credit_limit: customer.credit_limit?.toString() || '',
        credit_days: customer.credit_days?.toString() || '',
        is_active: Boolean(customer.is_active),
    })

    const submit = (event: React.FormEvent) => {
        event.preventDefault()
        if (!editing) return
        put(route('master.customers.update', customer.id), { onSuccess: onClose })
    }

    const input = (key: keyof typeof data, label: string, options?: { type?: string; list?: string }) => (
        <div className="space-y-1.5" key={key}>
            <Label htmlFor={`customer-detail-${key}`}>{label}</Label>
            <Input
                id={`customer-detail-${key}`}
                type={options?.type}
                list={options?.list}
                value={String(data[key] ?? '')}
                onChange={event => setData(key, event.target.value as never)}
                disabled={!editing}
            />
            {errors[key] && <p className="text-sm text-destructive">{errors[key]}</p>}
        </div>
    )

    return <Dialog open onOpenChange={open => { if (!open) onClose() }}>
        <DialogContent className="max-w-3xl max-h-[90vh] overflow-y-auto">
            <DialogHeader>
                <DialogTitle>{editing ? t('master.edit') : 'View Customer'}: {customer.name}</DialogTitle>
                <DialogDescription>{editing ? 'Update customer details.' : 'Customer details and address.'}</DialogDescription>
            </DialogHeader>
            <form onSubmit={submit} className="space-y-5">
                <AddressSuggestions prefix="customer-detail" country={data.country} state={data.state} />
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    {input('name', `${t('customers.name')} *`)}
                    {input('code', t('customers.code'))}
                    {input('tax_identification_number', t('customers.taxId'))}
                    {input('email', t('customers.email'), { type: 'email' })}
                    {input('phone', t('customers.phone'))}
                    <div className="space-y-1.5 sm:col-span-2">
                        <Label htmlFor="customer-detail-address">{t('customers.address')}</Label>
                        <Textarea id="customer-detail-address" value={data.address} onChange={event => setData('address', event.target.value)} disabled={!editing} rows={2} />
                        {errors.address && <p className="text-sm text-destructive">{errors.address}</p>}
                    </div>
                    {input('country', t('customers.country'), { list: 'customer-detail-countries' })}
                    {input('state', t('customers.state'), { list: 'customer-detail-states' })}
                    {input('city', t('customers.city'), { list: 'customer-detail-cities' })}
                    {input('postal_code', t('customers.postalCode'))}
                    {input('credit_limit', t('customers.creditLimit'), { type: 'number' })}
                    {input('credit_days', t('customers.creditDays'), { type: 'number' })}
                    <div className="flex items-center gap-2 sm:col-span-2">
                        <Switch id="customer-detail-active" checked={data.is_active} onCheckedChange={value => setData('is_active', value)} disabled={!editing} />
                        <Label htmlFor="customer-detail-active">{t('master.isActiveStatus')}</Label>
                    </div>
                </div>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>{t('master.cancel')}</Button>
                    {editing ? <Button type="submit" disabled={processing}>Save Changes</Button> : can('sales.edit') && <Button type="button" onClick={() => onModeChange('edit')}>{t('master.edit')}</Button>}
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
}
