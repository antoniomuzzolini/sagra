import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, reactive } from 'vue';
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

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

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
                client_uuid: expect.stringMatching(UUID),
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

    // Step 4.1: the server finds a sale sent again by the cart's id.
    describe('client_uuid', () => {
        const sentId = () => (lastPost()[1] as { client_uuid: string }).client_uuid;

        it('is the same when the same cart is sent again after an error', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');
            const first = sentId();

            lastPost()[2].onFinish();
            await nextTick();
            await checkoutButton(wrapper).trigger('click');

            expect(first).toMatch(UUID);
            expect(sentId()).toBe(first);
        });

        it('is a new one for the next cart, once the sale is recorded', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');
            const first = sentId();

            lastPost()[2].onSuccess();
            lastPost()[2].onFinish();
            await nextTick();
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');

            expect(sentId()).toMatch(UUID);
            expect(sentId()).not.toBe(first);
        });

        it('is a new one when the cart changes after an error, so the added line is not lost', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');
            const first = sentId();

            lastPost()[2].onFinish();
            await nextTick();
            await tap(wrapper, 'Birra');
            await checkoutButton(wrapper).trigger('click');

            expect(sentId()).not.toBe(first);
            expect((lastPost()[1] as { items: unknown[] }).items).toHaveLength(2);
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

    // Step 1.1: who runs the order's till changes its payment, and a till
    // with orders stays.
    describe('recent orders', () => {
        const order = (id: number, canChangePayment: boolean) => ({
            id,
            number: id,
            total: '3.50',
            paid: true,
            canChangePayment,
            createdAt: '2027-06-12T19:30:00+02:00',
            items: [{ name: 'Panino', quantity: 1 }],
        });
        const paidState = (wrapper: VueWrapper) =>
            wrapper
                .findAll('li')
                .filter((li) => li.text().startsWith('#'))
                .map((li) => li.find('button, span.rounded-full'));

        it('lets whoever runs the till mark an order unpaid', async () => {
            const wrapper = mount(Cassa, { props: { ...props, orders: [order(7, true)] } });

            const [state] = paidState(wrapper);
            expect(state.element.tagName).toBe('BUTTON');
            await state.trigger('click');

            expect(router.put).toHaveBeenCalledWith('orders.update', { paid: false }, { preserveScroll: true });
        });

        it('shows the others the state, not a button', async () => {
            const wrapper = mount(Cassa, { props: { ...props, orders: [order(8, false)] } });

            const [state] = paidState(wrapper);
            expect(state.element.tagName).toBe('SPAN');
            expect(state.text()).toBe('Pagato');
            await state.trigger('click');

            expect(router.put).not.toHaveBeenCalled();
        });
    });

    describe('deleting a till', () => {
        const tills = [{ id: 3, name: 'Cassa centrale', areaId: null, canManage: true, productIds: [] }];
        const message =
            "La cassa «Cassa centrale» ha già degli ordini, quindi non si può eliminare: ogni ordine resta legato alla cassa che l'ha battuto.";

        it('shows why a till with orders stays', async () => {
            vi.stubGlobal('confirm', () => true);
            const wrapper = mount(Cassa, { props: { ...props, tills, currentTillId: 3 } });
            await wrapper
                .findAll('button')
                .find((b) => b.text() === 'Gestisci casse')!
                .trigger('click');

            await wrapper.find('[aria-label="Elimina cassa"]').trigger('click');
            const [url, options] = router.delete.mock.calls.at(-1) as [
                string,
                { preserveScroll: boolean; onError: (errors: Record<string, string>) => void },
            ];
            expect(url).toBe('tills.destroy');
            expect(wrapper.text()).not.toContain(message);

            options.onError({ till: message });
            await nextTick();

            expect(wrapper.text()).toContain(message);
        });
    });
});
