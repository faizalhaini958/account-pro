import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Label } from "@/Components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"

export type AcquisitionMethod = 'paid' | 'opening' | 'recorded'

interface Props {
    method: string
    accountId: string
    accounts: { id: number; code: string; name: string }[]
    onMethodChange: (method: AcquisitionMethod) => void
    onAccountChange: (accountId: string) => void
    errors: { acquisition_method?: string; acquisition_account_id?: string }
    locked?: boolean
}

/** How the asset's purchase reaches the ledger (posted when the asset is saved). */
export default function AcquisitionCard({ method, accountId, accounts, onMethodChange, onAccountChange, errors, locked }: Props) {
    const { t } = useTranslation()

    return (
        <Card className="lg:col-span-2">
            <CardHeader>
                <CardTitle>{t('assets.acquisition.title')}</CardTitle>
                <CardDescription>{locked ? t('assets.acquisition.locked') : t('assets.acquisition.desc')}</CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4 md:grid-cols-2">
                <div>
                    <Label>{t('assets.acquisition.method')} *</Label>
                    <Select value={method} onValueChange={(val) => onMethodChange(val as AcquisitionMethod)} disabled={locked}>
                        <SelectTrigger>
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="paid">{t('assets.acquisition.paid')}</SelectItem>
                            <SelectItem value="opening">{t('assets.acquisition.opening')}</SelectItem>
                            <SelectItem value="recorded">{t('assets.acquisition.recorded')}</SelectItem>
                        </SelectContent>
                    </Select>
                    {errors.acquisition_method && <p className="text-sm text-red-500 mt-1">{errors.acquisition_method}</p>}
                </div>
                {method === 'paid' && (
                    <div>
                        <Label>{t('assets.acquisition.account')} *</Label>
                        <Select value={accountId} onValueChange={onAccountChange} disabled={locked}>
                            <SelectTrigger>
                                <SelectValue placeholder={t('assets.acquisition.accountPlaceholder')} />
                            </SelectTrigger>
                            <SelectContent>
                                {accounts.map((account) => (
                                    <SelectItem key={account.id} value={account.id.toString()}>
                                        {account.code} - {account.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {errors.acquisition_account_id && <p className="text-sm text-red-500 mt-1">{errors.acquisition_account_id}</p>}
                    </div>
                )}
                <p className="text-sm text-muted-foreground md:col-span-2">
                    {method === 'paid' && t('assets.acquisition.paidHint')}
                    {method === 'opening' && t('assets.acquisition.openingHint')}
                    {method === 'recorded' && t('assets.acquisition.recordedHint')}
                </p>
            </CardContent>
        </Card>
    )
}
