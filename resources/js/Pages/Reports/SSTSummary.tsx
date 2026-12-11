import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, router } from "@inertiajs/react"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Download } from "lucide-react"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { useState } from "react"

interface RateRow {
    rate: number
    taxable_amount: number
    tax: number
    credit_note_tax?: number
    net_tax?: number
    count: number
}

interface SSTSummaryProps {
    report: {
        period: { start: string; end: string }
        sales: { total_sales: number; total_sst: number; transaction_count: number; by_rate: RateRow[] }
        credit_notes: { total_sst: number; transaction_count: number }
        purchases: { total_purchases: number; total_sst: number; transaction_count: number; by_rate: RateRow[] }
        summary: { output_tax: number; input_tax: number; net_sst_payable: number }
        gl_check: { gl_output_tax: number | null; difference: number | null }
    }
    filters: { start_date: string; end_date: string }
}

const formatCurrency = (amount: number) =>
    new Intl.NumberFormat("en-MY", { style: "currency", currency: "MYR" }).format(Number(amount || 0))

/** P2-05: SST summary (output tax by rate, credit notes, GL cross-check). */
export default function SSTSummary({ report, filters }: SSTSummaryProps) {
    const [startDate, setStartDate] = useState(filters.start_date)
    const [endDate, setEndDate] = useState(filters.end_date)

    const apply = () => router.get(route("reports.sst-summary"), { start_date: startDate, end_date: endDate }, { preserveState: true })
    const exportCsv = () => {
        window.location.href = route("reports.sst-summary", { start_date: startDate, end_date: endDate, format: "csv" })
    }

    const difference = report.gl_check.difference

    return (
        <DashboardLayout header="Ringkasan SST / SST Summary">
            <Head title="SST Summary" />

            <div className="p-6 space-y-6">
                <Card>
                    <CardHeader>
                        <CardTitle>Tempoh / Period</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                            <div>
                                <Label htmlFor="start_date">Start Date</Label>
                                <Input id="start_date" type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)} />
                            </div>
                            <div>
                                <Label htmlFor="end_date">End Date</Label>
                                <Input id="end_date" type="date" value={endDate} onChange={(e) => setEndDate(e.target.value)} />
                            </div>
                            <div className="flex items-end gap-2">
                                <Button onClick={apply}>Apply</Button>
                                <Button variant="outline" onClick={exportCsv}>
                                    <Download className="mr-2 h-4 w-4" />
                                    CSV
                                </Button>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                <div className="grid gap-4 md:grid-cols-3">
                    <Card>
                        <CardHeader className="pb-2"><CardDescription>Output SST (sales + cash sales)</CardDescription></CardHeader>
                        <CardContent className="text-2xl font-bold">{formatCurrency(report.sales.total_sst)}</CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2"><CardDescription>Less: credit notes</CardDescription></CardHeader>
                        <CardContent className="text-2xl font-bold">{formatCurrency(report.credit_notes.total_sst)}</CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2"><CardDescription>SST payable</CardDescription></CardHeader>
                        <CardContent className="text-2xl font-bold text-blue-600">{formatCurrency(report.summary.net_sst_payable)}</CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Output tax by rate</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Rate</TableHead>
                                    <TableHead className="text-right">Taxable amount</TableHead>
                                    <TableHead className="text-right">SST</TableHead>
                                    <TableHead className="text-right">Credit notes</TableHead>
                                    <TableHead className="text-right">Net SST</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {report.sales.by_rate.length === 0 && (
                                    <TableRow><TableCell colSpan={5} className="text-center text-muted-foreground">No sales in this period</TableCell></TableRow>
                                )}
                                {report.sales.by_rate.map((row) => (
                                    <TableRow key={row.rate}>
                                        <TableCell>{Number(row.rate)}%</TableCell>
                                        <TableCell className="text-right">{formatCurrency(row.taxable_amount)}</TableCell>
                                        <TableCell className="text-right">{formatCurrency(row.tax)}</TableCell>
                                        <TableCell className="text-right">{formatCurrency(row.credit_note_tax ?? 0)}</TableCell>
                                        <TableCell className="text-right font-medium">{formatCurrency(row.net_tax ?? row.tax)}</TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Semakan lejar / GL cross-check</CardTitle>
                        <CardDescription>Movement of the SST payable account for the same period. The difference should be zero.</CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-2">
                        <div className="flex justify-between"><span>SST per documents</span><span>{formatCurrency(report.summary.output_tax)}</span></div>
                        <div className="flex justify-between">
                            <span>SST per GL</span>
                            <span>{report.gl_check.gl_output_tax === null ? "No SST account mapped" : formatCurrency(report.gl_check.gl_output_tax)}</span>
                        </div>
                        {difference !== null && (
                            <div className={`flex justify-between font-bold ${Number(difference) !== 0 ? "text-red-600" : ""}`}>
                                <span>Difference</span>
                                <span>{formatCurrency(difference)}</span>
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Purchases (information only)</CardTitle>
                        <CardDescription>
                            SST paid on purchases cannot be claimed back under Malaysian SST, so it is not deducted.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="flex justify-between">
                        <span>SST paid on {report.purchases.transaction_count} purchase invoice(s)</span>
                        <span>{formatCurrency(report.purchases.total_sst)}</span>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
