import { describe, expect, it, vi } from 'vitest';
// The real service worker, as the browser loads it (it lives in public/, the
// web root, so its test lives here, where Vitest and ESLint look).
import source from '../../public/sw.js?raw';

/**
 * public/sw.js: how a push becomes a notification, and what a tap opens
 * (ADR-009). The worker runs against fake `self` and `clients`.
 *
 * @see docs/review/03-roadmap.md step 0.7
 * @see docs/review/03-roadmap.md step 1.6
 */

type Listener = (event: any) => void;

function loadWorker(openWindows: string[] = []) {
    const listeners: Record<string, Listener> = {};
    const shown: { title: string; options: any }[] = [];
    const focused: string[] = [];
    const opened: string[] = [];

    const self = {
        addEventListener: (type: string, listener: Listener) => {
            listeners[type] = listener;
        },
        registration: {
            showNotification: (title: string, options: any) => {
                shown.push({ title, options });
                return Promise.resolve();
            },
        },
    };
    const clients = {
        matchAll: () =>
            Promise.resolve(
                openWindows.map((url) => ({
                    url: `https://fieste.test${url}`,
                    focus: () => {
                        focused.push(url);
                        return Promise.resolve();
                    },
                })),
            ),
        openWindow: (url: string) => {
            opened.push(url);
            return Promise.resolve();
        },
    };

    new Function('self', 'clients', source)(self, clients);

    // Runs one event and waits for what it handed to waitUntil.
    const dispatch = async (type: string, event: Record<string, unknown>) => {
        let pending: Promise<unknown> = Promise.resolve();
        listeners[type]({ ...event, waitUntil: (promise: Promise<unknown>) => (pending = promise) });
        await pending;
    };

    return { dispatch, shown, focused, opened };
}

function pushEvent(payload: unknown) {
    return {
        data: {
            json: () => {
                if (typeof payload !== 'object') throw new SyntaxError('not JSON');
                return payload;
            },
            text: () => String(payload),
        },
    };
}

function clickEvent(url?: string) {
    return { notification: { close: vi.fn(), data: url === undefined ? {} : { url } } };
}

describe('push', () => {
    it('shows the title, the body and the link of the payload', async () => {
        const worker = loadWorker();

        await worker.dispatch('push', pushEvent({ title: 'Si è liberato un posto!', body: 'Cucina', data: { url: '/me' } }));

        expect(worker.shown).toHaveLength(1);
        expect(worker.shown[0].title).toBe('Si è liberato un posto!');
        expect(worker.shown[0].options).toMatchObject({ body: 'Cucina', icon: '/icon-192.png', data: { url: '/me' } });
    });

    it('falls back to a generic title and to /me', async () => {
        const worker = loadWorker();

        await worker.dispatch('push', pushEvent({}));

        expect(worker.shown[0].title).toBe('Turni');
        expect(worker.shown[0].options).toMatchObject({ body: '', data: { url: '/me' } });
    });

    it('shows a payload that is not JSON as plain text', async () => {
        const worker = loadWorker();

        await worker.dispatch('push', pushEvent('Ciao'));

        expect(worker.shown[0].options.body).toBe('Ciao');
    });
});

describe('notificationclick', () => {
    it("closes the notification and opens the notification's link", async () => {
        const worker = loadWorker();
        const event = clickEvent('/manage/shifts');

        await worker.dispatch('notificationclick', event);

        expect(event.notification.close).toHaveBeenCalled();
        expect(worker.opened).toEqual(['/manage/shifts']);
    });

    it('opens /me when the notification has no link', async () => {
        const worker = loadWorker();

        await worker.dispatch('notificationclick', clickEvent());

        expect(worker.opened).toEqual(['/me']);
    });

    it('focuses /me when it is already open', async () => {
        const worker = loadWorker(['/me']);

        await worker.dispatch('notificationclick', clickEvent('/me'));

        expect(worker.focused).toEqual(['/me']);
        expect(worker.opened).toEqual([]);
    });

    it('opens the link when only another page is open', async () => {
        const worker = loadWorker(['/manage/shifts']);

        await worker.dispatch('notificationclick', clickEvent('/me'));

        expect(worker.focused).toEqual([]);
        expect(worker.opened).toEqual(['/me']);
    });

    // Was test_bug_adr009_notification_click_focuses_me_regardless_of_url:
    // a tap on a moderation notification landed on the volunteer's page if
    // it was open, not on /manage/shifts (step 1.6).
    it("opens the notification's page even when /me is open", async () => {
        const worker = loadWorker(['/me']);

        await worker.dispatch('notificationclick', clickEvent('/manage/shifts'));

        expect(worker.focused).toEqual([]);
        expect(worker.opened).toEqual(['/manage/shifts']);
    });

    // The server sends absolute links (url('/manage/shifts')).
    it('focuses the window on the same page when the link is absolute', async () => {
        const worker = loadWorker(['/me', '/manage/shifts']);

        await worker.dispatch('notificationclick', clickEvent('https://fieste.test/manage/shifts'));

        expect(worker.focused).toEqual(['/manage/shifts']);
        expect(worker.opened).toEqual([]);
    });

    // Only the same page counts: /me is not /members.
    it('does not take a page that merely starts the same for it', async () => {
        const worker = loadWorker(['/members']);

        await worker.dispatch('notificationclick', clickEvent('/me'));

        expect(worker.focused).toEqual([]);
        expect(worker.opened).toEqual(['/me']);
    });
});
