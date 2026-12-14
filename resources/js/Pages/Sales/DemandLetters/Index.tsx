import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Badge } from "@/Components/ui/badge"
import { Button } from "@/Components/ui/button"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { formatCurrency, formatDate } from "@/lib/format"
import { DemandStatus, demandStatusClass } from "./Show"

// G3-03: Letters of Demand issued by the company. New letters start from a customer's statement.

interface Row {
    id: number
    number: string
    customer: string | null
    customer_id: number
    issued_on: string
    deadline_on: string
    amount: number
    status: DemandStatus
}

interface Props {
    letters: { data: Row[]; links: { url: string | null; label: string; active: boolean }[] }
    filters: { status: string | null }
}

const STATUSES = ["", "issued", "settled", "withdrawn"] as const

export default function DemandLettersIndex({ letters, filters }: Props) {
    const { t } = useTranslation()
    const today = new Date().toISOString().slice(0, 10)

    return (
        <DashboardLayout header={t("demand.listTitle")}>
            <Head title={t("demand.listTitle")} />

            <div className="space-y-6 p-6">
                <Card>
                    <CardHeader>
                        <CardTitle>{t("demand.listTitle")}</CardTitle>
                        <CardDescription>{t("demand.listDesc")}</CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="flex flex-wrap gap-1">
                            {STATUSES.map((s) => (
                                <Button
                                    key={s || "all"}
                                    size="sm"
                                    variant={(filters.status ?? "") === s ? "secondary" : "ghost"}
                                    onClick={() => router.get(route("sales.demand-letters.index"), s ? { status: s } : {}, { preserveState: true })}
                                >
                                    {s ? t(`demand.status.${s}`) : t("demand.all")}
                                </Button>
                            ))}
                        </div>

                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t("demand.number")}</TableHead>
                                    <TableHead>{t("statements.customer")}</TableHead>
                                    <TableHead>{t("demand.issuedOn")}</TableHead>
                                    <TableHead>{t("demand.deadline")}</TableHead>
                                    <TableHead className="text-right">{t("demand.amountDemanded")}</TableHead>
                                    <TableHead>{t("statements.status")}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {letters.data.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={6} className="text-center text-muted-foreground">
                                            {t("demand.none")}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {letters.data.map((l) => (
                                    <TableRow key={l.id}>
                                        <TableCell>
                                            <Link href={route("sales.demand-letters.show", l.id)} className="font-medium hover:underline">
                                                {l.number}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            <Link href={route("sales.customers.statement", l.customer_id)} className="hover:underline">
                                                {l.customer}
                                            </Link>
                                        </TableCell>
                                        <TableCell>{formatDate(l.issued_on)}</TableCell>
                                        <TableCell className={l.status === "issued" && l.deadline_on < today ? "text-red-600" : ""}>{formatDate(l.deadline_on)}</TableCell>
                                        <TableCell className="text-right tabular-nums">{formatCurrency(l.amount)}</TableCell>
                                        <TableCell>
                                            <Badge variant="outline" className={demandStatusClass[l.status]}>
                                                {t(`demand.status.${l.status}`)}
                                            </Badge>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>

                        {letters.links.length > 3 && (
                            <div className="flex flex-wrap justify-end gap-1">
                                {letters.links.map((link, i) => (
                                    <Button key={i} size="sm" variant={link.active ? "secondary" : "ghost"} disabled={!link.url} onClick={() => link.url && router.get(link.url)}>
                                        <span dangerouslySetInnerHTML={{ __html: link.label }} />
                                    </Button>
                                ))}
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
