import { Link } from '@inertiajs/react'
import { Eye, Pencil, Trash2 } from 'lucide-react'
import { Button } from '@/Components/ui/button'

type ActionKind = 'view' | 'edit' | 'delete'

const icons = { view: Eye, edit: Pencil, delete: Trash2 }

type Props = {
    kind: ActionKind
    label: string
    href?: string
    onClick?: () => void
}

export function TableRowAction({ kind, label, href, onClick }: Props) {
    const Icon = icons[kind]
    const className = `h-8 w-8 ${kind === 'delete' ? 'text-destructive hover:text-destructive' : ''}`
    return href ? (
        <Button asChild type="button" variant="ghost" size="icon" className={className} title={label}>
            <Link href={href} aria-label={label}><Icon className="h-4 w-4" /></Link>
        </Button>
    ) : (
        <Button type="button" variant="ghost" size="icon" className={className} aria-label={label} title={label} onClick={onClick}>
            <Icon className="h-4 w-4" />
        </Button>
    )
}
