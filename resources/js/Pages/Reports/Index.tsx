import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, Link } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { usePermissions } from "@/hooks/use-permissions"
import { ArrowUpRight, FileText, TrendingUp, Scale, Clock, DollarSign, Truck, Package, History, Mail } from "lucide-react"

export default function ReportsIndex() {
    const { t } = useTranslation()
    const { can } = usePermissions()

    const groups = [
        {
            title: t("reports.group.performance"),
            description: t("reports.group.performanceDesc"),
            reports: [
                { name: t("reports.profitLoss"), description: t("reports.desc.profitLoss"), icon: TrendingUp, href: route("reports.profit-and-loss"), iconStyle: "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400" },
                { name: t("reports.balanceSheet"), description: t("reports.desc.balanceSheet"), icon: Scale, href: route("reports.balance-sheet"), iconStyle: "bg-blue-500/10 text-blue-600 dark:text-blue-400" },
                { name: t("reports.trialBalance"), description: t("reports.desc.trialBalance"), icon: FileText, href: route("reports.trial-balance"), iconStyle: "bg-violet-500/10 text-violet-600 dark:text-violet-400" },
            ],
        },
        {
            title: t("reports.group.owed"),
            description: t("reports.group.owedDesc"),
            reports: [
                { name: t("reports.arAging"), description: t("reports.desc.arAging"), icon: Clock, href: route("reports.ar-aging"), iconStyle: "bg-orange-500/10 text-orange-600 dark:text-orange-400" },
                { name: t("reports.apAging"), description: t("reports.desc.apAging"), icon: Truck, href: route("reports.ap-aging"), iconStyle: "bg-amber-500/10 text-amber-600 dark:text-amber-400" },
                ...(can("sales.view") ? [{ name: t("statements.reportName"), description: t("statements.reportDesc"), icon: Mail, href: route("sales.statements.index"), iconStyle: "bg-sky-500/10 text-sky-600 dark:text-sky-400" }] : []),
            ],
        },
        {
            title: t("reports.group.records"),
            description: t("reports.group.recordsDesc"),
            reports: [
                { name: t("reports.inventory"), description: t("reports.desc.inventory"), icon: Package, href: route("reports.inventory-valuation"), iconStyle: "bg-teal-500/10 text-teal-600 dark:text-teal-400" },
                { name: t("reports.sst"), description: t("reports.desc.sst"), icon: DollarSign, href: route("reports.sst-summary"), iconStyle: "bg-rose-500/10 text-rose-600 dark:text-rose-400" },
                { name: t("reports.audit"), description: t("reports.desc.audit"), icon: History, href: route("reports.audit-trail"), iconStyle: "bg-slate-500/10 text-slate-600 dark:text-slate-400" },
            ],
        },
    ]

    return (
        <DashboardLayout header={t("reports.title")}>
            <Head title={t("reports.title")} />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
                <div className="mb-9 border-b border-border pb-6">
                    <h1 className="text-2xl font-semibold tracking-tight sm:text-3xl">{t("reports.title")}</h1>
                    <p className="mt-2 text-sm text-muted-foreground sm:text-base">{t("reports.subtitle")}</p>
                </div>

                <div className="space-y-9">
                    {groups.map((group) => (
                        <section key={group.title} aria-label={group.title}>
                            <div className="mb-4">
                                <h2 className="text-lg font-semibold tracking-tight">{group.title}</h2>
                                <p className="mt-0.5 text-sm text-muted-foreground">{group.description}</p>
                            </div>
                            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                {group.reports.map((report) => {
                                    const Icon = report.icon
                                    return (
                                        <Link
                                            key={report.href}
                                            href={report.href}
                                            className="group flex min-h-32 flex-col rounded-xl border border-border bg-card p-5 transition-colors hover:border-foreground/25 hover:bg-accent/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                                        >
                                            <div className="flex items-start justify-between gap-4">
                                                <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${report.iconStyle}`}>
                                                    <Icon className="h-5 w-5" aria-hidden="true" />
                                                </span>
                                                <ArrowUpRight className="h-4 w-4 text-muted-foreground transition-transform group-hover:-translate-y-0.5 group-hover:translate-x-0.5 group-hover:text-foreground" aria-hidden="true" />
                                            </div>
                                            <div className="mt-4">
                                                <h3 className="font-semibold leading-snug">{report.name}</h3>
                                                <p className="mt-1 text-sm leading-5 text-muted-foreground">{report.description}</p>
                                            </div>
                                        </Link>
                                    )
                                })}
                            </div>
                        </section>
                    ))}
                </div>
            </main>
        </DashboardLayout>
    )
}
