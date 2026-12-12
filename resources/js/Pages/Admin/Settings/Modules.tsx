import AdminLayout from '@/Layouts/AdminLayout';
import { Head, useForm } from '@inertiajs/react';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Label } from '@/Components/ui/label';
import { Switch } from '@/Components/ui/switch';
import { Badge } from '@/Components/ui/badge';
import { Alert, AlertDescription } from '@/Components/ui/alert';
import { Info, Loader2, ToggleRight } from 'lucide-react';

interface ModuleRow {
    key: string;
    label: string;
    description: string;
    enabled: boolean;
}

interface ModulesPageProps {
    modules: ModuleRow[];
}

export default function ModulesSettingsPage({ modules }: ModulesPageProps) {
    const { data, setData, post, processing, isDirty, setDefaults } = useForm({
        modules: Object.fromEntries(modules.map((m) => [m.key, m.enabled])) as Record<string, boolean>,
    });

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        post(route('admin.settings.modules.update'), {
            preserveScroll: true,
            onSuccess: () => setDefaults(),
        });
    };

    return (
        <AdminLayout header="Modules">
            <Head title="Modules" />

            <div className="space-y-6">
                <div>
                    <h2 className="text-3xl font-bold tracking-tight">Modules</h2>
                    <p className="text-muted-foreground">
                        Turn app features on or off for every company on this site
                    </p>
                </div>

                <form onSubmit={handleSubmit}>
                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2">
                                <ToggleRight className="h-5 w-5" />
                                Core modules
                            </CardTitle>
                            <CardDescription>
                                A module that is off disappears from the menu and its pages cannot be opened.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-6">
                            <div className="divide-y rounded-md border">
                                {modules.map((module) => {
                                    const on = data.modules[module.key];

                                    return (
                                        <div key={module.key} className="flex items-center justify-between gap-4 p-4">
                                            <div className="space-y-1">
                                                <div className="flex items-center gap-2">
                                                    <Label htmlFor={`module-${module.key}`} className="text-base">
                                                        {module.label}
                                                    </Label>
                                                    <Badge variant={on ? 'default' : 'secondary'}>
                                                        {on ? 'On' : 'Off'}
                                                    </Badge>
                                                </div>
                                                <p className="text-sm text-muted-foreground">{module.description}</p>
                                            </div>
                                            <Switch
                                                id={`module-${module.key}`}
                                                checked={on}
                                                onCheckedChange={(checked) =>
                                                    setData('modules', { ...data.modules, [module.key]: checked })
                                                }
                                            />
                                        </div>
                                    );
                                })}
                            </div>

                            <div className="flex justify-end">
                                <Button type="submit" disabled={processing || !isDirty}>
                                    {processing ? (
                                        <>
                                            <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                            Saving...
                                        </>
                                    ) : (
                                        'Save Changes'
                                    )}
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                </form>

                <Alert>
                    <Info className="h-4 w-4" />
                    <AlertDescription>
                        Turning a module off does not delete anything. Existing records stay in the books and still
                        count in reports, and they come back as they were when the module is turned on again.
                    </AlertDescription>
                </Alert>
            </div>
        </AdminLayout>
    );
}
