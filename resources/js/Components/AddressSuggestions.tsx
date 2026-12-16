import { COUNTRIES, MALAYSIA_CITIES_BY_STATE, MALAYSIA_STATES } from "@/lib/address-options"

interface Props {
    prefix: string
    country: string | null | undefined
    state: string | null | undefined
}

export function AddressSuggestions({ prefix, country, state }: Props) {
    return <>
        <datalist id={`${prefix}-countries`}>
            {COUNTRIES.map(value => <option key={value} value={value} />)}
        </datalist>
        <datalist id={`${prefix}-states`}>
            {country === 'Malaysia' && MALAYSIA_STATES.map(value => <option key={value} value={value} />)}
        </datalist>
        <datalist id={`${prefix}-cities`}>
            {country === 'Malaysia' && state && (MALAYSIA_CITIES_BY_STATE[state] || []).map(value => <option key={value} value={value} />)}
        </datalist>
    </>
}
