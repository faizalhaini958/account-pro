import { format } from 'date-fns';

/**
 * Local calendar date as YYYY-MM-DD (never UTC).
 *
 * Do not send JS Date objects or toISOString() to the server: they are UTC, so in
 * Malaysia (UTC+8) anything entered before 08:00 lands on the previous day.
 */
export const toYmd = (d: Date | string | null | undefined): string | null =>
    d ? (typeof d === 'string' ? d.slice(0, 10) : format(d, 'yyyy-MM-dd')) : null;

/** Today's local date as YYYY-MM-DD. */
export const todayYmd = (): string => format(new Date(), 'yyyy-MM-dd');

/** Parse a server date ('2026-12-11' or an ISO timestamp) as a local calendar date. */
export const parseYmd = (value: string | null | undefined): Date | undefined => {
    if (!value) return undefined;
    const [y, m, d] = value.slice(0, 10).split('-').map(Number);
    return new Date(y, m - 1, d);
};
