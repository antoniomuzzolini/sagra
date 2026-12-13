import { shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import AppSidebar from './AppSidebar.vue';
import NavMain from './NavMain.vue';

/**
 * The sidebar by role and enabled modules (D19, D20, D21): one shell, the
 * same entries in the same order, scoped by role; a switched-off module has
 * no entry.
 *
 * @see docs/review/03-roadmap.md steps 0.12, 4.6 and 9.4
 */

const page = reactive({
    url: '/dashboard',
    props: {
        auth: { role: 'organizer' as string | null },
        modules: undefined as string[] | undefined,
        eventContext: null as { current: { id: number; name: string; readOnly: boolean } | null } | null,
    },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
    Link: { name: 'Link', render: () => null },
}));

function menus(role: string, modules: string[] | undefined) {
    page.props.auth.role = role;
    page.props.modules = modules;

    // The ui/sidebar parts are stubbed with their default slot, so the logo's
    // link renders; NavMain is stubbed too, and keeps the items it is given.
    const wrapper = shallowMount(AppSidebar, { global: { renderStubDefaultSlot: true } });
    const [event, cross] = wrapper
        .findAllComponents(NavMain)
        .map((nav) => nav.props('items').map((item: { title: string; href: string }) => `${item.title} ${item.href}`));
    const home = wrapper.findComponent({ name: 'Link' }).attributes('href');

    return { event, cross, home };
}

const ALL = ['shifts', 'supplies', 'orders'];

const shifts = ['Gestione turni /manage/shifts', 'Prenotazione turni /me'];
const supplies = ['Forniture /forniture'];
const orders = ['Cassa /cassa', 'Comande /comande'];
// The organizer's, with a module that takes or spends money (step 4.6).
const statement = ['Rendiconto /rendiconto'];

const organizer = {
    head: ['Panoramica /dashboard', 'Calendario /calendar', 'Aree /manage/areas'],
    cross: ['Volontari /people', 'Eventi /events', 'Impostazioni organizzazione /organization'],
    home: '/dashboard',
};
const manager = {
    head: ['Panoramica /manage/overview', 'Calendario /manage/calendar'],
    cross: ['Volontari /manage/people'],
    home: '/manage/overview',
};

describe('AppSidebar', () => {
    beforeEach(() => {
        page.props.auth.role = 'organizer';
        page.props.modules = undefined;
        page.props.eventContext = null;
    });

    it.each([
        ['organizer', 'every module', ALL, organizer, [...shifts, ...supplies, ...orders, ...statement]],
        ['organizer', 'no module', [], organizer, []],
        ['organizer', 'shifts only', ['shifts'], organizer, shifts],
        ['organizer', 'supplies only', ['supplies'], organizer, [...supplies, ...statement]],
        ['organizer', 'orders only', ['orders'], organizer, [...orders, ...statement]],
        ['manager', 'every module', ALL, manager, [...shifts, ...supplies, ...orders]],
        ['manager', 'no module', [], manager, []],
        ['manager', 'shifts only', ['shifts'], manager, shifts],
        ['manager', 'supplies only', ['supplies'], manager, supplies],
        ['manager', 'orders only', ['orders'], manager, orders],
    ])('%s with %s', (role, _label, modules, expected, moduleEntries) => {
        const { event, cross, home } = menus(role, modules);

        expect(event).toEqual([...expected.head, ...moduleEntries]);
        expect(cross).toEqual(expected.cross);
        expect(home).toBe(expected.home);
    });

    it('keeps the order of the modules whatever order they come in', () => {
        expect(menus('organizer', ['orders', 'supplies', 'shifts']).event).toEqual([
            ...organizer.head,
            ...shifts,
            ...supplies,
            ...orders,
            ...statement,
        ]);
    });

    // A role of an edition that closed reads it (D27): Cassa and Comande
    // answer 403, so they have no entry; the pages to read stay.
    it('leaves out Cassa and Comande in an edition only to read', () => {
        page.props.eventContext = { current: { id: 1, name: 'Sagra 2026', readOnly: true } };

        expect(menus('manager', ALL).event).toEqual([...manager.head, ...shifts, ...supplies]);
    });

    it('keeps Cassa and Comande in an edition one works in', () => {
        page.props.eventContext = { current: { id: 2, name: 'Sagra 2027', readOnly: false } };

        expect(menus('manager', ALL).event).toEqual([...manager.head, ...shifts, ...supplies, ...orders]);
    });

    it('shows no module entry when the server sends no modules', () => {
        expect(menus('manager', undefined).event).toEqual(manager.head);
    });

    // Volunteers live on /me, without the sidebar. Only by typing a
    // /settings address does one meet it, and then it is the organizer's
    // menu: anything that isn't "manager" is treated as an organizer. The
    // server still refuses those pages.
    it("gives a volunteer the organizer's menu", () => {
        const { event, cross } = menus('volunteer', ALL);

        expect(event).toEqual([...organizer.head, ...shifts, ...supplies, ...orders, ...statement]);
        expect(cross).toEqual(organizer.cross);
    });
});
