import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, reactive } from 'vue';
import Shifts from './Shifts.vue';

/**
 * Gestione turni of an edition only to read (D27): the shifts and who
 * signed up, and no action. The server leaves out the people and the
 * invite link; the page shows none of what needs them.
 *
 * With an edition one works in, the list "da avvisare" comes first.
 *
 * @see docs/review/03-roadmap.md steps 9.4 and 12
 */

const page = vi.hoisted(() => ({
    props: {
        eventContext: { current: { id: 1, name: 'Sagra 2026', readOnly: true }, options: [] },
        flash: { magicLink: null as Record<string, unknown> | null },
    },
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
        page.props.flash.magicLink = null;
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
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

    it('lists whom to tell by hand above the shifts (step 12)', () => {
        page.props.eventContext.current.readOnly = false;
        const notices = [
            {
                id: 5,
                kind: 'reminder' as const,
                area: 'Bar',
                personName: 'Anna',
                personPhone: '333 1234567',
                message: 'Ti ricordiamo il tuo turno.',
            },
        ];
        const wrapper = mount(Shifts, { props: { ...props, people: [], inviteUrl: 'https://fieste.test/join/x', notices } });

        const text = wrapper.text();
        expect(text).toContain('Da avvisare (1)');
        expect(text.indexOf('Da avvisare')).toBeLessThan(text.indexOf('Cucina'));
        expect(wrapper.find('a[href^="https://wa.me/393331234567"]').exists()).toBe(true);
    });

    it('sends a magic link on WhatsApp to the Italian number (step 12)', async () => {
        page.props.eventContext.current.readOnly = false;
        page.props.flash.magicLink = { personId: 12, personName: 'Bruno', personPhone: '333 7654321', url: 'https://fieste.test/l/abc' };

        mount(Shifts, { props: { ...props, people: [], inviteUrl: 'https://fieste.test/join/x' }, attachTo: document.body });
        await nextTick();

        const whatsapp = Array.from(document.body.querySelectorAll('a')).find((link) => link.textContent?.includes('Invia su WhatsApp'));
        expect(whatsapp?.getAttribute('href')).toBe(
            `https://wa.me/393337654321?text=${encodeURIComponent('Ciao Bruno! Ecco il tuo link personale per i turni: https://fieste.test/l/abc')}`,
        );
    });
});
