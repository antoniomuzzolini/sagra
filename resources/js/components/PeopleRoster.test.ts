import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import PeopleRoster, { type PersonRosterRow } from './PeopleRoster.vue';

const people: PersonRosterRow[] = [
    {
        id: 1,
        name: 'Anna Ricci',
        phone: '123',
        email: null,
        role: 'volunteer',
        areas: ['Cucina'],
        shiftsCount: 2,
        hasAccount: false,
        getsLinks: true,
        hasLink: true,
        linkLastUsedAt: '2026-07-01T10:00:00Z',
        linkRequested: false,
        contactHidden: false,
    },
    {
        id: 2,
        name: 'Bruno Lazzi',
        phone: null,
        email: 'b@x.it',
        role: 'volunteer',
        areas: ['Stage'],
        shiftsCount: 0,
        hasAccount: false,
        getsLinks: true,
        hasLink: true,
        linkLastUsedAt: null,
        linkRequested: false,
        contactHidden: false,
    },
    {
        id: 3,
        name: 'Carla Neri',
        phone: null,
        email: null,
        role: 'volunteer',
        areas: [],
        shiftsCount: 0,
        hasAccount: false,
        getsLinks: true,
        hasLink: false,
        linkLastUsedAt: null,
        linkRequested: false,
        contactHidden: false,
    },
    {
        id: 4,
        name: 'Dario Re',
        phone: '999',
        email: null,
        role: 'volunteer',
        areas: ['Cucina'],
        shiftsCount: 1,
        hasAccount: false,
        getsLinks: true,
        hasLink: true,
        linkLastUsedAt: 'x',
        linkRequested: true,
        contactHidden: false,
    },
];

describe('PeopleRoster', () => {
    it('derives the access status from the link signals', () => {
        const text = mount(PeopleRoster, { props: { people } }).text();
        expect(text).toContain('Attivo'); // Anna: link used
        expect(text).toContain('Invitato'); // Bruno: link never used
        expect(text).toContain('Da invitare'); // Carla: no link
        expect(text).toContain('Da ricontattare'); // Dario: asked for a new link
    });

    /**
     * An account signs in with email and password (D26): its status comes
     * from the account, not from links.
     *
     * @see docs/review/03-roadmap.md step 1.9
     */
    it('derives an account status from the account', () => {
        const account = (id: number, name: string, hasAccount: boolean): PersonRosterRow => ({
            ...people[2],
            id,
            name,
            role: 'manager',
            hasAccount,
            getsLinks: false,
        });
        const rows = mount(PeopleRoster, { props: { people: [account(10, 'Elena Conto', true), account(11, 'Fabio Attesa', false)] } }).text();

        expect(rows).toMatch(/Elena Conto.*Attivo/s);
        expect(rows).toMatch(/Fabio Attesa.*Account da attivare/s);
        expect(rows).not.toContain('Da invitare');
    });

    it('shows role badges', () => {
        const text = mount(PeopleRoster, {
            props: { people: [...people, { ...people[2], id: 9, name: 'Gino Capo', role: 'manager', getsLinks: false }] },
        }).text();
        expect(text).toContain('Responsabile');
        expect(text).toContain('Volontario');
    });

    it('filters by the search box', async () => {
        const wrapper = mount(PeopleRoster, { props: { people } });
        await wrapper.find('input').setValue('anna');
        expect(wrapper.text()).toContain('Anna Ricci');
        expect(wrapper.text()).not.toContain('Bruno Lazzi');
    });

    it('filters by area', async () => {
        const wrapper = mount(PeopleRoster, { props: { people } });
        await wrapper.find('select').setValue('Stage');
        expect(wrapper.text()).toContain('Bruno Lazzi');
        expect(wrapper.text()).not.toContain('Anna Ricci');
    });

    it('shows an empty message when nothing matches', async () => {
        const wrapper = mount(PeopleRoster, { props: { people } });
        await wrapper.find('input').setValue('zzznobody');
        expect(wrapper.text()).toContain('Nessuna persona trovata');
    });

    it('renders the actions column only when the slot is provided', () => {
        const withActions = mount(PeopleRoster, {
            props: { people },
            slots: { actions: '<button class="act">go</button>' },
        });
        expect(withActions.text()).toContain('Azioni');
        expect(withActions.findAll('button.act')).toHaveLength(people.length);

        const withoutActions = mount(PeopleRoster, { props: { people } });
        expect(withoutActions.text()).not.toContain('Azioni');
    });

    /**
     * The area manager's roster gets masked contacts (ADR-010): "mostra"
     * asks for one person's and shows them in place.
     *
     * @see docs/review/03-roadmap.md step 7
     */
    describe('masked contacts', () => {
        const masked: PersonRosterRow = { ...people[0], phone: '+•• ••• ••••567', email: 'a•••@example.com', contactHidden: true };

        it('shows a contact after "mostra"', async () => {
            const reveal = vi.fn().mockResolvedValue({ phone: '+39 333 1234567', email: 'anna@example.com' });
            const wrapper = mount(PeopleRoster, { props: { people: [masked, people[2]], reveal } });

            expect(wrapper.text()).toContain('+•• ••• ••••567 · a•••@example.com');
            // Carla has no contact: nothing to show.
            expect(wrapper.findAll('button[aria-label^="Mostra"]')).toHaveLength(1);

            await wrapper.find('button[aria-label="Mostra i contatti di Anna Ricci"]').trigger('click');
            await flushPromises();

            expect(reveal).toHaveBeenCalledWith(1);
            expect(wrapper.text()).toContain('+39 333 1234567 · anna@example.com');
            expect(wrapper.text()).not.toContain('•••');
            expect(wrapper.find('button[aria-label^="Mostra"]').exists()).toBe(false);
        });

        it('says so when the contact cannot be shown, and lets you retry', async () => {
            const reveal = vi.fn().mockRejectedValue(new Error('HTTP 500'));
            const wrapper = mount(PeopleRoster, { props: { people: [masked], reveal } });

            await wrapper.find('button[aria-label^="Mostra"]').trigger('click');
            await flushPromises();

            expect(wrapper.text()).toContain('Non riesco a mostrare il contatto: riprova.');
            expect(wrapper.text()).toContain('+•• ••• ••••567');
            expect(wrapper.find('button[aria-label^="Mostra"]').exists()).toBe(true);
        });

        it('offers no "mostra" without a way to reveal', () => {
            const wrapper = mount(PeopleRoster, { props: { people: [masked] } });

            expect(wrapper.find('button[aria-label^="Mostra"]').exists()).toBe(false);
        });
    });

    /**
     * The manager's roster also lists the department's veterans of the
     * last three editions (D28), flagged so the manager tells them apart
     * from who already works this edition.
     *
     * @see docs/review/03-roadmap.md step 5.5
     */
    it('flags the veterans of past editions, and only them', () => {
        const wrapper = mount(PeopleRoster, { props: { people: [{ ...people[0], veteran: true }, { ...people[1], veteran: false }, people[2]] } });

        const rows = wrapper.findAll('.divide-y > div');
        expect(rows.map((row) => row.text().includes('Edizioni passate'))).toEqual([true, false, false]);
    });
});
