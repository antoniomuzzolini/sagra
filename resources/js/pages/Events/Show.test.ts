import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, reactive } from 'vue';
import Show from './Show.vue';

/**
 * Deleting an edition (D33): the confirmation says what goes with it, and
 * that an event with orders or supplies stays.
 *
 * @see docs/review/03-roadmap.md step 1.3
 */

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn(), visit: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    router,
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post: vi.fn(), put: vi.fn(), reset: vi.fn(), clearErrors: vi.fn() }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({
        props: ['breadcrumbs'],
        setup:
            (_, { slots }) =>
            () =>
                slots.default?.(),
    }),
}));

const event = (deletes: { shifts: number; signups: number; managers: number }, areas = 3) => ({
    id: 7,
    name: 'Sagra 2027',
    phases: [],
    areas: Array.from({ length: areas }, (_, i) => ({ id: i + 1, name: `Area ${i + 1}` })),
    enabledModules: ['shifts'],
    deletes,
});

describe('Events/Show · delete', () => {
    let confirm: ReturnType<typeof vi.fn>;

    beforeEach(() => {
        confirm = vi.fn(() => true);
        vi.stubGlobal('confirm', confirm);
        vi.stubGlobal('route', (name: string, id: number) => `${name}:${id}`);
        router.delete.mockClear();
    });
    afterEach(() => vi.unstubAllGlobals());

    const remove = (deletes = { shifts: 42, signups: 118, managers: 4 }, areas = 3) =>
        mount(Show, { props: { event: event(deletes, areas), availableModules: [] } })
            .get('[aria-label="Elimina evento"]')
            .trigger('click');

    it('says what goes with the event, and that orders or supplies keep it', async () => {
        await remove();

        const message = confirm.mock.calls[0][0] as string;
        expect(message).toContain('«Sagra 2027»');
        expect(message).toContain('3 aree, 42 turni, 118 iscrizioni (disponibilità e assegnazioni) e 4 responsabili');
        expect(message).toContain('listino');
        expect(message).toContain('Non si può annullare');
        expect(message).toContain('ordini o forniture');
        expect(router.delete).toHaveBeenCalledWith('events.destroy:7');
    });

    it('counts one of each in the singular', async () => {
        await remove({ shifts: 1, signups: 1, managers: 1 }, 1);

        expect(confirm.mock.calls[0][0]).toContain('1 area, 1 turno, 1 iscrizione (disponibilità e assegnazioni) e 1 responsabile');
    });

    it('sends nothing when the confirmation is declined', async () => {
        confirm.mockReturnValue(false);

        await remove();

        expect(router.delete).not.toHaveBeenCalled();
    });
});
