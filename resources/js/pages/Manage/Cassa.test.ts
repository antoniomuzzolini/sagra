import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, reactive } from 'vue';
import Cassa from './Cassa.vue';

/**
 * The point of sale (ADR-008, ADR-013): the cart, its total, what checkout
 * sends, and the button that sends it.
 *
 * @see docs/review/03-roadmap.md step 0.12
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
    canManageListino: false,
    areas: [],
    products: [
        { id: 1, name: 'Panino', price: '3.50', areaId: null, area: 'Cucina', subAreaId: null },
        { id: 2, name: 'Birra', price: '4.00', areaId: null, area: 'Bar', subAreaId: null },
        { id: 3, name: 'Acqua', price: '0.10', areaId: null, area: 'Bar', subAreaId: null },
    ],
    orders: [],
    tills: [],
    currentTillId: null,
    listino: [],
};

type Options = { preserveScroll: boolean; onSuccess: () => void; onFinish: () => void };

const tap = (wrapper: VueWrapper, name: string) =>
    wrapper
        .findAll('button')
        .find((b) => b.find('span')?.text() === name)!
        .trigger('click');

const cartLines = (wrapper: VueWrapper) =>
    wrapper
        .findAll('[aria-label="Meno"]')
        .map((minus) => minus.element.parentElement!)
        .map((line) => `${line.querySelector('p')!.textContent} ×${line.querySelector('span.tabular-nums')!.textContent}`);

const checkoutButton = (wrapper: VueWrapper) => wrapper.findAll('button').find((b) => b.text().startsWith('Incassa'))!;

const lastPost = () => router.post.mock.calls.at(-1) as [string, unknown, Options];

describe('Cassa', () => {
    beforeEach(() => {
        vi.stubGlobal('route', (name: string) => name);
        Object.values(router).forEach((fn) => fn.mockClear());
    });

    afterEach(() => vi.unstubAllGlobals());

    describe('cart', () => {
        it('adds a line per product and counts the taps', async () => {
            const wrapper = mount(Cassa, { props });

            await tap(wrapper, 'Panino');
            await tap(wrapper, 'Birra');
            await tap(wrapper, 'Panino');

            expect(cartLines(wrapper)).toEqual(['Panino ×2', 'Birra ×1']);
        });

        it('goes up and down, and drops a line at zero', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');

            await wrapper.find('[aria-label="Più"]').trigger('click');
            expect(cartLines(wrapper)).toEqual(['Panino ×2']);

            await wrapper.find('[aria-label="Meno"]').trigger('click');
            await wrapper.find('[aria-label="Meno"]').trigger('click');
            expect(cartLines(wrapper)).toEqual([]);
            expect(wrapper.text()).toContain('Tocca i prodotti per aggiungerli.');
        });
    });

    describe('total', () => {
        it('adds price × quantity over the lines', async () => {
            const wrapper = mount(Cassa, { props });

            await tap(wrapper, 'Panino');
            await tap(wrapper, 'Panino');
            await tap(wrapper, 'Birra');

            expect(checkoutButton(wrapper).text()).toBe('Incassa € 11.00');
            expect(wrapper.text()).toContain('Totale€ 11.00');
        });

        it('rounds to the cent', async () => {
            const wrapper = mount(Cassa, { props });

            for (let i = 0; i < 3; i++) await tap(wrapper, 'Acqua');

            expect(checkoutButton(wrapper).text()).toBe('Incassa € 0.30');
        });
    });

    describe('checkout', () => {
        it('posts the lines, paid, to orders.store', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await tap(wrapper, 'Panino');
            await tap(wrapper, 'Birra');

            await checkoutButton(wrapper).trigger('click');

            expect(router.post).toHaveBeenCalledTimes(1);
            const [url, payload, options] = lastPost();
            expect(url).toBe('orders.store');
            expect(payload).toEqual({
                items: [
                    { product_id: 1, quantity: 2 },
                    { product_id: 2, quantity: 1 },
                ],
                paid: true,
            });
            expect(options.preserveScroll).toBe(true);
        });

        it('empties the cart once the sale is recorded', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');

            const [, , options] = lastPost();
            options.onSuccess();
            options.onFinish();
            await wrapper.vm.$nextTick();

            expect(cartLines(wrapper)).toEqual([]);
        });

        // Step 4.1 keeps one client_uuid per cart across these retries.
        it('keeps the cart when the sale fails, ready for another try', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');

            lastPost()[2].onFinish();
            await wrapper.vm.$nextTick();

            expect(cartLines(wrapper)).toEqual(['Panino ×1']);
            expect(checkoutButton(wrapper).attributes('disabled')).toBeUndefined();

            await checkoutButton(wrapper).trigger('click');
            expect(router.post).toHaveBeenCalledTimes(2);
        });
    });

    describe('button', () => {
        it('is disabled with an empty cart', () => {
            const wrapper = mount(Cassa, { props });

            expect(checkoutButton(wrapper).attributes('disabled')).toBeDefined();
        });

        it('is disabled while the sale is on its way, so a second tap sends nothing', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            expect(checkoutButton(wrapper).attributes('disabled')).toBeUndefined();

            await checkoutButton(wrapper).trigger('click');
            expect(checkoutButton(wrapper).attributes('disabled')).toBeDefined();

            await checkoutButton(wrapper).trigger('click');
            expect(router.post).toHaveBeenCalledTimes(1);
        });
    });
});
