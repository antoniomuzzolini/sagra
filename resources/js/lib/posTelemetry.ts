import { uuid } from '@/lib/uuid';
import { onBeforeUnmount, onMounted } from 'vue';

/**
 * How the till and the kitchen screen reach the server (ADR-008, D31, step
 * 3.2). Counts the page's requests and what went wrong with them — no
 * network, slower than 10 seconds, an expired session (419), a server
 * error — and only counts: what a page does on an error stays the page's.
 *
 * The counts live in localStorage, so they survive the reload after a 419
 * and a network that comes and goes. They go to the server as soon as the
 * page mounts in a new page load, when the network is back, and every 5
 * minutes; a 419 reloads the page without ever firing `online`, so the
 * next load is what sends them.
 */

export type TelemetryPage = 'cassa' | 'comande';

/** Where the counts belong: the event, and the till or the kitchen area. */
export interface TelemetryPlace {
    eventId: number | null;
    tillId?: number | null;
    areaId?: number | null;
}

type Count = 'requests' | 'networkErrors' | 'slowRequests' | 'expiredSessions' | 'serverErrors';

interface Bucket extends Record<Count, number> {
    eventId: number;
    page: TelemetryPage;
    tillId: number | null;
    areaId: number | null;
    // When the first and the last request were counted, by this device's clock.
    firstAt: number;
    lastAt: number;
    // The page load that last counted here.
    load: string;
}

export const TELEMETRY_KEY = 'fieste.posTelemetry';
export const DEVICE_KEY = 'fieste.device';
// Same threshold as the export's «Lente» column (PosTelemetryReport::SLOW_AFTER_SECONDS).
const SLOW_AFTER_MS = 10_000;
const SEND_EVERY_MS = 5 * 60_000;

const COUNTS: Count[] = ['requests', 'networkErrors', 'slowRequests', 'expiredSessions', 'serverErrors'];

// This page load. Counts left by an earlier one are sent when the page mounts.
const LOAD = uuid();

function read(): Bucket[] {
    try {
        const stored = JSON.parse(localStorage.getItem(TELEMETRY_KEY) ?? '[]');

        return Array.isArray(stored) ? stored : [];
    } catch {
        return [];
    }
}

function write(buckets: Bucket[]): void {
    try {
        if (buckets.length) {
            localStorage.setItem(TELEMETRY_KEY, JSON.stringify(buckets));
        } else {
            localStorage.removeItem(TELEMETRY_KEY);
        }
    } catch {
        // No storage (private mode, full): the counts of this page are lost, the page works.
    }
}

const samePlace = (a: Bucket, b: Pick<Bucket, 'eventId' | 'page' | 'tillId' | 'areaId'>) =>
    a.eventId === b.eventId && a.page === b.page && a.tillId === b.tillId && a.areaId === b.areaId;

function add(page: TelemetryPage, place: TelemetryPlace, count: Count): void {
    if (place.eventId === null) return;

    const key = { eventId: place.eventId, page, tillId: place.tillId ?? null, areaId: place.areaId ?? null };
    const buckets = read();
    let bucket = buckets.find((b) => samePlace(b, key));
    if (!bucket) {
        bucket = {
            ...key,
            requests: 0,
            networkErrors: 0,
            slowRequests: 0,
            expiredSessions: 0,
            serverErrors: 0,
            firstAt: Date.now(),
            lastAt: 0,
            load: LOAD,
        };
        buckets.push(bucket);
    }
    bucket[count]++;
    bucket.lastAt = Date.now();
    bucket.load = LOAD;
    write(buckets);
}

// Counts that could not be sent go back, added to what was counted meanwhile.
function giveBack(unsent: Bucket[]): void {
    const buckets = read();
    for (const back of unsent) {
        const bucket = buckets.find((b) => samePlace(b, back));
        if (!bucket) {
            buckets.push(back);
            continue;
        }
        COUNTS.forEach((count) => (bucket[count] += back[count]));
        bucket.firstAt = Math.min(bucket.firstAt, back.firstAt);
    }
    write(buckets);
}

function device(): string {
    try {
        let id = localStorage.getItem(DEVICE_KEY);
        if (!id) {
            id = uuid().slice(0, 8);
            localStorage.setItem(DEVICE_KEY, id);
        }

        return id;
    } catch {
        return uuid().slice(0, 8);
    }
}

function xsrfToken(): string | null {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : null;
}

/**
 * Sends one bucket. 'sent', 'refused' for good (an event of another
 * association, a till deleted since: sending again changes nothing), or
 * 'failed' and to try again (no network, expired session, throttled,
 * server down).
 */
async function post(bucket: Bucket): Promise<'sent' | 'refused' | 'failed'> {
    const now = Date.now();
    const secondsAgo = (at: number) => Math.max(0, Math.round((now - at) / 1000));
    const token = xsrfToken();

    try {
        const response = await fetch(route('telemetry.pos'), {
            method: 'POST',
            credentials: 'same-origin',
            // The request outlives the page, if it's closing.
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(token ? { 'X-XSRF-TOKEN': token } : {}),
            },
            body: JSON.stringify({
                event_id: bucket.eventId,
                page: bucket.page,
                till_id: bucket.tillId,
                area_id: bucket.areaId,
                device: device(),
                requests: bucket.requests,
                network_errors: bucket.networkErrors,
                slow_requests: bucket.slowRequests,
                expired_sessions: bucket.expiredSessions,
                server_errors: bucket.serverErrors,
                first_seconds_ago: secondsAgo(bucket.firstAt),
                last_seconds_ago: Math.min(secondsAgo(bucket.lastAt), secondsAgo(bucket.firstAt)),
            }),
        });

        if (response.ok) return 'sent';
        const retry = response.status === 401 || response.status === 419 || response.status === 429 || response.status >= 500;

        return retry ? 'failed' : 'refused';
    } catch {
        return 'failed';
    }
}

let sending = false;

/**
 * Sends what was counted, one bucket per request. What fails stays, for
 * the next try; the first failure stops the round, the network is down.
 */
export async function sendPosTelemetry(): Promise<void> {
    if (sending) return;

    const buckets = read();
    if (!buckets.length) return;

    sending = true;
    write([]);
    const unsent: Bucket[] = [];
    try {
        for (const bucket of buckets) {
            if (unsent.length || (await post(bucket)) === 'failed') {
                unsent.push(bucket);
            }
        }
    } finally {
        if (unsent.length) giveBack(unsent);
        sending = false;
    }
}

type VisitEvent = CustomEvent<{ visit: { prefetch?: unknown } }>;

/**
 * Counts the requests of the page that calls it, while it is mounted, for
 * the place `where()` says.
 */
export function usePosTelemetry(page: TelemetryPage, where: () => TelemetryPlace): void {
    const slowTimers = new Map<object, number>();
    let sendTimer: number | undefined;

    const listeners: Record<string, (event: Event) => void> = {
        'inertia:start': (event) => {
            const visit = (event as VisitEvent).detail.visit;
            if (visit.prefetch) return;

            const place = where();
            add(page, place, 'requests');
            slowTimers.set(
                visit,
                window.setTimeout(() => {
                    slowTimers.delete(visit);
                    add(page, place, 'slowRequests');
                }, SLOW_AFTER_MS),
            );
        },
        'inertia:finish': (event) => {
            const visit = (event as VisitEvent).detail.visit;
            window.clearTimeout(slowTimers.get(visit));
            slowTimers.delete(visit);
        },
        // No response at all. Not a bug in a page's callback: that's no network error.
        'inertia:exception': (event) => {
            const exception = (event as CustomEvent<{ exception: { isAxiosError?: boolean } | null }>).detail.exception;
            if (exception?.isAxiosError) add(page, where(), 'networkErrors');
        },
        // A response that isn't a page: an expired session, or the server failing.
        'inertia:invalid': (event) => {
            const status = (event as CustomEvent<{ response: { status: number } }>).detail.response.status;
            if (status === 419) add(page, where(), 'expiredSessions');
            else if (status >= 500) add(page, where(), 'serverErrors');
        },
    };
    const send = () => void sendPosTelemetry();

    onMounted(() => {
        Object.entries(listeners).forEach(([type, listener]) => document.addEventListener(type, listener));
        window.addEventListener('online', send);
        sendTimer = window.setInterval(send, SEND_EVERY_MS);

        if (read().some((bucket) => bucket.load !== LOAD)) send();
    });

    onBeforeUnmount(() => {
        Object.entries(listeners).forEach(([type, listener]) => document.removeEventListener(type, listener));
        window.removeEventListener('online', send);
        window.clearInterval(sendTimer);
        slowTimers.forEach((timer) => window.clearTimeout(timer));
        slowTimers.clear();
    });
}
