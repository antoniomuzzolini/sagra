import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, reactive } from 'vue';
import Areas from './Areas.vue';

/**
 * Naming an area manager (D26): the picker asks for the email, the request
 * carries it, and a refusal shows under the area it was for.
 *
 * @see docs/review/03-roadmap.md step 1.9
 */

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    router: { post, delete: vi.fn() },
    usePage: () => ({ props: { flash: {}, errors: {} } }),
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, post: vi.fn(), reset: vi.fn() }),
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

const PersonPicker = defineComponent({
    name: 'PersonPicker',
    props: { people: Array, exclude: Array, label: String, title: String, withEmail: Boolean },
    emits: ['pick', 'create'],
    template: '<span />',
});

const area = (id: number, name: string) => ({ id, name, family: null, managers: [], subAreas: [] });

function page() {
    return mount(Areas, {
        props: {
            event: { id: 1, name: 'Sagra' },
            areas: [area(10, 'Cucina'), area(11, 'Bar')],
            people: [{ id: 2, name: 'Luigi', hasEmail: false }],
        },
        global: { stubs: { PersonPicker, AccountInviteDialog: true } },
    });
}

describe('Areas · naming a manager', () => {
    beforeEach(() => {
        vi.stubGlobal('route', (name: string, id?: number) => `${name}:${id}`);
        post.mockReset();
    });
    afterEach(() => vi.unstubAllGlobals());

    it('asks the picker for the email', () => {
        expect(
            page()
                .findAllComponents(PersonPicker)
                .every((picker) => picker.props('withEmail')),
        ).toBe(true);
    });

    it('sends the email with the person picked', () => {
        page().findAllComponents(PersonPicker)[0].vm.$emit('pick', 2, 'luigi@example.com');

        expect(post).toHaveBeenCalledWith('areas.managers.store:10', { person_id: 2, email: 'luigi@example.com' }, expect.anything());
    });

    it('sends the email of a new person', () => {
        page().findAllComponents(PersonPicker)[1].vm.$emit('create', { name: 'Nuova', phone: null, email: 'nuova@example.com' });

        expect(post).toHaveBeenCalledWith('areas.managers.store:11', { name: 'Nuova', phone: null, email: 'nuova@example.com' }, expect.anything());
    });

    it('shows a refusal under the area it was for', async () => {
        const wrapper = page();
        wrapper.findAllComponents(PersonPicker)[1].vm.$emit('pick', 2);
        post.mock.calls[0][2].onError({ email: "Luigi non ha un'email: scrivila, un responsabile entra con email e password." });
        await nextTick();

        const blocks = wrapper.findAll('.grid.gap-2.rounded-xl.border'); // Cucina, Bar
        expect(blocks[0].text()).not.toContain('Luigi non ha');
        expect(blocks[1].text()).toContain("Luigi non ha un'email");
    });
});
