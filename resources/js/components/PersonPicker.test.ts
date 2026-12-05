import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import PersonPicker from './PersonPicker.vue';

/**
 * Naming an area manager needs an email (D26): with `withEmail` the picker
 * asks for it, when adding a new person and when picking one who has none.
 *
 * @see docs/review/03-roadmap.md step 1.9
 */

const people = [
    { id: 1, name: 'Anna Conmail', hasEmail: true },
    { id: 2, name: 'Luigi Senzamail', hasEmail: false },
];

const body = () => document.body;
const input = (id: string) => body().querySelector<HTMLInputElement>(`#${id}`);
const button = (text: string) => Array.from(body().querySelectorAll('button')).find((b) => b.textContent?.includes(text));

async function open(withEmail: boolean) {
    const wrapper = mount(PersonPicker, { props: { people, withEmail }, attachTo: body() });
    await wrapper.get('button').trigger('click');
    await flushPromises();
    return wrapper;
}

async function type(id: string, value: string) {
    const field = input(id)!;
    field.value = value;
    field.dispatchEvent(new Event('input'));
    await flushPromises();
}

async function click(text: string) {
    button(text)!.click();
    await flushPromises();
}

async function submit(id: string) {
    input(id)!.closest('form')!.dispatchEvent(new Event('submit'));
    await flushPromises();
}

describe('PersonPicker · with email', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('picks a person with an email at once', async () => {
        const wrapper = await open(true);

        await click('Anna Conmail');

        expect(wrapper.emitted('pick')).toEqual([[1]]);
    });

    it('asks for the email of a person who has none', async () => {
        const wrapper = await open(true);

        await click('Luigi Senzamail');
        expect(body().textContent).toContain("Serve l'email di Luigi Senzamail");
        expect(wrapper.emitted('pick')).toBeUndefined();

        await type('pp-chosen-email', 'luigi@example.com');
        await submit('pp-chosen-email');

        expect(wrapper.emitted('pick')).toEqual([[2, 'luigi@example.com']]);
    });

    it('needs the email of a new person', async () => {
        const wrapper = await open(true);
        await click('Aggiungi nuovo volontario');

        await type('pp-name', 'Nuova Responsabile');
        expect(button('Aggiungi e associa')!.disabled).toBe(true);

        await type('pp-email', 'nuova@example.com');
        expect(button('Aggiungi e associa')!.disabled).toBe(false);
        await submit('pp-name');

        expect(wrapper.emitted('create')).toEqual([[{ name: 'Nuova Responsabile', phone: null, email: 'nuova@example.com' }]]);
    });

    it('asks for nothing more without it', async () => {
        const wrapper = await open(false);

        await click('Luigi Senzamail');
        expect(wrapper.emitted('pick')).toEqual([[2]]);

        await open(false);
        await click('Aggiungi nuovo volontario');
        expect(input('pp-email')).toBeNull();
    });
});
