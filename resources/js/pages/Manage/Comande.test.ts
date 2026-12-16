import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick } from 'vue';
import Comande from './Comande.vue';

/**
 * The kitchen screen (ADR-008, ADR-013): it reloads its queue every 15
 * seconds while the tab is visible, says when it last did, and moves an
 * item through its states.
 *
 * @see docs/review/03-roadmap.md step 0.12
 * @see docs/review/03-roadmap.md step 3.2
 */

const router = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), reload: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null }, router }));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({
        props: ['breadcrumbs'],
        setup:
            (_, { slots }) =>
            () =>
                slots.default?.(),
    }),
}));

const props = {
    event: { id: 1, name: 'Sagra 2027' },
    areas: [{ id: 10, name: 'Cucina', subAreas: [] }],
    areaId: 10,
    subAreaId: null,
    items: [
        { id: 7, name: 'Panino', quantity: 2, status: 'pending' as const, orderNumber: 12, orderedAt: null },
        { id: 8, name: 'Patatine', quantity: 1, status: 'ready' as const, orderNumber: 11, orderedAt: null },
    ],
};

let hidden = false;

// Each test's screen goes away with it: its timers and listeners too.
enableAutoUnmount(afterEach);

describe('Comande', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('route', (name: string, id: number) => `${name}:${id}`);
        hidden = false;
        vi.spyOn(document, 'hidden', 'get').mockImplementation(() => hidden);
        Object.values(router).forEach((fn) => fn.mockClear());
        localStorage.clear();
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    describe('polling', () => {
        it('reloads the queue every 15 seconds', () => {
            mount(Comande, { props });

            vi.advanceTimersByTime(14_999);
            expect(router.reload).not.toHaveBeenCalled();

            vi.advanceTimersByTime(1);
            expect(router.reload).toHaveBeenCalledTimes(1);
            expect(router.reload).toHaveBeenCalledWith({ only: ['items'], onSuccess: expect.any(Function) });

            vi.advanceTimersByTime(15_000);
            expect(router.reload).toHaveBeenCalledTimes(2);
        });

        it('skips the reload while the tab is hidden, and resumes', () => {
            mount(Comande, { props });

            hidden = true;
            vi.advanceTimersByTime(45_000);
            expect(router.reload).not.toHaveBeenCalled();

            hidden = false;
            vi.advanceTimersByTime(15_000);
            expect(router.reload).toHaveBeenCalledTimes(1);
        });

        it('stops when the page goes away', () => {
            const wrapper = mount(Comande, { props });

            wrapper.unmount();
            vi.advanceTimersByTime(60_000);

            expect(router.reload).not.toHaveBeenCalled();
        });
    });

    // ADR-008: the kitchen sees when the screen has stopped updating (step 3.2).
    describe('last update', () => {
        // The reload that last went out, answered by the server.
        const answer = async () => {
            router.reload.mock.calls.at(-1)![0].onSuccess();
            await nextTick();
        };
        const alert = (wrapper: ReturnType<typeof mount>) => wrapper.find('[role="alert"]');

        beforeEach(() => vi.setSystemTime(new Date(2027, 5, 12, 21, 4, 15)));

        it('says when the queue last came from the server', async () => {
            const wrapper = mount(Comande, { props });
            expect(wrapper.text()).toContain("La pagina si aggiorna da sola ogni 15 secondi: l'ultima volta alle 21:04:15.");

            vi.advanceTimersByTime(15_000);
            await answer();

            expect(wrapper.text()).toContain("l'ultima volta alle 21:04:30.");
        });

        it('warns after 45 seconds without an update, and clears when one comes', async () => {
            const wrapper = mount(Comande, { props });

            vi.advanceTimersByTime(40_000);
            await nextTick();
            expect(alert(wrapper).exists()).toBe(false);

            vi.advanceTimersByTime(5_000);
            await nextTick();
            expect(alert(wrapper).text()).toContain('Lo schermo non si aggiorna da meno di un minuto (ultimo aggiornamento alle 21:04:15).');
            expect(alert(wrapper).text()).toContain('Controlla la connessione del tablet');

            vi.advanceTimersByTime(15_000);
            await nextTick();
            expect(alert(wrapper).text()).toContain('Lo schermo non si aggiorna da 1 minuto (');

            vi.advanceTimersByTime(60_000);
            await nextTick();
            expect(alert(wrapper).text()).toContain('Lo schermo non si aggiorna da 2 minuti (');

            await answer();
            expect(alert(wrapper).exists()).toBe(false);
            expect(wrapper.text()).toContain("l'ultima volta alle 21:06:15.");
        });

        it('updates at once when the tablet wakes up', () => {
            mount(Comande, { props });
            hidden = true;
            vi.advanceTimersByTime(60_000);
            expect(router.reload).not.toHaveBeenCalled();

            hidden = false;
            document.dispatchEvent(new Event('visibilitychange'));

            expect(router.reload).toHaveBeenCalledTimes(1);
        });

        it('says nothing without an event', async () => {
            const wrapper = mount(Comande, { props: { ...props, event: null, areas: [], areaId: null, items: [] } });
            vi.advanceTimersByTime(60_000);
            await nextTick();

            expect(wrapper.text()).not.toContain("l'ultima volta");
            expect(alert(wrapper).exists()).toBe(false);
        });
    });

    // D31: how the screen reaches the server is counted for its area (step 3.2).
    it('counts its requests for the area it shows', () => {
        mount(Comande, { props });

        const visit = {};
        document.dispatchEvent(new CustomEvent('inertia:start', { detail: { visit } }));
        document.dispatchEvent(new CustomEvent('inertia:invalid', { detail: { response: { status: 419 } } }));
        document.dispatchEvent(new CustomEvent('inertia:finish', { detail: { visit } }));

        expect(JSON.parse(localStorage.getItem('fieste.posTelemetry')!)).toMatchObject([
            { eventId: 1, page: 'comande', areaId: 10, tillId: null, requests: 1, expiredSessions: 1 },
        ]);
    });

    describe('setStatus', () => {
        const button = (wrapper: ReturnType<typeof mount>, label: string) =>
            wrapper.findAll('button').find((b) => b.text() === label || b.attributes('aria-label') === label)!;

        it.each([
            ['Pronto', 7, 'ready'],
            ['Consegnato', 8, 'served'],
            ['Rimetti in coda', 8, 'pending'],
        ])('%s puts item %i in %s', async (label, id, status) => {
            const wrapper = mount(Comande, { props });

            await button(wrapper, label).trigger('click');
            await flushPromises();

            expect(router.put).toHaveBeenCalledTimes(1);
            expect(router.put).toHaveBeenCalledWith(`kitchen.update:${id}`, { status }, { preserveScroll: true, preserveState: false });
        });

        it('lists the queue and what is ready apart', () => {
            const text = mount(Comande, { props }).text();

            expect(text).toContain('Da preparare (1)');
            expect(text).toContain('Pronto da consegnare (1)');
        });
    });

    // D32: what Fieste shows and prints is never a fiscal document (step 4.4).
    it('says the screen is not a fiscal document', () => {
        expect(mount(Comande, { props }).text()).toContain('Documento non fiscale.');
    });
});
