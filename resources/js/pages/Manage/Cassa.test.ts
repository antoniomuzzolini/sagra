import { reloadPage } from '@/lib/pendingSale';
import { enableAutoUnmount, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Cassa from './Cassa.vue';

/**
 * The point of sale (ADR-008, ADR-013): the cart, its total, what checkout
 * sends, and the button that sends it.
 *
 * @see docs/review/03-roadmap.md step 0.12
 */

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn(), on: vi.fn() }));

// What router.on registered, removed by the function it returns.
type InvalidEvent = { detail: { response: { status: number } }; preventDefault: () => void };
let listeners: { type: string; callback: (event: InvalidEvent) => void }[] = [];

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: defineComponent({
        props: ['href'],
        setup:
            (linkProps, { slots }) =>
            () =>
                h('a', { href: linkProps.href }, slots.default?.()),
    }),
    router,
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post: vi.fn(), put: vi.fn(), reset: vi.fn(), clearErrors: vi.fn() }),
}));
vi.mock('@/lib/pendingSale', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/pendingSale')>()),
    reloadPage: vi.fn(),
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
    externalReceipts: false,
    paymentMethods: [
        { value: 'cash', label: 'Contanti' },
        { value: 'card', label: 'Carta' },
        { value: 'mixed', label: 'Misto' },
    ],
};

type Options = {
    only?: string[];
    preserveScroll: boolean;
    preserveState?: boolean;
    onSuccess: () => void;
    onError: (errors: Record<string, string>) => void;
    onFinish: () => void;
};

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

const sentId = () => (lastPost()[1] as { client_uuid: string }).client_uuid;

// Each test's till goes away with it, and stops listening.
enableAutoUnmount(afterEach);

describe('Cassa', () => {
    beforeEach(() => {
        vi.stubGlobal('route', (name: string) => name);
        Object.values(router).forEach((fn) => fn.mockClear());
        vi.mocked(reloadPage).mockClear();
        listeners = [];
        router.on.mockImplementation((type: string, callback: (event: InvalidEvent) => void) => {
            const listener = { type, callback };
            listeners.push(listener);
            return () => (listeners = listeners.filter((l) => l !== listener));
        });
        localStorage.clear();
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
                payment_method: 'cash',
                receipt_number: null,
                client_uuid: expect.stringMatching(UUID),
            });
            expect(options.preserveScroll).toBe(true);
        });

        // Step 4.3: a sale changes the orders, and only those come back.
        it('reloads only the orders, and keeps the page as it is', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');

            await checkoutButton(wrapper).trigger('click');

            expect(lastPost()[2].only).toEqual(['orders']);
            expect(lastPost()[2].preserveState).toBe(true);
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

        it('says why the sale was refused, keeps the cart, and clears the reason on the next try', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');

            lastPost()[2].onError({ 'items.0.product_id': 'Un prodotto del carrello non è più in vendita a questa cassa: toglilo e riprova.' });
            lastPost()[2].onFinish();
            await nextTick();

            expect(wrapper.text()).toContain('Un prodotto del carrello non è più in vendita a questa cassa');
            expect(cartLines(wrapper)).toEqual(['Panino ×1']);

            await checkoutButton(wrapper).trigger('click');
            expect(wrapper.text()).not.toContain('non è più in vendita');
        });
    });

    // Step 4.1: the server finds a sale sent again by the cart's id.
    describe('client_uuid', () => {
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

    // Step 4.3: an expired session answers 419. The sale is kept, the page
    // reloaded, and the new page sends it again with the same id.
    describe('expired session', () => {
        const KEY = 'fieste.cassa.pendingSale';
        const tills = [
            { id: 7, name: 'Bar', areaId: null, canManage: false, productIds: [] },
            { id: 8, name: 'Cucina', areaId: null, canManage: false, productIds: [] },
        ];
        const answer = (status: number) => {
            const event = { detail: { response: { status } }, preventDefault: vi.fn() };
            listeners.filter((l) => l.type === 'invalid').forEach((l) => l.callback(event));
            return event;
        };
        const keep = (sale: Record<string, unknown>) =>
            localStorage.setItem(
                KEY,
                JSON.stringify({
                    eventId: 1,
                    tillId: null,
                    cartId: '0b6f2c1e-8a4d-4f3b-9c2a-1d5e7f9a0b3c',
                    cart: [{ productId: 1, name: 'Panino', price: 3.5, quantity: 2 }],
                    savedAt: Date.now(),
                    ...sale,
                }),
            );

        it('keeps cart and id across the reload, and the new page sends the sale again with the same id', async () => {
            const first = mount(Cassa, { props });
            await tap(first, 'Panino');
            await tap(first, 'Birra');
            await checkoutButton(first).trigger('click');
            const id = sentId();

            const event = answer(419);
            lastPost()[2].onFinish();

            expect(event.preventDefault).toHaveBeenCalled();
            expect(reloadPage).toHaveBeenCalledTimes(1);
            expect(JSON.parse(localStorage.getItem(KEY)!)).toMatchObject({
                eventId: 1,
                tillId: null,
                cartId: id,
                cart: [
                    { productId: 1, name: 'Panino', price: 3.5, quantity: 1 },
                    { productId: 2, name: 'Birra', price: 4, quantity: 1 },
                ],
            });
            first.unmount();

            const second = mount(Cassa, { props });
            await nextTick();

            expect(cartLines(second)).toEqual(['Panino ×1', 'Birra ×1']);
            expect(router.post).toHaveBeenCalledTimes(2);
            expect(lastPost()[0]).toBe('orders.store');
            expect(sentId()).toBe(id);
            expect(localStorage.getItem(KEY)).toBeNull();
        });

        // Step 4.4: the sale comes back as it was rung up.
        it('keeps the method and the receipt number across the reload', async () => {
            const first = mount(Cassa, { props: { ...props, externalReceipts: true } });
            await tap(first, 'Panino');
            await first
                .findAll('[aria-pressed]')
                .find((b) => b.text() === 'Carta')!
                .trigger('click');
            await first.find('#sale-receipt').setValue('0042-0017');
            await checkoutButton(first).trigger('click');

            answer(419);
            lastPost()[2].onFinish();
            expect(JSON.parse(localStorage.getItem(KEY)!)).toMatchObject({ paymentMethod: 'card', receiptNumber: '0042-0017' });
            first.unmount();

            mount(Cassa, { props: { ...props, externalReceipts: true } });
            await nextTick();

            expect(lastPost()[1]).toMatchObject({ payment_method: 'card', receipt_number: '0042-0017' });
        });

        it('sends a sale kept before the method existed as cash', async () => {
            keep({});

            mount(Cassa, { props });
            await nextTick();

            expect(lastPost()[1]).toMatchObject({ payment_method: 'cash', receipt_number: null });
        });

        it('leaves any other answer that is not a page to Inertia', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');

            const event = answer(500);

            expect(event.preventDefault).not.toHaveBeenCalled();
            expect(reloadPage).not.toHaveBeenCalled();
            expect(localStorage.getItem(KEY)).toBeNull();
        });

        it('stops listening once the sale is answered', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');
            lastPost()[2].onSuccess();
            lastPost()[2].onFinish();

            answer(419);

            expect(reloadPage).not.toHaveBeenCalled();
            expect(listeners).toEqual([]);
        });

        it('reloads all the same when the browser keeps nothing', async () => {
            const setItem = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('QuotaExceededError');
            });
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');

            const event = answer(419);
            setItem.mockRestore();

            expect(event.preventDefault).toHaveBeenCalled();
            expect(reloadPage).toHaveBeenCalledTimes(1);
        });

        it('chooses the till again when the new session lost it, then sends the sale', async () => {
            keep({ tillId: 8 });
            const wrapper = mount(Cassa, { props: { ...props, tills, currentTillId: 7 } });
            await nextTick();

            expect(router.post).toHaveBeenCalledTimes(1);
            const [url, data, options] = lastPost();
            expect(url).toBe('tills.select');
            expect(data).toEqual({ till_id: 8 });
            expect(options.preserveState).toBe(true);
            expect(cartLines(wrapper)).toEqual(['Panino ×2']);

            options.onSuccess();

            expect(router.post).toHaveBeenCalledTimes(2);
            expect(lastPost()[0]).toBe('orders.store');
            expect(sentId()).toBe('0b6f2c1e-8a4d-4f3b-9c2a-1d5e7f9a0b3c');
        });

        it('puts the cart back without sending it when its till is gone', async () => {
            keep({ tillId: 9 });
            const wrapper = mount(Cassa, { props: { ...props, tills, currentTillId: 7 } });
            await nextTick();

            expect(router.post).not.toHaveBeenCalled();
            expect(cartLines(wrapper)).toEqual(['Panino ×2']);
        });

        it('leaves the sale of another event out', async () => {
            keep({ eventId: 2 });
            const wrapper = mount(Cassa, { props });
            await nextTick();

            expect(router.post).not.toHaveBeenCalled();
            expect(cartLines(wrapper)).toEqual([]);
            expect(localStorage.getItem(KEY)).toBeNull();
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
        const order = (id: number, canChangePayment: boolean, more: Record<string, unknown> = {}) => ({
            id,
            number: id,
            total: '3.50',
            paid: true,
            paymentMethod: 'cash',
            receiptNumber: null,
            canChangePayment,
            ...more,
            createdAt: '2027-06-12T19:30:00+02:00',
            items: [{ name: 'Panino', quantity: 1 }],
        });
        // Like a sale (step 4.3), a correction reloads the orders and keeps the cart.
        const update = { only: ['orders'], preserveScroll: true, preserveState: true };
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

            expect(router.put).toHaveBeenCalledWith('orders.update', { paid: false }, update);
        });

        it('keeps the cart being rung up while an order is marked', async () => {
            const wrapper = mount(Cassa, { props: { ...props, orders: [order(7, true)] } });
            await tap(wrapper, 'Panino');

            await paidState(wrapper)[0].trigger('click');

            expect(router.put.mock.calls[0][2]).toEqual(update);
            expect(cartLines(wrapper)).toEqual(['Panino ×1']);
        });

        // Step 4.4: how it was paid, corrected by whoever runs the till.
        it('lets whoever runs the till correct the payment method', async () => {
            const wrapper = mount(Cassa, { props: { ...props, orders: [order(7, true, { paymentMethod: 'card' })] } });

            const select = wrapper.find('select[aria-label="Pagamento dell\'ordine 7"]');
            expect((select.element as HTMLSelectElement).value).toBe('card');
            expect(select.findAll('option').map((o) => o.text())).toEqual(['Contanti', 'Carta', 'Misto']);

            await select.setValue('mixed');

            expect(router.put).toHaveBeenCalledWith('orders.update', { payment_method: 'mixed' }, update);
        });

        it('shows the others how a paid order was paid, and nothing to change', () => {
            const wrapper = mount(Cassa, {
                props: { ...props, orders: [order(8, false, { paymentMethod: 'card' }), order(9, false, { paid: false })] },
            });

            expect(wrapper.find('select').exists()).toBe(false);
            const rows = wrapper.findAll('li').filter((li) => li.text().startsWith('#'));
            expect(rows[0].text()).toContain('Carta');
            expect(rows[1].text()).not.toContain('Contanti');
        });

        it("shows the number of the register's receipt", () => {
            const wrapper = mount(Cassa, { props: { ...props, orders: [order(7, false, { receiptNumber: '0042-0017' })] } });

            expect(wrapper.text()).toContain('Scontrino n. 0042-0017');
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

    // Step 4.4: how the customer pays, and the receipt of an external register.
    describe('payment', () => {
        const methodButton = (wrapper: VueWrapper, label: string) => wrapper.findAll('[aria-pressed]').find((b) => b.text() === label)!;
        const sent = () => lastPost()[1] as { payment_method: string; receipt_number: string | null; client_uuid: string };

        it('is cash unless the cashier picks another method', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');

            expect(methodButton(wrapper, 'Contanti').attributes('aria-pressed')).toBe('true');
            expect(methodButton(wrapper, 'Carta').attributes('aria-pressed')).toBe('false');

            await methodButton(wrapper, 'Carta').trigger('click');
            expect(methodButton(wrapper, 'Carta').attributes('aria-pressed')).toBe('true');
            expect(methodButton(wrapper, 'Contanti').attributes('aria-pressed')).toBe('false');

            await checkoutButton(wrapper).trigger('click');
            expect(sent().payment_method).toBe('card');
        });

        it('goes back to cash after the sale, and stays as picked after an error', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await methodButton(wrapper, 'Misto').trigger('click');

            await checkoutButton(wrapper).trigger('click');
            lastPost()[2].onError({ items: 'Aggiungi almeno un prodotto.' });
            lastPost()[2].onFinish();
            await nextTick();
            expect(methodButton(wrapper, 'Misto').attributes('aria-pressed')).toBe('true');

            await checkoutButton(wrapper).trigger('click');
            lastPost()[2].onSuccess();
            lastPost()[2].onFinish();
            await nextTick();
            expect(methodButton(wrapper, 'Contanti').attributes('aria-pressed')).toBe('true');
        });

        // The cart's id is the sale's: a sale that went through with cash
        // isn't rung up again as card, it's corrected in the list.
        it('keeps the cart id when only the method changes', async () => {
            const wrapper = mount(Cassa, { props });
            await tap(wrapper, 'Panino');
            await checkoutButton(wrapper).trigger('click');
            const first = sent().client_uuid;
            lastPost()[2].onFinish();

            await methodButton(wrapper, 'Carta').trigger('click');
            await checkoutButton(wrapper).trigger('click');

            expect(sent().client_uuid).toBe(first);
            expect(sent().payment_method).toBe('card');
        });

        it('asks no receipt number unless the association prints its own', () => {
            const wrapper = mount(Cassa, { props });

            expect(wrapper.find('#sale-receipt').exists()).toBe(false);
        });

        it("sends the register's receipt number, trimmed, and clears it after the sale", async () => {
            const wrapper = mount(Cassa, { props: { ...props, externalReceipts: true } });
            expect(wrapper.find('label[for="sale-receipt"]').text()).toContain('N. scontrino del registratore');
            await tap(wrapper, 'Panino');

            await wrapper.find('#sale-receipt').setValue('  0042-0017 ');
            await checkoutButton(wrapper).trigger('click');
            expect(sent().receipt_number).toBe('0042-0017');

            lastPost()[2].onSuccess();
            lastPost()[2].onFinish();
            await nextTick();
            expect((wrapper.find('#sale-receipt').element as HTMLInputElement).value).toBe('');
        });

        it('sends no receipt number when the field is left empty', async () => {
            const wrapper = mount(Cassa, { props: { ...props, externalReceipts: true } });
            await tap(wrapper, 'Panino');

            await wrapper.find('#sale-receipt').setValue('   ');
            await checkoutButton(wrapper).trigger('click');

            expect(sent().receipt_number).toBeNull();
        });

        it('says the page is not a fiscal document', () => {
            const wrapper = mount(Cassa, { props });

            expect(wrapper.text()).toContain('Documento non fiscale.');
        });

        it('links the summary for the organizer only', () => {
            expect(mount(Cassa, { props }).find('a[href="orders.summary"]').exists()).toBe(false);

            const organizer = mount(Cassa, { props: { ...props, canManageListino: true }, global: { mocks: { route: (name: string) => name } } });
            const link = organizer.find('a[href="orders.summary"]');
            expect(link.text()).toBe('Riepilogo per cassa');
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

    // D31: how this till reaches the server is counted for it (step 3.2).
    it('counts its requests for the till it sells from', () => {
        mount(Cassa, { props: { ...props, currentTillId: 7 } });

        const visit = {};
        document.dispatchEvent(new CustomEvent('inertia:start', { detail: { visit } }));
        document.dispatchEvent(new CustomEvent('inertia:invalid', { detail: { response: { status: 419 } } }));
        document.dispatchEvent(new CustomEvent('inertia:finish', { detail: { visit } }));

        expect(JSON.parse(localStorage.getItem('fieste.posTelemetry')!)).toMatchObject([
            { eventId: 1, page: 'cassa', tillId: 7, areaId: null, requests: 1, expiredSessions: 1 },
        ]);
    });
});
