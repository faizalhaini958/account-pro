import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router } from "@inertiajs/react"
import { Button } from "@/Components/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Badge } from "@/Components/ui/badge"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { ArrowLeft, CheckCircle, Clock, FileText, XCircle, AlertCircle } from "lucide-react"
import EInvoiceComingSoonBanner, { useEInvoiceSubmissionEnabled } from "@/Components/EInvoiceComingSoonBanner"
import { usePermissions } from "@/hooks/use-permissions"

interface Props {
    document: any
}

export default function Show({ document }: Props) {
    const invoice = document.invoice
    const submissionEnabled = useEInvoiceSubmissionEnabled()
    const { can } = usePermissions()
    const statusIcon: Record<string, any> = {
        prepared: FileText,
        submitted: Clock,
        validated: CheckCircle,
        rejected: XCircle,
        cancelled: XCircle,
        not_prepared: AlertCircle,
    }
    const Icon = statusIcon[document.status] || AlertCircle

    const formatCurrency = (amount: number | string) =>
        new Intl.NumberFormat("en-MY", { style: "currency", currency: "MYR" }).format(Number(amount || 0))

    const submit = () => router.post(route("einvoice.submit", document.id))
    const checkStatus = () => router.post(route("einvoice.check-status", document.id))

    return (
        <DashboardLayout header={`e-Invoice ${invoice.reference_number}`}>
            <Head title={`e-Invoice ${invoice.reference_number}`} />

            <div className="p-6 space-y-6">
                <div className="flex items-center justify-between">
                    <Button variant="ghost" asChild>
                        <Link href={route("einvoice.index")}>
                            <ArrowLeft className="mr-2 h-4 w-4" />
                            Back
                        </Link>
                    </Button>
                    <div className="flex gap-2">
                        {submissionEnabled && can('einvoice.submit') && document.status === "prepared" && <Button onClick={submit}>Submit</Button>}
                        {submissionEnabled && can('einvoice.submit') && document.uuid && <Button variant="outline" onClick={checkStatus}>Check Status</Button>}
                    </div>
                </div>

                <EInvoiceComingSoonBanner />

                <div className="grid gap-4 md:grid-cols-3">
                    <Card>
                        <CardHeader>
                            <CardTitle>Status</CardTitle>
                            <CardDescription>MyInvois document state</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <Badge className="gap-2 uppercase">
                                <Icon className="h-4 w-4" />
                                {document.status.replace("_", " ")}
                            </Badge>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader>
                            <CardTitle>Invoice</CardTitle>
                            <CardDescription>{invoice.customer?.name}</CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-1 text-sm">
                            <div>{invoice.reference_number}</div>
                            <div>{invoice.date}</div>
                            <div className="font-medium">{formatCurrency(invoice.total)}</div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader>
                            <CardTitle>MyInvois UUID</CardTitle>
                            <CardDescription>Sandbox demo identifier</CardDescription>
                        </CardHeader>
                        <CardContent className="break-all font-mono text-xs">
                            {document.uuid || "-"}
                        </CardContent>
                    </Card>
                </div>

                {document.validation_errors && (
                    <Card className="border-destructive">
                        <CardHeader>
                            <CardTitle>Validation Notes</CardTitle>
                        </CardHeader>
                        <CardContent className="text-sm text-destructive">
                            {document.validation_errors}
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>Invoice Lines</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Description</TableHead>
                                    <TableHead className="text-right">Qty</TableHead>
                                    <TableHead className="text-right">Unit Price</TableHead>
                                    <TableHead className="text-right">Total</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {invoice.items?.map((item: any) => (
                                    <TableRow key={item.id}>
                                        <TableCell>{item.description}</TableCell>
                                        <TableCell className="text-right">{item.quantity}</TableCell>
                                        <TableCell className="text-right">{formatCurrency(item.unit_price)}</TableCell>
                                        <TableCell className="text-right">{formatCurrency(item.total)}</TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Payload Preview</CardTitle>
                        <CardDescription>Demo UBL-style JSON sent to MyInvois sandbox</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <pre className="max-h-96 overflow-auto rounded bg-muted p-4 text-xs">
                            {JSON.stringify(document.einvoice_data, null, 2)}
                        </pre>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
