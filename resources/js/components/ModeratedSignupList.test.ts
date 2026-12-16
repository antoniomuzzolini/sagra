import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import ModeratedSignupList, { type ModeratedSignup } from './ModeratedSignupList.vue';

/**
 * Who signed up for a shift, and what Gestione turni does with them: each
 * action, the route it calls and what it sends. Written before step 13
 * touched the types of `route`: the calls must not change.
 *
 * @see docs/review/03-roadmap.md step 13
 */

const router = vi.hoisted(() => ({ put: vi.fn(), post: vi.fn(), delete: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({ router }));

const PersonPicker = defineComponent({
    name: 'PersonPicker',
    props: { people: Array, exclude: Array, label: String, title: String },
    emits: ['pick', 'create'],
    template: '<span />',
});

const signup = (id: number, personName: string, status: ModeratedSignup['status'], substitutionRequested = false): ModeratedSignup => ({
    id,
    personId: id + 100,
    personName,
    personPhone: null,
    personEmail: null,
    status,
    substitutionRequested,
    overlapsWith: null,
});

const signups = [
    signup(11, 'Anna', 'available'),
    signup(12, 'Bruno', 'assigned'),
    signup(13, 'Carla', 'assigned', true),
    signup(14, 'Dario', 'declined'),
];

function list(readOnly = false) {
    return mount(ModeratedSignupList, {
        props: { signups, shiftId: 7, people: [{ id: 20, name: 'Elena' }], readOnly },
        global: { stubs: { PersonPicker, PersonContact: { props: ['name'], template: '<span>{{ name }}</span>' } } },
    });
}

const button = (wrapper: ReturnType<typeof list>, label: string) => wrapper.findAll('button').find((b) => b.text() === label)!;

describe('ModeratedSignupList', () => {
    let confirm: ReturnType<typeof vi.fn>;

    beforeEach(() => {
        confirm = vi.fn(() => true);
        vi.stubGlobal('confirm', confirm);
        vi.stubGlobal('route', (name: string, params?: unknown) => `${name}:${params}`);
        Object.values(router).forEach((call) => call.mockReset());
    });
    afterEach(() => vi.unstubAllGlobals());

    it('confirms and declines an availability', async () => {
        const wrapper = list();

        await button(wrapper, 'Conferma').trigger('click');
        await button(wrapper, 'Rifiuta').trigger('click');

        expect(router.put.mock.calls).toEqual([
            ['volunteer.signups.moderate:11', { status: 'assigned' }, { preserveScroll: true }],
            ['volunteer.signups.moderate:11', { status: 'declined' }, { preserveScroll: true }],
        ]);
    });

    it('removes someone confirmed, after asking', async () => {
        const wrapper = list();

        await button(wrapper, 'Rimuovi').trigger('click');

        expect(confirm).toHaveBeenCalledWith('Togliere Bruno da questo turno?');
        expect(router.delete).toHaveBeenCalledWith('volunteer.signups.remove:12', { preserveScroll: true });
    });

    it('frees the seat of who looks for a substitute', async () => {
        const wrapper = list();

        await button(wrapper, 'Libera il posto').trigger('click');

        expect(router.delete).toHaveBeenCalledWith('volunteer.signups.remove:13', { preserveScroll: true });
    });

    it('removes no one when the question is declined', async () => {
        confirm.mockReturnValue(false);

        await button(list(), 'Rimuovi').trigger('click');

        expect(router.delete).not.toHaveBeenCalled();
    });

    it('puts a person on the shift, someone known or someone new', async () => {
        const picker = list().findComponent(PersonPicker);
        expect(picker.props('exclude')).toEqual([111, 112, 113, 114]);

        picker.vm.$emit('pick', 20);
        picker.vm.$emit('create', { name: 'Franca', phone: '333 1234567' });

        expect(router.post.mock.calls).toEqual([
            ['volunteer.signups.assign:7', { person_id: 20 }, { preserveScroll: true }],
            ['volunteer.signups.assign:7', { name: 'Franca', phone: '333 1234567' }, { preserveScroll: true }],
        ]);
    });

    it('shows an edition only to read without any action', () => {
        const wrapper = list(true);

        expect(wrapper.findAll('button')).toHaveLength(0);
        expect(wrapper.findComponent(PersonPicker).exists()).toBe(false);
        expect(wrapper.text()).toContain('disponibile');
        expect(wrapper.text()).toContain('confermato');
        expect(wrapper.text()).toContain('rifiutato');
    });
});
