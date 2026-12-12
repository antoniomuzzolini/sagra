import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import * as telemetry from './posTelemetry';
import { DEVICE_KEY, TELEMETRY_KEY, type TelemetryPlace } from './posTelemetry';

/**
 * How the till and the kitchen screen reach the server (ADR-008, D31):
 * the page counts its requests and what went wrong with them, keeps the
 * counts across a reload, and sends them when it can.
 *
 * @see docs/review/03-roadmap.md step 3.2
 */

type Module = typeof telemetry;

// A page that counts, as the till does.
const page = (module: Module, place: TelemetryPlace = { eventId: 1, tillId: 3 }) =>
    mount(
        defineComponent({
            setup() {
                module.usePosTelemetry('cassa', () => place);

                return () => null;
            },
        }),
    );

// What Inertia's router tells the document about a request.
const inertia = (type: string, detail: Record<string, unknown>) => document.dispatchEvent(new CustomEvent(`inertia:${type}`, { detail }));
const start = (visit: object = {}) => inertia('start', { visit });
const finish = (visit: object) => inertia('finish', { visit });
// A whole request that ends in `outcome`: Inertia finishes every request it doesn't cancel.
const request = (outcome?: [string, Record<string, unknown>]) => {
    const visit = {};
    start(visit);
    if (outcome) inertia(...outcome);
    finish(visit);
};
const offline: [string, Record<string, unknown>] = ['exception', { exception: { isAxiosError: true } }];
const status = (code: number): [string, Record<string, unknown>] => ['invalid', { response: { status: code } }];

const stored = () => JSON.parse(localStorage.getItem(TELEMETRY_KEY) ?? 'null');
const sent = (fetch: ReturnType<typeof vi.fn>) => fetch.mock.calls.map(([, init]) => JSON.parse(init.body));

let fetch: ReturnType<typeof vi.fn>;
const answer = (status: number) => fetch.mockResolvedValue({ ok: status >= 200 && status < 300, status });

// A new page load: the module again, as after the reload that follows a 419.
async function reload(): Promise<Module> {
    vi.resetModules();

    return await import('./posTelemetry');
}

enableAutoUnmount(afterEach);

describe('posTelemetry', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date(2027, 5, 12, 21, 0, 0));
        localStorage.clear();
        document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT';
        fetch = vi.fn();
        answer(204);
        vi.stubGlobal('fetch', fetch);
        vi.stubGlobal('route', (name: string) => `/${name}`);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('sends the counts after a 419 and the next page load, then clears them', async () => {
        const before = page(telemetry);
        start();
        inertia('invalid', { response: { status: 419 } });
        await flushPromises();

        // The 419 reloads the page: no `online`, nothing sent yet.
        expect(fetch).not.toHaveBeenCalled();
        expect(stored()).toMatchObject([{ eventId: 1, tillId: 3, requests: 1, expiredSessions: 1 }]);
        before.unmount();

        page(await reload());
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(1);
        expect(fetch.mock.calls[0][0]).toBe('/telemetry.pos');
        expect(sent(fetch)[0]).toMatchObject({
            event_id: 1,
            page: 'cassa',
            till_id: 3,
            area_id: null,
            requests: 1,
            network_errors: 0,
            slow_requests: 0,
            expired_sessions: 1,
            server_errors: 0,
        });
        expect(stored()).toBeNull();
    });

    // The kitchen remounts its page at every status change: no request each time.
    it('does not send at a mount of the same page load', async () => {
        const first = page(telemetry);
        request();
        first.unmount();

        page(telemetry);
        await flushPromises();

        expect(fetch).not.toHaveBeenCalled();
        expect(stored()).toMatchObject([{ requests: 1 }]);
    });

    it('counts a network error, a slow request and a server error', async () => {
        page(telemetry);

        request(offline);
        // A bug in a page's callback ends up here too: no network error.
        request(['exception', { exception: new Error('bug') }]);

        const slow = {};
        start(slow);
        vi.advanceTimersByTime(10_000);
        finish(slow);

        const quick = {};
        start(quick);
        vi.advanceTimersByTime(9_999);
        finish(quick);
        vi.advanceTimersByTime(10_000);

        request(status(500));
        request(status(403));

        expect(stored()).toMatchObject([{ requests: 6, networkErrors: 1, slowRequests: 1, expiredSessions: 0, serverErrors: 1 }]);
    });

    it('does not count a prefetch', () => {
        page(telemetry);

        start({ prefetch: true });

        expect(stored()).toBeNull();
    });

    it('counts nothing without an event', () => {
        page(telemetry, { eventId: null });

        start();

        expect(stored()).toBeNull();
    });

    it('stops counting when the page goes away, a pending request too', () => {
        const wrapper = page(telemetry);
        start();
        wrapper.unmount();

        vi.advanceTimersByTime(10_000);
        start();
        inertia('invalid', { response: { status: 419 } });

        expect(stored()).toMatchObject([{ requests: 1, slowRequests: 0, expiredSessions: 0 }]);
    });

    it('keeps a bucket per till', () => {
        const place: TelemetryPlace = { eventId: 1, tillId: 3 };
        page(telemetry, place);

        start();
        place.tillId = 4;
        start();
        start();

        expect(stored()).toMatchObject([
            { tillId: 3, requests: 1 },
            { tillId: 4, requests: 2 },
        ]);
    });

    it('sends when the network is back', async () => {
        page(telemetry);
        start();
        inertia('exception', { exception: { isAxiosError: true } });

        window.dispatchEvent(new Event('online'));
        await flushPromises();

        expect(sent(fetch)).toMatchObject([{ requests: 1, network_errors: 1 }]);
        expect(stored()).toBeNull();
    });

    it('sends every 5 minutes while the page is open', async () => {
        const wrapper = page(telemetry);
        start();

        vi.advanceTimersByTime(5 * 60_000 - 1);
        await flushPromises();
        expect(fetch).not.toHaveBeenCalled();

        const counted = localStorage.getItem(TELEMETRY_KEY)!;
        vi.advanceTimersByTime(1);
        await flushPromises();
        expect(sent(fetch)).toMatchObject([{ requests: 1 }]);

        // Gone: what another tab counts is not its to send.
        wrapper.unmount();
        localStorage.setItem(TELEMETRY_KEY, counted);
        vi.advanceTimersByTime(5 * 60_000);
        await flushPromises();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('says how long ago, not when: the tablet clock may be wrong', async () => {
        page(telemetry);
        request();
        vi.advanceTimersByTime(60_000);
        request();
        vi.advanceTimersByTime(120_000);

        window.dispatchEvent(new Event('online'));
        await flushPromises();

        expect(sent(fetch)).toMatchObject([{ requests: 2, first_seconds_ago: 180, last_seconds_ago: 120 }]);
    });

    it('sends the session token of the cookie and the same device id each time', async () => {
        document.cookie = 'XSRF-TOKEN=abc%3D';
        page(telemetry);

        start();
        window.dispatchEvent(new Event('online'));
        await flushPromises();
        start();
        window.dispatchEvent(new Event('online'));
        await flushPromises();

        const [first, second] = fetch.mock.calls.map(([, init]) => init);
        expect(first).toMatchObject({ method: 'POST', credentials: 'same-origin', keepalive: true });
        expect(first.headers).toMatchObject({ 'X-XSRF-TOKEN': 'abc=', Accept: 'application/json', 'Content-Type': 'application/json' });
        expect(JSON.parse(first.body).device).toMatch(/^[0-9a-f]{8}$/);
        expect(JSON.parse(second.body).device).toBe(JSON.parse(first.body).device);
        expect(localStorage.getItem(DEVICE_KEY)).toBe(JSON.parse(first.body).device);
    });

    it.each([
        ['no network', () => fetch.mockRejectedValue(new TypeError('Failed to fetch'))],
        ['an expired session', () => answer(419)],
        ['the throttle', () => answer(429)],
        ['the server down', () => answer(502)],
        ['a logged out tablet', () => answer(401)],
    ])('keeps the counts after %s, with what was counted meanwhile', async (_, failure) => {
        failure();
        page(telemetry);
        request();
        request();

        window.dispatchEvent(new Event('online'));
        vi.advanceTimersByTime(60_000);
        request();
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(1);
        expect(stored()).toMatchObject([{ requests: 3 }]);

        answer(204);
        window.dispatchEvent(new Event('online'));
        await flushPromises();
        // Counted from the first request on.
        expect(sent(fetch)[1]).toMatchObject({ requests: 3, first_seconds_ago: 60, last_seconds_ago: 0 });
        expect(stored()).toBeNull();
    });

    it('drops the counts the server refuses for good', async () => {
        answer(422);
        page(telemetry);
        start();

        window.dispatchEvent(new Event('online'));
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(1);
        expect(stored()).toBeNull();
    });

    it('sends one bucket per request, and stops at the first failure', async () => {
        const place: TelemetryPlace = { eventId: 1, tillId: 3 };
        page(telemetry, place);
        start();
        place.tillId = 4;
        start();

        fetch.mockRejectedValue(new TypeError('Failed to fetch'));
        window.dispatchEvent(new Event('online'));
        await flushPromises();
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(stored()).toMatchObject([{ tillId: 3 }, { tillId: 4 }]);

        answer(204);
        window.dispatchEvent(new Event('online'));
        await flushPromises();
        expect(sent(fetch).slice(1)).toMatchObject([{ till_id: 3 }, { till_id: 4 }]);
        expect(stored()).toBeNull();
    });

    it('sends one round at a time', async () => {
        let resolve: (value: unknown) => void = () => {};
        fetch.mockReturnValue(new Promise((r) => (resolve = r)));
        page(telemetry);
        request();

        window.dispatchEvent(new Event('online'));
        // Counted while the first round is on its way: waits for the next one.
        request();
        window.dispatchEvent(new Event('online'));
        resolve({ ok: true, status: 204 });
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(1);
        expect(stored()).toMatchObject([{ requests: 1 }]);
    });

    it('does not send a time in the future when the tablet clock goes back', async () => {
        page(telemetry);
        request();
        vi.setSystemTime(new Date(2027, 5, 12, 20, 0, 0));

        window.dispatchEvent(new Event('online'));
        await flushPromises();

        // The server refuses a negative number of seconds.
        expect(sent(fetch)).toMatchObject([{ requests: 1, first_seconds_ago: 0, last_seconds_ago: 0 }]);
    });

    it('does not lose the counts when the tablet clock goes back between two requests', async () => {
        page(telemetry);
        request();
        // Set back an hour (21:00 → 20:00), then two hours go by.
        vi.setSystemTime(new Date(2027, 5, 12, 20, 0, 0));
        request();
        vi.setSystemTime(new Date(2027, 5, 12, 22, 0, 0));

        window.dispatchEvent(new Event('online'));
        await flushPromises();

        // The server refuses a stretch that ends before it starts.
        expect(sent(fetch)).toMatchObject([{ requests: 2, first_seconds_ago: 3600, last_seconds_ago: 3600 }]);
    });

    it('waits for the next round with old counts it could not send, not for each mount', async () => {
        const before = page(telemetry);
        request();
        before.unmount();

        // The next page load finds no network.
        const module = await reload();
        fetch.mockRejectedValue(new TypeError('Failed to fetch'));
        const after = page(module);
        await flushPromises();
        expect(fetch).toHaveBeenCalledTimes(1);

        // Counted again in this load: the kitchen remounts at each status change.
        request();
        after.unmount();
        page(module);
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(1);
        expect(stored()).toMatchObject([{ requests: 2 }]);
    });

    it('works without storage: counts nothing, breaks nothing', () => {
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('QuotaExceededError');
        });
        page(telemetry);

        expect(() => start()).not.toThrow();
        expect(stored()).toBeNull();
    });
});
