import { useState } from 'react'
import { router, usePage } from '@inertiajs/react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/Components/ui/button'
import {
    AlertDialog,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/Components/ui/alert-dialog'

export default function CompanySetupGate() {
    const { t } = useTranslation()
    const { url, props } = usePage<any>()
    const step = props.auth?.company_setup_step as 'bank' | 'company' | null
    const [dismissedStep, setDismissedStep] = useState<string | null>(null)
    const open = !!step && dismissedStep !== `${props.auth?.current_tenant?.id}:${step}`

    const continueSetup = () => {
        if (!step) return
        if (step === 'bank' && url.startsWith('/accounting/bank-accounts')) {
            setDismissedStep(`${props.auth?.current_tenant?.id}:${step}`)
            window.dispatchEvent(new Event('open-bank-setup'))
            return
        }
        if (step === 'company' && url.startsWith('/master/settings')) {
            setDismissedStep(`${props.auth?.current_tenant?.id}:${step}`)
            window.scrollTo({ top: 0, behavior: 'smooth' })
            return
        }
        router.visit(step === 'bank' ? route('accounting.bank-accounts.index') : route('master.settings.index'))
    }

    return (
        <AlertDialog open={open}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>
                        {step === 'bank'
                            ? t('setup.bankTitle', 'Step 1 of 2: Add your bank account')
                            : t('setup.companyTitle', 'Step 2 of 2: Update company settings')}
                    </AlertDialogTitle>
                    <AlertDialogDescription>
                        {step === 'bank'
                            ? t('setup.bankDescription', 'Add the bank account your business uses. Choose its matching ledger account and enter the balance when you start using Buku Kira. Other features unlock after both steps are saved.')
                            : t('setup.companyDescription', 'Check your company details and complete the phone number and address, then save Settings. Other features unlock after this step.')}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <Button onClick={continueSetup}>
                        {step === 'bank'
                            ? t('setup.addBank', 'Add bank account')
                            : t('setup.updateCompany', 'Update company settings')}
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    )
}
