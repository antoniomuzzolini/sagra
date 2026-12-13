import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, reactive } from 'vue';
import Forniture from './Forniture.vue';

/**
 * The suppliers address book: any staff adds a supplier, only the organizer
 * edits or removes one. In an edition only to read (D27), nothing changes.
 *
 * @see docs/review/03-roadmap.md steps 1.1 and 9.4
 */

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
const page = vi.hoisted(() => ({ props: { eventContext: { current: { id: 1, name: 'Sagra 2027', readOnly: false }, options: [] } } }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    router,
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

const props = {
    event: { id: 1, name: 'Sagra 2027' },
    areas: [],
    suppliers: [{ id: 4, name: 'Birrificio', phone: null, email: null, notes: null }],
    supplies: [],
};

describe('Forniture · suppliers', () => {
    beforeEach(() => {
        vi.stubGlobal('route', (name: string) => name);
        page.props.eventContext.current.readOnly = false;
    });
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

describe('Forniture · an edition only to read', () => {
    const supply = {
        id: 9,
        type: 'purchase',
        description: 'Gas',
        cost: '30.00',
        acquiredOn: '2026-06-01',
        notes: null,
        areaId: 3,
        area: 'Cucina',
        subArea: null,
        supplierId: null,
        supplier: null,
        attachments: [{ id: 5, name: 'fattura.pdf', url: '/supply-attachments/5' }],
    };

    beforeEach(() => {
        vi.stubGlobal('route', (name: string) => name);
        page.props.eventContext.current.readOnly = true;
    });
    afterEach(() => {
        page.props.eventContext.current.readOnly = false;
        vi.unstubAllGlobals();
    });

    it('shows the supplies, the suppliers and the invoices to download, with no way to change them', () => {
        const wrapper = mount(Forniture, { props: { ...props, supplies: [supply], canManageSuppliers: false } });

        expect(wrapper.text()).toContain('Gas');
        expect(wrapper.text()).toContain('Birrificio');
        expect(wrapper.text()).toContain('puoi consultarla, ma non modificarla');
        expect(wrapper.find('a[href="/supply-attachments/5"]').exists()).toBe(true);
        expect(wrapper.text()).not.toContain('Aggiungi fornitura');
        expect(wrapper.text()).not.toContain('Allega');
        for (const label of ['Modifica', 'Elimina', 'Rimuovi allegato']) {
            expect(wrapper.find(`[aria-label="${label}"]`).exists()).toBe(false);
        }
        expect(wrapper.find('input[placeholder="Nome"]').exists()).toBe(false);
    });

    it('keeps every action in an edition one works in', () => {
        page.props.eventContext.current.readOnly = false;
        const wrapper = mount(Forniture, { props: { ...props, supplies: [supply], canManageSuppliers: false } });

        expect(wrapper.text()).toContain('Aggiungi fornitura');
        expect(wrapper.text()).toContain('Allega');
        expect(wrapper.text()).not.toContain('puoi consultarla');
        for (const label of ['Modifica', 'Elimina', 'Rimuovi allegato']) {
            expect(wrapper.find(`[aria-label="${label}"]`).exists()).toBe(true);
        }
    });
});
