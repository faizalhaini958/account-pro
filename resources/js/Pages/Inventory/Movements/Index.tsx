import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link, router } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { useState, type FormEvent } from "react"
import { ArrowDownToLine, ArrowUpFromLine, ChevronLeft, ChevronRight, Filter, History, PackageOpen } from "lucide-react"
import { Badge } from "@/Components/ui/badge"
import { Button } from "@/Components/ui/button"
import { Card, CardContent, CardHeader, CardTitle } from "@/Components/ui/card"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { StatCard } from "@/Components/StatCard"
import { formatCurrency, formatDate } from "@/lib/format"
import { cn } from "@/lib/utils"

interface Movement {
    id: number
    date: string | null
    type: string
    product: { id: number; name: string; sku: string | null } | null
    reference: string | null
    notes: string | null
    quantity: number
    unit_cost: number
    total_cost: number
    balance_after: number
    reversed: boolean
    source_url: string | null
}

interface Paginated<T> {
    data: T[]
    current_page: number
    last_page: number
    per_page: number
    total: number
    from: number | null
    to: number | null
}

interface Filters {
    product_id?: string | number
    type?: string
    from_date?: string
    to_date?: string
    search?: string
}

interface Props {
    movements: Paginated<Movement>
    summary: { entries: number; qty_in: number; qty_out: number; value_in: number; value_out: number }
    products: Array<{ id: number; name: string; sku: string | null }>
    types: string[]
    filters: Filters
}

const ALL = "all"

const qtyFormat = new Intl.NumberFormat("en-MY", { maximumFractionDigits: 2 })
const formatQty = (value: number) => qtyFormat.format(value)

// Purchases and opening stock stand out, sales are muted, returns and adjustments are outlined.
const typeVariant = (type: string): "default" | "secondary" | "outline" => {
    if (type === "purchase" || type === "opening_balance") return "default"
    if (type === "sale") return "secondary"
    return "outline"
}

export default function Index({ movements, summary, products, types, filters }: Props) {
    const { t } = useTranslation()
    const [local, setLocal] = useState<Filters>({ ...filters, product_id: filters.product_id?.toString() })

    const hasFilters = Object.values(filters).some((v) => v !== undefined && v !== "")

    const visit = (params: Filters & { page?: number }) => {
        const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== "" && v !== ALL))
        router.get(route("inventory.movements.index"), clean, { preserveState: true, preserveScroll: true })
    }

    const apply = (e?: FormEvent) => {
        e?.preventDefault()
        visit(local)
    }

    const clear = () => {
        setLocal({})
        visit({})
    }

    const set = (key: keyof Filters, value: string) => setLocal((prev) => ({ ...prev, [key]: value === ALL ? undefined : value }))

    return (
        <DashboardLayout header={t("nav.stockMovements")}>
            <Head title={t("nav.stockMovements")} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                <div className="space-y-1">
                    <h2 className="text-3xl font-bold tracking-tight">{t("nav.stockMovements")}</h2>
                    <p className="text-muted-foreground">{t("stockMovements.description")}</p>
                </div>

                <div className="grid gap-4 md:grid-cols-3">
                    <StatCard title={t("stockMovements.entries")} value={summary.entries.toLocaleString("en-MY")} icon={History} />
                    <StatCard
                        title={t("stockMovements.stockIn")}
                        value={formatCurrency(summary.value_in)}
                        description={t("stockMovements.units", { qty: formatQty(summary.qty_in) })}
                        icon={ArrowDownToLine}
                    />
                    <StatCard
                        title={t("stockMovements.stockOut")}
                        value={formatCurrency(summary.value_out)}
                        description={t("stockMovements.units", { qty: formatQty(summary.qty_out) })}
                        icon={ArrowUpFromLine}
                    />
                </div>

                <Card>
                    <CardHeader className="pb-3">
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Filter className="h-4 w-4" />
                            {t("stockMovements.filters")}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={apply} className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-6">
                            <div className="space-y-2 lg:col-span-2">
                                <Label>{t("stockMovements.product")}</Label>
                                <Select value={local.product_id?.toString() ?? ALL} onValueChange={(v) => set("product_id", v)}>
                                    <SelectTrigger>
                                        <SelectValue placeholder={t("stockMovements.allProducts")} />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL}>{t("stockMovements.allProducts")}</SelectItem>
                                        {products.map((p) => (
                                            <SelectItem key={p.id} value={p.id.toString()}>
                                                {p.name}
                                                {p.sku ? ` (${p.sku})` : ""}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-2">
                                <Label>{t("stockMovements.type")}</Label>
                                <Select value={local.type ?? ALL} onValueChange={(v) => set("type", v)}>
                                    <SelectTrigger>
                                        <SelectValue placeholder={t("stockMovements.allTypes")} />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL}>{t("stockMovements.allTypes")}</SelectItem>
                                        {types.map((type) => (
                                            <SelectItem key={type} value={type}>
                                                {t(`stockMovements.type.${type}`)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="from_date">{t("stockMovements.fromDate")}</Label>
                                <Input id="from_date" type="date" value={local.from_date ?? ""} onChange={(e) => set("from_date", e.target.value)} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="to_date">{t("stockMovements.toDate")}</Label>
                                <Input id="to_date" type="date" value={local.to_date ?? ""} onChange={(e) => set("to_date", e.target.value)} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="search">{t("stockMovements.search")}</Label>
                                <Input
                                    id="search"
                                    placeholder={t("stockMovements.searchPlaceholder")}
                                    value={local.search ?? ""}
                                    onChange={(e) => set("search", e.target.value)}
                                />
                            </div>

                            <div className="flex items-end gap-2 lg:col-span-6 lg:justify-end">
                                <Button type="button" variant="outline" onClick={clear} disabled={!hasFilters}>
                                    {t("stockMovements.clear")}
                                </Button>
                                <Button type="submit">{t("stockMovements.apply")}</Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent className="p-0">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t("stockMovements.date")}</TableHead>
                                    <TableHead>{t("stockMovements.product")}</TableHead>
                                    <TableHead>{t("stockMovements.type")}</TableHead>
                                    <TableHead>{t("stockMovements.reference")}</TableHead>
                                    <TableHead className="text-right">{t("stockMovements.in")}</TableHead>
                                    <TableHead className="text-right">{t("stockMovements.out")}</TableHead>
                                    <TableHead className="text-right">{t("stockMovements.unitCost")}</TableHead>
                                    <TableHead className="text-right">{t("stockMovements.value")}</TableHead>
                                    <TableHead className="text-right" title={t("stockMovements.balanceHint")}>
                                        {t("stockMovements.balance")}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {movements.data.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={9} className="py-12 text-center">
                                            <PackageOpen className="mx-auto mb-2 h-8 w-8 text-muted-foreground" />
                                            <div className="font-medium">{t("stockMovements.empty")}</div>
                                            <div className="text-sm text-muted-foreground">{t("stockMovements.emptyHint")}</div>
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    movements.data.map((m) => (
                                        <TableRow key={m.id} className={cn(m.reversed && "text-muted-foreground")}>
                                            <TableCell className="whitespace-nowrap">{formatDate(m.date)}</TableCell>
                                            <TableCell>
                                                {m.product ? (
                                                    <button
                                                        type="button"
                                                        className="text-left hover:underline"
                                                        onClick={() => {
                                                            const next = { ...local, product_id: m.product!.id.toString() }
                                                            setLocal(next)
                                                            visit(next)
                                                        }}
                                                    >
                                                        <div className="font-medium">{m.product.name}</div>
                                                        {m.product.sku && <div className="text-xs text-muted-foreground">{m.product.sku}</div>}
                                                    </button>
                                                ) : (
                                                    <span className="text-muted-foreground">—</span>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                <Badge variant={typeVariant(m.type)} className="whitespace-nowrap">
                                                    {t(`stockMovements.type.${m.type}`, { defaultValue: m.type })}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex flex-wrap items-center gap-2">
                                                    {m.source_url ? (
                                                        <Link href={m.source_url} className="text-primary hover:underline">
                                                            {m.reference || "—"}
                                                        </Link>
                                                    ) : (
                                                        <span>{m.reference || "—"}</span>
                                                    )}
                                                    {m.reversed && (
                                                        <Badge variant="outline" className="text-xs" title={t("stockMovements.reversedHint")}>
                                                            {t("stockMovements.reversed")}
                                                        </Badge>
                                                    )}
                                                </div>
                                                {m.notes && <div className="text-xs text-muted-foreground">{m.notes}</div>}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums text-green-600 dark:text-green-500">
                                                {m.quantity > 0 ? `+${formatQty(m.quantity)}` : ""}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums text-red-600 dark:text-red-500">
                                                {m.quantity < 0 ? `−${formatQty(Math.abs(m.quantity))}` : ""}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">{formatCurrency(m.unit_cost)}</TableCell>
                                            <TableCell className="text-right tabular-nums">{formatCurrency(Math.abs(m.total_cost))}</TableCell>
                                            <TableCell className="text-right font-medium tabular-nums">{formatQty(m.balance_after)}</TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                {movements.last_page > 1 && (
                    <div className="flex items-center justify-between px-2">
                        <p className="text-sm text-muted-foreground">
                            {t("stockMovements.showing", { from: movements.from, to: movements.to, total: movements.total })}
                        </p>
                        <div className="flex items-center gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => visit({ ...filters, page: movements.current_page - 1 })}
                                disabled={movements.current_page === 1}
                            >
                                <ChevronLeft className="h-4 w-4" />
                            </Button>
                            <span className="text-sm">
                                {t("stockMovements.page", { current: movements.current_page, last: movements.last_page })}
                            </span>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => visit({ ...filters, page: movements.current_page + 1 })}
                                disabled={movements.current_page === movements.last_page}
                            >
                                <ChevronRight className="h-4 w-4" />
                            </Button>
                        </div>
                    </div>
                )}
            </div>
        </DashboardLayout>
    )
}
