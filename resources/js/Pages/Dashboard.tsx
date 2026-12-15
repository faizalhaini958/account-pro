import DashboardLayout from '@/Layouts/DashboardLayout';
import { useModules } from '@/hooks/use-modules';
import { Head } from '@inertiajs/react';
import { StatCard } from '@/Components/StatCard';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/ui/card';
import { DollarSign, TrendingUp, TrendingDown, Package, FileText, MessageCircle } from 'lucide-react';
import { format, parseISO } from "date-fns";
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/ui/table';
import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

interface DashboardProps {
    metrics: {
        sales_today: number;
        receivables: number;
        payables: number;
        low_stock: number;
    };
    chartData: Array<{
        date: string;
        total: number;
    }>;
    recentInvoices: Array<{
        id: number;
        number: string;
        customer?: {
            name: string;
        };
        date: string;
        total: number;
        status: string;
    }>;
    whatsappReminders: number | null;
}

export default function Dashboard({ metrics, chartData, recentInvoices, whatsappReminders }: DashboardProps) {
    const { t, i18n } = useTranslation();
    const { moduleEnabled } = useModules();

    const formatCurrency = (amount: number) => {
        const locale = i18n.language === 'ms' ? 'ms-MY' : 'en-MY';
        return new Intl.NumberFormat(locale, {
            style: 'currency',
            currency: 'MYR',
        }).format(amount);
    };

    const getStatusColor = (status: string) => {
        const colors: Record<string, string> = {
            draft: 'bg-gray-100 text-gray-800',
            posted: 'bg-blue-100 text-blue-800',
            partial: 'bg-yellow-100 text-yellow-800',
            paid: 'bg-green-100 text-green-800',
            overdue: 'bg-red-100 text-red-800',
            void: 'bg-gray-100 text-gray-500',
        };
        return colors[status] || 'bg-gray-100 text-gray-800';
    };

    const weekTotal = chartData.reduce((sum, d) => sum + d.total, 0);
    const hasSales = chartData.some(d => d.total > 0);
    const compactCurrency = (amount: number) =>
        'RM ' + new Intl.NumberFormat('en-MY', { notation: 'compact', maximumFractionDigits: 1 }).format(amount);

    return (
        <DashboardLayout header={t('nav.dashboard')}>
            <Head title={t('nav.dashboard')} />

            <div className="p-6 space-y-6">
                {/* Welcome Section */}
                <div>
                    <h2 className="text-3xl font-bold tracking-tight">{t('dashboard.welcome')}</h2>
                    <p className="text-muted-foreground">
                        {t('dashboard.subtitle')}
                    </p>
                </div>

                {/* G2-03: WhatsApp reminders waiting to be sent */}
                {!!whatsappReminders && (
                    <Link
                        href={route('sales.reminders.index')}
                        className="flex items-center justify-between gap-4 rounded-lg border border-green-200 bg-green-50 p-4 text-green-900 hover:bg-green-100 dark:border-green-900 dark:bg-green-950 dark:text-green-100"
                    >
                        <span className="flex items-center gap-3">
                            <MessageCircle className="h-5 w-5 shrink-0" />
                            <span className="font-medium">{t('dashboard.whatsappReminders', { count: whatsappReminders })}</span>
                        </span>
                        <span className="text-sm underline">{t('dashboard.whatsappRemindersAction')}</span>
                    </Link>
                )}

                {/* Metrics Cards */}
                <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                    <StatCard
                        title={t('dashboard.salesToday')}
                        value={formatCurrency(metrics.sales_today)}
                        description={t('dashboard.desc.salesToday')}
                        icon={DollarSign}
                        className="border-[hsl(var(--chart-2)/0.3)] bg-[hsl(var(--chart-2)/0.06)] [&_svg]:text-chart-2"
                    />
                    <StatCard
                        title={t('dashboard.receivables')}
                        value={formatCurrency(metrics.receivables)}
                        description={t('dashboard.desc.receivables')}
                        icon={TrendingUp}
                        className="border-[hsl(var(--chart-3)/0.3)] bg-[hsl(var(--chart-3)/0.06)] [&_svg]:text-chart-3"
                    />
                    <StatCard
                        title={t('dashboard.payables')}
                        value={formatCurrency(metrics.payables)}
                        description={t('dashboard.desc.payables')}
                        icon={TrendingDown}
                        className="border-[hsl(var(--chart-1)/0.3)] bg-[hsl(var(--chart-1)/0.06)] [&_svg]:text-chart-1"
                    />
                    <StatCard
                        title={t('dashboard.lowStock')}
                        value={metrics.low_stock}
                        description={t('dashboard.desc.lowStock')}
                        icon={Package}
                        className={metrics.low_stock > 0
                            ? 'border-[hsl(var(--destructive)/0.3)] bg-[hsl(var(--destructive)/0.06)] [&_svg]:text-destructive'
                            : ''}
                    />
                </div>

                {/* Charts and Recent Activity */}
                <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-7">
                    {/* Sales Trend Chart */}
                    <Card className="col-span-4">
                        <CardHeader>
                            <CardTitle>{t('dashboard.salesTrend')}</CardTitle>
                            <CardDescription>{t('dashboard.last7Days')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <p className="mb-4 text-2xl font-bold">
                                {t('dashboard.weekTotal', { amount: formatCurrency(weekTotal) })}
                            </p>
                            <div className="relative h-[240px]">
                                <ResponsiveContainer width="100%" height="100%">
                                    <BarChart data={chartData} margin={{ top: 4, right: 4, left: 4, bottom: 0 }}>
                                        <CartesianGrid vertical={false} stroke="hsl(var(--border))" />
                                        <XAxis
                                            dataKey="date"
                                            tickLine={false}
                                            axisLine={false}
                                            tick={{ fill: 'hsl(var(--muted-foreground))', fontSize: 12 }}
                                            tickFormatter={(d: string) => format(parseISO(d), 'EEE d')}
                                        />
                                        <YAxis
                                            width={56}
                                            tickLine={false}
                                            axisLine={false}
                                            allowDecimals={false}
                                            domain={[0, hasSales ? 'auto' : 100]}
                                            tick={{ fill: 'hsl(var(--muted-foreground))', fontSize: 12 }}
                                            tickFormatter={(v: number) => compactCurrency(v)}
                                        />
                                        <Tooltip
                                            cursor={{ fill: 'hsl(var(--muted))' }}
                                            contentStyle={{
                                                background: 'hsl(var(--popover))',
                                                border: '1px solid hsl(var(--border))',
                                                borderRadius: 8,
                                                color: 'hsl(var(--popover-foreground))',
                                            }}
                                            labelFormatter={(d) => format(parseISO(String(d)), 'EEEE, d MMM yyyy')}
                                            formatter={(value) => [formatCurrency(Number(value) || 0), t('dashboard.salesTrend')]}
                                        />
                                        <Bar dataKey="total" fill="#2563eb" radius={[4, 4, 0, 0]} maxBarSize={48} />
                                    </BarChart>
                                </ResponsiveContainer>
                                {!hasSales && (
                                    <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
                                        <p className="text-sm text-muted-foreground">{t('dashboard.noSalesLast7Days')}</p>
                                    </div>
                                )}
                            </div>
                        </CardContent>
                    </Card>

                    {/* Recent Invoices */}
                    <Card className="col-span-3">
                        <CardHeader>
                            <CardTitle>{t('dashboard.recentInvoices')}</CardTitle>
                            <CardDescription>{t('dashboard.latestInvoices')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="space-y-4">
                                {recentInvoices.length === 0 ? (
                                    <p className="text-sm text-muted-foreground text-center py-4">
                                        {t('dashboard.noInvoices')}
                                    </p>
                                ) : (
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('sales.invoiceNumber')}</TableHead>
                                                <TableHead>{t('sales.customer')}</TableHead>
                                                <TableHead className="text-right">{t('sales.amount')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {recentInvoices.map((invoice) => (
                                                <TableRow key={invoice.id}>
                                                    <TableCell>
                                                        <Link
                                                            href={route('sales.invoices.show', invoice.id)}
                                                            className="font-medium hover:underline block"
                                                        >
                                                            {invoice.number}
                                                        </Link>
                                                        <div className="text-xs text-muted-foreground">
                                                            {format(new Date(invoice.date), "dd/MM/yyyy")}
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="text-sm">
                                                        {invoice.customer?.name || 'Unknown Customer'}
                                                    </TableCell>
                                                    <TableCell className="text-right font-medium">
                                                        {formatCurrency(invoice.total)}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                )}
                            </div>
                        </CardContent>
                    </Card>
                </div>

                {/* Quick Actions */}
                <Card>
                    <CardHeader>
                        <CardTitle>{t('dashboard.quickActions')}</CardTitle>
                        <CardDescription>{t('dashboard.commonTasks')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <div className="grid gap-2 md:grid-cols-2 lg:grid-cols-4">
                            <Link
                                href={route('sales.invoices.index')}
                                className="flex items-center gap-2 p-3 rounded-lg border hover:bg-accent transition-colors"
                            >
                                <FileText className="h-5 w-5 text-blue-600" />
                                <span className="font-medium">{t('sales.invoices')}</span>
                            </Link>
                            {moduleEnabled('bills') && (
                                <Link
                                    href={route('purchase.invoices.index')}
                                    className="flex items-center gap-2 p-3 rounded-lg border hover:bg-accent transition-colors"
                                >
                                    <FileText className="h-5 w-5 text-orange-600" />
                                    <span className="font-medium">{t('purchases.invoices')}</span>
                                </Link>
                            )}
                            <Link
                                href={route('sales.receipts.index')}
                                className="flex items-center gap-2 p-3 rounded-lg border hover:bg-accent transition-colors"
                            >
                                <DollarSign className="h-5 w-5 text-green-600" />
                                <span className="font-medium">{t('sales.receipts')}</span>
                            </Link>
                            <Link
                                href={route('reports.profit-and-loss')}
                                className="flex items-center gap-2 p-3 rounded-lg border hover:bg-accent transition-colors"
                            >
                                <TrendingUp className="h-5 w-5 text-purple-600" />
                                <span className="font-medium">{t('dashboard.viewReports')}</span>
                            </Link>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    );
}
