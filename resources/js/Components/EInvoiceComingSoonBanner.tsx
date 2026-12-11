import { Card, CardContent } from "@/Components/ui/card"
import { usePage } from "@inertiajs/react"
import { Info } from "lucide-react"

/** True when real LHDN MyInvois submission is switched on (config/features.php). */
export function useEInvoiceSubmissionEnabled(): boolean {
    const { features } = usePage().props as { features?: { einvoice_submission?: boolean } }
    return Boolean(features?.einvoice_submission)
}

/** Shown on e-invoice pages while submission is off, so nobody thinks a document was filed. */
export default function EInvoiceComingSoonBanner() {
    if (useEInvoiceSubmissionEnabled()) return null

    return (
        <Card className="border-blue-200 bg-blue-50">
            <CardContent className="pt-6">
                <div className="flex items-start gap-2">
                    <Info className="h-5 w-5 text-blue-700 mt-0.5" />
                    <div>
                        <p className="font-semibold text-blue-900">E-Invois (LHDN) akan datang — dokumen belum dihantar</p>
                        <p className="text-sm text-blue-800">
                            Penghantaran ke MyInvois LHDN belum diaktifkan. Dokumen boleh disediakan, tetapi tiada yang dihantar kepada LHDN.
                            (LHDN e-Invoice submission is not live yet; nothing has been sent to LHDN.)
                        </p>
                    </div>
                </div>
            </CardContent>
        </Card>
    )
}
