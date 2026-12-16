import type { PersonRosterRow } from '@/components/PeopleRoster.vue';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import People from './People.vue';

/**
 * The area manager's roster asks the server for one person's contacts when
 * "mostra" is tapped (ADR-010): the server answers only within the roster,
 * and logs who looked.
 *
 * @see docs/review/03-roadmap.md step 7
 */

vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null } }));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({
        props: ['breadcrumbs'],
        setup:
            (_, { slots }) =>
            () =>
                slots.default?.(),
    }),
}));

const person: PersonRosterRow = {
    id: 7,
    name: 'Anna Ricci',
    phone: '+•• ••• ••••567',
    email: 'a•••@example.com',
    role: 'volunteer',
    areas: ['Cucina'],
    shiftsCount: 1,
    hasAccount: false,
    getsLinks: true,
    hasLink: true,
    linkLastUsedAt: null,
    linkRequested: false,
    contactHidden: true,
};

describe('Manage · People · mostra', () => {
    let fetch: ReturnType<typeof vi.fn>;

    beforeEach(() => {
        fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);
        vi.stubGlobal('route', (name: string, id: number) => `${name}:${id}`);
    });
    afterEach(() => vi.unstubAllGlobals());

    const tapMostra = async () => {
        const wrapper = mount(People, { props: { people: [person] } });
        await wrapper.get('button[aria-label="Mostra i contatti di Anna Ricci"]').trigger('click');
        await flushPromises();
        return wrapper;
    };

    it("asks for the person's contacts and shows them", async () => {
        fetch.mockResolvedValue({ ok: true, json: async () => ({ phone: '+39 333 1234567', email: 'anna@example.com' }) });

        const wrapper = await tapMostra();

        expect(fetch).toHaveBeenCalledWith('manage.people.contact:7', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        expect(wrapper.text()).toContain('+39 333 1234567 · anna@example.com');
    });

    it('keeps the mask when the server refuses', async () => {
        fetch.mockResolvedValue({ ok: false, status: 404, json: async () => ({}) });

        const wrapper = await tapMostra();

        expect(wrapper.text()).toContain('Non riesco a mostrare il contatto: riprova.');
        expect(wrapper.text()).toContain('+•• ••• ••••567');
    });
});
