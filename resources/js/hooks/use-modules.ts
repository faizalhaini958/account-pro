import { usePage } from '@inertiajs/react';

/** Site-wide module switches set in Admin > Modules (shared by HandleInertiaRequests). */
export type ModuleKey = 'credit_notes' | 'bills' | 'payments' | 'assets' | 'einvoice' | 'demand_letters' | 'online_payments' | 'whatsapp_reminders';

export function useModules() {
    const modules = (usePage().props as { modules?: Partial<Record<ModuleKey, boolean>> }).modules ?? {};

    // A module the server did not mention counts as on, matching the backend default.
    const moduleEnabled = (key: ModuleKey) => modules[key] !== false;

    return { moduleEnabled };
}
