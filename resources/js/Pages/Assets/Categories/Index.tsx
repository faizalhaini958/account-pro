import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/Components/ui/table"
import { Badge } from "@/Components/ui/badge"
import { Checkbox } from "@/Components/ui/checkbox"
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from "@/Components/ui/dialog"
import { Plus, Pencil, Trash2, MoreHorizontal } from "lucide-react"
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu"
import { useState } from "react"
import { usePermissions } from "@/hooks/use-permissions"

interface Category {
    id: number
    code: string
    name: string
    description?: string
    depreciation_method: string
    useful_life_years?: number
    depreciation_rate?: number
    salvage_value_percent: number
    is_active: boolean
    assets_count: number
    asset_account?: { id: number; code: string; name: string }
    depreciation_account?: { id: number; code: string; name: string }
    accumulated_depreciation_account?: { id: number; code: string; name: string }
}

interface Props {
    categories: Category[]
}

const methodLabels: Record<string, string> = {
    straight_line: 'Straight Line',
    declining_balance: 'Declining Balance',
    sum_of_years: 'Sum of Years',
    none: 'No Depreciation',
}

export default function Index({ categories }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [open, setOpen] = useState(false)
    const [editCategory, setEditCategory] = useState<Category | null>(null)

    const { data, setData, post, patch, processing, errors, reset } = useForm({
        code: '',
        name: '',
        description: '',
        depreciation_method: 'straight_line',
        useful_life_years: '',
        depreciation_rate: '',
        salvage_value_percent: '0',
        is_active: true,
    })

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        if (editCategory) {
            patch(route('assets.categories.update', editCategory.id), {
                onSuccess: () => {
                    setOpen(false)
                    setEditCategory(null)
                    reset()
                },
            })
        } else {
            post(route('assets.categories.store'), {
                onSuccess: () => {
                    setOpen(false)
                    reset()
                },
            })
        }
    }

    const handleEdit = (category: Category) => {
        setEditCategory(category)
        setData({
            code: category.code,
            name: category.name,
            description: category.description || '',
            depreciation_method: category.depreciation_method,
            useful_life_years: category.useful_life_years?.toString() || '',
            depreciation_rate: category.depreciation_rate?.toString() || '',
            salvage_value_percent: category.salvage_value_percent.toString(),
            is_active: category.is_active,
        })
        setOpen(true)
    }

    const handleDelete = (category: Category) => {
        if (confirm(t('assets.deleteCategoryConfirm'))) {
            router.delete(route('assets.categories.destroy', category.id))
        }
    }

    const handleOpenChange = (open: boolean) => {
        setOpen(open)
        if (!open) {
            setEditCategory(null)
            reset()
        }
    }

    return (
        <DashboardLayout header={t('assets.categories')}>
            <Head title={t('assets.categories')} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                <div className="flex items-center justify-between">
                    <h2 className="text-3xl font-bold tracking-tight">{t('assets.categories')}</h2>
                    <Dialog open={open} onOpenChange={handleOpenChange}>
                        {can('assets.create') && (
                        <DialogTrigger asChild>
                            <Button>
                                <Plus className="mr-2 h-4 w-4" />
                                {t('assets.newCategory')}
                            </Button>
                        </DialogTrigger>
                        )}
                        <DialogContent className="max-w-2xl">
                            <DialogHeader>
                                <DialogTitle>
                                    {editCategory ? t('assets.editCategory') : t('assets.newCategory')}
                                </DialogTitle>
                                <DialogDescription>
                                    {t('assets.categoryDesc')}
                                </DialogDescription>
                            </DialogHeader>
                            <form onSubmit={handleSubmit} className="space-y-4">
                                <div className="grid gap-4 md:grid-cols-2">
                                    <div>
                                        <Label htmlFor="code">{t('assets.code')} *</Label>
                                        <Input
                                            id="code"
                                            value={data.code}
                                            onChange={(e) => setData('code', e.target.value)}
                                            required
                                        />
                                        {errors.code && <p className="text-sm text-red-500 mt-1">{errors.code}</p>}
                                    </div>
                                    <div>
                                        <Label htmlFor="name">{t('assets.name')} *</Label>
                                        <Input
                                            id="name"
                                            value={data.name}
                                            onChange={(e) => setData('name', e.target.value)}
                                            required
                                        />
                                        {errors.name && <p className="text-sm text-red-500 mt-1">{errors.name}</p>}
                                    </div>
                                </div>

                                <div>
                                    <Label htmlFor="description">{t('assets.description')}</Label>
                                    <Textarea
                                        id="description"
                                        value={data.description}
                                        onChange={(e) => setData('description', e.target.value)}
                                        rows={2}
                                    />
                                </div>

                                <div className="grid gap-4 md:grid-cols-2">
                                    <div>
                                        <Label htmlFor="depreciation_method">{t('assets.depreciationMethod')}</Label>
                                        <Select value={data.depreciation_method} onValueChange={(val) => setData('depreciation_method', val)}>
                                            <SelectTrigger>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="straight_line">{t('assets.methods.straightLine')}</SelectItem>
                                                <SelectItem value="declining_balance">{t('assets.methods.decliningBalance')}</SelectItem>
                                                <SelectItem value="sum_of_years">{t('assets.methods.sumOfYears')}</SelectItem>
                                                <SelectItem value="none">{t('assets.methods.none')}</SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div>
                                        <Label htmlFor="useful_life_years">{t('assets.usefulLifeYears')}</Label>
                                        <Input
                                            id="useful_life_years"
                                            type="number"
                                            value={data.useful_life_years}
                                            onChange={(e) => setData('useful_life_years', e.target.value)}
                                        />
                                    </div>
                                </div>

                                <div className="grid gap-4 md:grid-cols-2">
                                    {data.depreciation_method === 'declining_balance' && (
                                        <div>
                                            <Label htmlFor="depreciation_rate">{t('assets.depreciationRate')} (%)</Label>
                                            <Input
                                                id="depreciation_rate"
                                                type="number"
                                                step="0.01"
                                                value={data.depreciation_rate}
                                                onChange={(e) => setData('depreciation_rate', e.target.value)}
                                            />
                                        </div>
                                    )}
                                    <div>
                                        <Label htmlFor="salvage_value_percent">{t('assets.salvageValuePercent')} (%)</Label>
                                        <Input
                                            id="salvage_value_percent"
                                            type="number"
                                            step="0.01"
                                            value={data.salvage_value_percent}
                                            onChange={(e) => setData('salvage_value_percent', e.target.value)}
                                        />
                                    </div>
                                </div>

                                <div className="flex items-center space-x-2">
                                    <Checkbox
                                        id="is_active"
                                        checked={data.is_active}
                                        onCheckedChange={(checked) => setData('is_active', !!checked)}
                                    />
                                    <Label htmlFor="is_active">{t('common.active')}</Label>
                                </div>

                                <DialogFooter>
                                    <Button type="button" variant="outline" onClick={() => handleOpenChange(false)}>
                                        {t('common.cancel')}
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {editCategory ? t('common.save') : t('common.create')}
                                    </Button>
                                </DialogFooter>
                            </form>
                        </DialogContent>
                    </Dialog>
                </div>

                <Card>
                    <CardContent className="p-0">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('assets.code')}</TableHead>
                                    <TableHead>{t('assets.name')}</TableHead>
                                    <TableHead>{t('assets.depreciationMethod')}</TableHead>
                                    <TableHead>{t('assets.usefulLife')}</TableHead>
                                    <TableHead className="text-center">{t('assets.assetsCount')}</TableHead>
                                    <TableHead>{t('common.status')}</TableHead>
                                    <TableHead className="w-[70px]"></TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {categories.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={7} className="text-center py-8 text-muted-foreground">
                                            {t('assets.noCategoriesFound')}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    categories.map((category) => (
                                        <TableRow key={category.id}>
                                            <TableCell className="font-medium">{category.code}</TableCell>
                                            <TableCell>
                                                <div>
                                                    <div>{category.name}</div>
                                                    {category.description && (
                                                        <div className="text-sm text-muted-foreground">{category.description}</div>
                                                    )}
                                                </div>
                                            </TableCell>
                                            <TableCell>{methodLabels[category.depreciation_method]}</TableCell>
                                            <TableCell>
                                                {category.useful_life_years ? `${category.useful_life_years} years` : '-'}
                                            </TableCell>
                                            <TableCell className="text-center">{category.assets_count}</TableCell>
                                            <TableCell>
                                                <Badge variant={category.is_active ? 'default' : 'secondary'}>
                                                    {category.is_active ? t('common.active') : t('common.inactive')}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                {(can('assets.edit') || can('assets.delete')) && (
                                                <DropdownMenu>
                                                    <DropdownMenuTrigger asChild>
                                                        <Button variant="ghost" className="h-8 w-8 p-0">
                                                            <MoreHorizontal className="h-4 w-4" />
                                                        </Button>
                                                    </DropdownMenuTrigger>
                                                    <DropdownMenuContent align="end">
                                                        {can('assets.edit') && (
                                                        <DropdownMenuItem onClick={() => handleEdit(category)}>
                                                            <Pencil className="mr-2 h-4 w-4" />
                                                            {t('common.edit')}
                                                        </DropdownMenuItem>
                                                        )}
                                                        {can('assets.delete') && (
                                                        <DropdownMenuItem
                                                            onClick={() => handleDelete(category)}
                                                            className="text-red-600"
                                                            disabled={category.assets_count > 0}
                                                        >
                                                            <Trash2 className="mr-2 h-4 w-4" />
                                                            {t('common.delete')}
                                                        </DropdownMenuItem>
                                                        )}
                                                    </DropdownMenuContent>
                                                </DropdownMenu>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>
            </div>
        </DashboardLayout>
    )
}
