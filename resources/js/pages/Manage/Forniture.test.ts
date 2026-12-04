import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, reactive } from 'vue';
import Forniture from './Forniture.vue';

/**
 * The suppliers address book: any staff adds a supplier, only the organizer
 * edits or removes one.
 *
 * @see docs/review/03-roadmap.md step 1.1
 */

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));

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

const props = {
    event: { id: 1, name: 'Sagra 2027' },
    areas: [],
    suppliers: [{ id: 4, name: 'Birrificio', phone: null, email: null, notes: null }],
    supplies: [],
};

describe('Forniture · suppliers', () => {
    beforeEach(() => vi.stubGlobal('route', (name: string) => name));
    afterEach(() => vi.unstubAllGlobals());

    it('lets the organizer edit and remove a supplier', () => {
        const wrapper = mount(Forniture, { props: { ...props, canManageSuppliers: true } });

        expect(wrapper.text()).toContain('Birrificio');
        expect(wrapper.find('[aria-label="Modifica fornitore"]').exists()).toBe(true);
        expect(wrapper.find('[aria-label="Elimina fornitore"]').exists()).toBe(true);
    });

    it('shows an area manager the supplier and the form to add one, without edit and remove', () => {
        const wrapper = mount(Forniture, { props: { ...props, canManageSuppliers: false } });

        expect(wrapper.text()).toContain('Birrificio');
        expect(wrapper.find('[aria-label="Modifica fornitore"]').exists()).toBe(false);
        expect(wrapper.find('[aria-label="Elimina fornitore"]').exists()).toBe(false);
        expect(wrapper.find('input[placeholder="Nome"]').exists()).toBe(true);
    });
});
