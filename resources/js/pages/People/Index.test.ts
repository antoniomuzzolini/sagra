import type { PersonRosterRow } from '@/components/PeopleRoster.vue';
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, reactive } from 'vue';
import Index from './Index.vue';

/**
 * Deleting a person erases them (D34): the confirmation says what goes,
 * what stays, and that it can't be undone.
 *
 * @see docs/review/03-roadmap.md step 1.4
 */

const destroy = vi.hoisted(() => vi.fn());
const flash = vi.hoisted(() => ({ value: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    usePage: () => ({ props: { flash: flash.value, errors: {} } }),
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post: vi.fn(), put: vi.fn(), delete: destroy, reset: vi.fn(), clearErrors: vi.fn() }),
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

const person: PersonRosterRow = {
    id: 5,
    name: 'Mario Rossi',
    phone: '+39 333 1112222',
    email: null,
    role: 'volunteer',
    areas: [],
    shiftsCount: 2,
    hasAccount: false,
    getsLinks: true,
    hasLink: true,
    linkLastUsedAt: null,
    linkRequested: false,
    contactHidden: false,
};

describe('People · delete', () => {
    let confirm: ReturnType<typeof vi.fn>;

    beforeEach(() => {
        confirm = vi.fn(() => true);
        vi.stubGlobal('confirm', confirm);
        vi.stubGlobal('route', (name: string, id?: number) => `${name}:${id}`);
        destroy.mockClear();
    });
    afterEach(() => vi.unstubAllGlobals());

    const remove = () =>
        mount(Index, { props: { people: [person], inviteUrl: 'https://example.test/join/x' } })
            .get('[aria-label="Elimina"]')
            .trigger('click');

    it('says the data goes, the future shifts are left, the past stays, for good', async () => {
        await remove();

        const message = confirm.mock.calls[0][0] as string;
        expect(message).toContain('Eliminare Mario Rossi?');
        expect(message).toContain('Nome, contatti e accessi vengono cancellati');
        expect(message).toContain('lascia i turni futuri');
        expect(message).toContain('I turni passati restano, senza il suo nome');
        expect(message).toContain('Non si può annullare');
        expect(destroy).toHaveBeenCalledWith('people.destroy:5', { preserveScroll: true });
    });

    it('sends nothing when the confirmation is declined', async () => {
        confirm.mockReturnValue(false);

        await remove();

        expect(destroy).not.toHaveBeenCalled();
    });
});

/**
 * An account signs in with email and password (D26): no link button, only
 * the account invite.
 *
 * @see docs/review/03-roadmap.md step 1.9
 */
describe('People · links', () => {
    beforeEach(() => vi.stubGlobal('route', (name: string, id?: number) => `${name}:${id}`));
    afterEach(() => vi.unstubAllGlobals());

    const buttons = (row: typeof person) =>
        mount(Index, { props: { people: [row], inviteUrl: 'https://example.test/join/x' } })
            .findAll('button')
            .map((button) => button.text());

    it('offers a link to a plain volunteer', () => {
        expect(buttons(person)).toContain('Nuovo link');
    });

    it('offers no link to an account', () => {
        const labels = buttons({ ...person, role: 'manager', getsLinks: false });

        expect(labels.some((label) => label.includes('link'))).toBe(false);
        expect(labels).toContain('Invita account');
    });
});

/**
 * The magic link goes on WhatsApp to the international number: one
 * written without its prefix is taken as Italian (lib/whatsapp).
 *
 * @see docs/review/03-roadmap.md step 12
 */
describe('People · magic link', () => {
    beforeEach(() => vi.stubGlobal('route', (name: string, id?: number) => `${name}:${id}`));
    afterEach(() => {
        flash.value = {};
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('sends the link on WhatsApp to the Italian number', async () => {
        flash.value = { magicLink: { personId: 5, personName: 'Mario Rossi', personPhone: '333 1112222', url: 'https://example.test/l/abc' } };

        mount(Index, { props: { people: [person], inviteUrl: 'https://example.test/join/x' }, attachTo: document.body });
        await nextTick();

        const whatsapp = Array.from(document.body.querySelectorAll('a')).find((link) => link.textContent?.includes('Invia su WhatsApp'));
        expect(whatsapp?.getAttribute('href')).toBe(
            `https://wa.me/393331112222?text=${encodeURIComponent('Ciao Mario Rossi! Ecco il tuo link personale per i turni: https://example.test/l/abc')}`,
        );
    });
});
