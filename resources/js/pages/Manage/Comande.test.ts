import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import Comande from './Comande.vue';

/**
 * The kitchen screen (ADR-008, ADR-013): it reloads its queue every 15
 * seconds while the tab is visible, and moves an item through its states.
 *
 * @see docs/review/03-roadmap.md step 0.12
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
        { id: 7, name: 'Panino', quantity: 2, status: 'pending', orderNumber: 12, orderedAt: null },
        { id: 8, name: 'Patatine', quantity: 1, status: 'ready', orderNumber: 11, orderedAt: null },
    ],
};

let hidden = false;

describe('Comande', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('route', (name: string, id: number) => `${name}:${id}`);
        hidden = false;
        vi.spyOn(document, 'hidden', 'get').mockImplementation(() => hidden);
        Object.values(router).forEach((fn) => fn.mockClear());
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
            expect(router.reload).toHaveBeenCalledWith({ only: ['items'] });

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
