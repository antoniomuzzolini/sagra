import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, reactive } from 'vue';
import Shifts from './Shifts.vue';

/**
 * Gestione turni of an edition only to read (D27): the shifts and who
 * signed up, and no action. The server leaves out the people and the
 * invite link; the page shows none of what needs them.
 *
 * @see docs/review/03-roadmap.md step 9.4
 */

const page = vi.hoisted(() => ({
    props: { eventContext: { current: { id: 1, name: 'Sagra 2026', readOnly: true }, options: [] }, flash: { magicLink: null } },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    router: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
    usePage: () => page,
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

const signup = (id: number, personName: string, status: 'available' | 'assigned') => ({
    id,
    personId: id,
    personName,
    personPhone: null,
    personEmail: null,
    status,
    substitutionRequested: false,
    overlapsWith: null,
});

const props = {
    areas: [{ id: 3, name: 'Cucina', subAreas: [] }],
    shifts: [
        {
            id: 7,
            areaId: 3,
            area: 'Cucina',
            subAreaId: null,
            subArea: null,
            starts_at: '2026-07-04T18:00:00+02:00',
            ends_at: '2026-07-04T22:00:00+02:00',
            needed_people: 2,
            assigned_count: 1,
            notes: null,
            signups: [signup(11, 'Anna', 'assigned'), signup(12, 'Bruno', 'available')],
        },
    ],
};

const ACTIONS = ['Clona turno', 'Modifica turno', 'Elimina turno', 'Elimina giornata'];
const BUTTONS = ['Turno', 'Volontario', 'Invita volontari', 'Replica', 'Conferma', 'Rifiuta', 'Rimuovi', 'Metti una persona'];

function buttons(wrapper: ReturnType<typeof mount>): string[] {
    return wrapper.findAll('button').map((button) => button.text().trim());
}

describe('Gestione turni', () => {
    beforeEach(() => vi.stubGlobal('route', (name: string) => name));
    afterEach(() => {
        page.props.eventContext.current.readOnly = true;
        vi.unstubAllGlobals();
    });

    it('shows a closed edition with who signed up and no action', () => {
        const wrapper = mount(Shifts, { props });

        expect(wrapper.text()).toContain('puoi consultarla, ma non modificarla');
        expect(wrapper.text()).toContain('Anna');
        expect(wrapper.text()).toContain('confermato');
        expect(wrapper.text()).toContain('Bruno');
        expect(wrapper.text()).toContain('disponibile');
        for (const label of ACTIONS) {
            expect(wrapper.find(`[aria-label="${label}"]`).exists()).toBe(false);
        }
        expect(buttons(wrapper).filter((text) => BUTTONS.includes(text))).toEqual([]);
    });

    it('keeps every action in an edition one works in', () => {
        page.props.eventContext.current.readOnly = false;
        const wrapper = mount(Shifts, { props: { ...props, people: [{ id: 20, name: 'Carla' }], inviteUrl: 'https://fieste.test/join/x' } });

        expect(wrapper.text()).not.toContain('puoi consultarla');
        for (const label of ACTIONS) {
            expect(wrapper.find(`[aria-label="${label}"]`).exists()).toBe(true);
        }
        expect(buttons(wrapper)).toEqual(
            expect.arrayContaining(['Turno', 'Volontario', 'Invita volontari', 'Replica', 'Conferma', 'Rifiuta', 'Rimuovi']),
        );
    });
});
