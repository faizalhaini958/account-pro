import DashboardLayout from "@/Layouts/DashboardLayout"
import { Head, router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Button } from "@/Components/ui/button"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Textarea } from "@/Components/ui/textarea"
import { Card, CardContent } from "@/Components/ui/card"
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
import { Plus, Pencil, Trash2, MoreHorizontal, MapPin } from "lucide-react"
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu"
import { useState } from "react"
import { usePermissions } from "@/hooks/use-permissions"
import { AddressSuggestions } from "@/Components/AddressSuggestions"

interface Location {
    id: number
    code: string
    name: string
    address?: string
    city?: string
    state?: string
    country?: string
    contact_person?: string
    contact_phone?: string
    is_active: boolean
    assets_count: number
}

interface Props {
    locations: Location[]
}

export default function Index({ locations }: Props) {
    const { t } = useTranslation()
    const { can } = usePermissions()
    const [open, setOpen] = useState(false)
    const [editLocation, setEditLocation] = useState<Location | null>(null)

    const { data, setData, post, patch, processing, errors, reset } = useForm({
        code: '',
        name: '',
        address: '',
        city: '',
        state: '',
        country: 'Malaysia',
        contact_person: '',
        contact_phone: '',
        is_active: true,
    })

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault()
        if (editLocation) {
            patch(route('assets.locations.update', editLocation.id), {
                onSuccess: () => {
                    setOpen(false)
                    setEditLocation(null)
                    reset()
                },
            })
        } else {
            post(route('assets.locations.store'), {
                onSuccess: () => {
                    setOpen(false)
                    reset()
                },
            })
        }
    }

    const handleEdit = (location: Location) => {
        setEditLocation(location)
        setData({
            code: location.code,
            name: location.name,
            address: location.address || '',
            city: location.city || '',
            state: location.state || '',
            country: location.country || 'Malaysia',
            contact_person: location.contact_person || '',
            contact_phone: location.contact_phone || '',
            is_active: location.is_active,
        })
        setOpen(true)
    }

    const handleDelete = (location: Location) => {
        if (confirm(t('assets.deleteLocationConfirm'))) {
            router.delete(route('assets.locations.destroy', location.id))
        }
    }

    const handleOpenChange = (open: boolean) => {
        setOpen(open)
        if (!open) {
            setEditLocation(null)
            reset()
        }
    }

    return (
        <DashboardLayout header={t('assets.locations')}>
            <Head title={t('assets.locations')} />

            <div className="flex-1 space-y-4 p-8 pt-6">
                <div className="flex items-center justify-between">
                    <div>
                        <h2 className="text-3xl font-bold tracking-tight">{t('assets.locations')}</h2>
                        <p className="text-muted-foreground">{t('assets.locationsDesc')}</p>
                    </div>
                    <Dialog open={open} onOpenChange={handleOpenChange}>
                        {can('assets.create') && (
                        <DialogTrigger asChild>
                            <Button>
                                <Plus className="mr-2 h-4 w-4" />
                                {t('assets.newLocation')}
                            </Button>
                        </DialogTrigger>
                        )}
                        <DialogContent className="max-w-lg">
                            <DialogHeader>
                                <DialogTitle>
                                    {editLocation ? t('assets.editLocation') : t('assets.newLocation')}
                                </DialogTitle>
                                <DialogDescription>
                                    {t('assets.locationFormDesc')}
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
                                    <AddressSuggestions prefix="asset-location" country={data.country} state={data.state} />
                                    <Label htmlFor="address">{t('assets.address')}</Label>
                                    <Textarea
                                        id="address"
                                        value={data.address}
                                        onChange={(e) => setData('address', e.target.value)}
                                        rows={2}
                                    />
                                </div>

                                <div className="grid gap-4 md:grid-cols-3">
                                    <div><Label htmlFor="location_country">Country</Label><Input id="location_country" list="asset-location-countries" value={data.country} onChange={e => setData('country', e.target.value)} /></div>
                                    <div><Label htmlFor="location_state">State</Label><Input id="location_state" list="asset-location-states" value={data.state} onChange={e => setData('state', e.target.value)} /></div>
                                    <div><Label htmlFor="location_city">City</Label><Input id="location_city" list="asset-location-cities" value={data.city} onChange={e => setData('city', e.target.value)} /></div>
                                </div>

                                <div className="grid gap-4 md:grid-cols-2">
                                    <div>
                                        <Label htmlFor="contact_person">{t('assets.contactPerson')}</Label>
                                        <Input
                                            id="contact_person"
                                            value={data.contact_person}
                                            onChange={(e) => setData('contact_person', e.target.value)}
                                        />
                                    </div>
                                    <div>
                                        <Label htmlFor="contact_phone">{t('assets.contactPhone')}</Label>
                                        <Input
                                            id="contact_phone"
                                            value={data.contact_phone}
                                            onChange={(e) => setData('contact_phone', e.target.value)}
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
                                        {editLocation ? t('common.save') : t('common.create')}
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
                                    <TableHead>{t('assets.address')}</TableHead>
                                    <TableHead>{t('assets.contact')}</TableHead>
                                    <TableHead className="text-center">{t('assets.assetsCount')}</TableHead>
                                    <TableHead>{t('common.status')}</TableHead>
                                    <TableHead className="w-[70px]"></TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {locations.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={7} className="text-center py-8 text-muted-foreground">
                                            <MapPin className="mx-auto h-8 w-8 mb-2 opacity-50" />
                                            {t('assets.noLocationsFound')}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    locations.map((location) => (
                                        <TableRow key={location.id}>
                                            <TableCell className="font-medium">{location.code}</TableCell>
                                            <TableCell>{location.name}</TableCell>
                                            <TableCell className="max-w-[200px] truncate">
                                                {[location.address, location.city, location.state, location.country].filter(Boolean).join(', ') || '-'}
                                            </TableCell>
                                            <TableCell>
                                                {location.contact_person && (
                                                    <div className="text-sm">
                                                        <div>{location.contact_person}</div>
                                                        {location.contact_phone && (
                                                            <div className="text-muted-foreground">{location.contact_phone}</div>
                                                        )}
                                                    </div>
                                                )}
                                                {!location.contact_person && '-'}
                                            </TableCell>
                                            <TableCell className="text-center">{location.assets_count}</TableCell>
                                            <TableCell>
                                                <Badge variant={location.is_active ? 'default' : 'secondary'}>
                                                    {location.is_active ? t('common.active') : t('common.inactive')}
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
                                                        <DropdownMenuItem onClick={() => handleEdit(location)}>
                                                            <Pencil className="mr-2 h-4 w-4" />
                                                            {t('common.edit')}
                                                        </DropdownMenuItem>
                                                        )}
                                                        {can('assets.delete') && (
                                                        <DropdownMenuItem
                                                            onClick={() => handleDelete(location)}
                                                            className="text-red-600"
                                                            disabled={location.assets_count > 0}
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
