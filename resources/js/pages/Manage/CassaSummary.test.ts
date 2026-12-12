import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import CassaSummary from './CassaSummary.vue';

/**
 * What each till took, serata by serata (D29): the numbers as the server
 * adds them up, laid out, and printable.
 *
 * @see docs/review/03-roadmap.md step 4.4
 */

vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null } }));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({
        props: ['breadcrumbs'],
        setup:
            (_, { slots }) =>
            () =>
                slots.default?.(),
    }),
}));

const figures = (orders: number, paid: string, unpaid: string, cash: string, card: string, mixed: string, changes: number) => ({
    orders,
    paid,
    unpaid,
    byMethod: { cash, card, mixed },
    changes,
});

const props = {
    event: { id: 1, name: 'Sagra 2027' },
    methods: [
        { value: 'cash', label: 'Contanti' },
        { value: 'card', label: 'Carta' },
        { value: 'mixed', label: 'Misto' },
    ],
    serate: [
        {
            date: '2027-06-04',
            tills: [
                { tillId: 7, till: 'Bar', ...figures(3, '0.30', '5.00', '0.20', '0', '0.10', 2) },
                { tillId: null, till: null, ...figures(1, '3.00', '0.00', '3.00', '0.00', '0.00', 0) },
            ],
            total: figures(4, '3.30', '5.00', '3.20', '0.00', '0.10', 2),
        },
        {
            date: '2027-06-05',
            tills: [{ tillId: 7, till: 'Bar', ...figures(1, '2.50', '0.00', '0.00', '2.50', '0.00', 0) }],
            total: figures(1, '2.50', '0.00', '0.00', '2.50', '0.00', 0),
        },
    ],
    total: figures(5, '5.80', '5.00', '3.20', '2.50', '0.10', 2),
};

const rows = (table: VueWrapper['element'] | Element) =>
    [...table.querySelectorAll('tr')].map((tr) => [...tr.querySelectorAll('th, td')].map((cell) => cell.textContent!.trim()));

describe('CassaSummary', () => {
    afterEach(() => vi.restoreAllMocks());

    it('lays out a table per serata, a row per till, and the serata total', () => {
        const wrapper = mount(CassaSummary, { props });

        const [friday, saturday] = wrapper.findAll('table');
        expect(rows(friday.element)).toEqual([
            ['Cassa', 'Ordini', 'Pagato', 'Da pagare', 'Contanti', 'Carta', 'Misto', 'Cambi'],
            ['Bar', '3', '€ 0.30', '€ 5.00', '€ 0.20', '€ 0.00', '€ 0.10', '2'],
            ['Senza cassa', '1', '€ 3.00', '€ 0.00', '€ 3.00', '€ 0.00', '€ 0.00', '0'],
            ['Totale serata', '4', '€ 3.30', '€ 5.00', '€ 3.20', '€ 0.00', '€ 0.10', '2'],
        ]);
        // One till alone needs no total under it.
        expect(rows(saturday.element)).toHaveLength(2);
    });

    it('names each serata after the day it starts', () => {
        const wrapper = mount(CassaSummary, { props });

        expect(wrapper.findAll('h2').map((h) => h.text())).toEqual([
            "Tutto l'evento",
            'venerdì 4 giugno',
            'sabato 5 giugno',
            'Connessione di cassa e comande',
        ]);
    });

    it('sums the whole event, per method too', () => {
        const wrapper = mount(CassaSummary, { props });

        const total = wrapper.find('section[aria-labelledby="summary-total"]');
        expect([...total.element.querySelectorAll('dd')].map((dd) => dd.textContent!.trim())).toEqual(['€ 5.80', '€ 5.00', '5', '2']);
        expect(total.text()).toContain('Contanti € 3.20 · Carta € 2.50 · Misto € 0.10');
    });

    it('says it is not a fiscal document, and prints', async () => {
        const print = vi.spyOn(window, 'print').mockImplementation(() => {});
        const wrapper = mount(CassaSummary, { props });

        expect(wrapper.text()).toContain('Documento non fiscale.');
        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Stampa')!
            .trigger('click');

        expect(print).toHaveBeenCalledTimes(1);
    });

    it('says when nothing was sold yet', () => {
        const wrapper = mount(CassaSummary, { props: { ...props, serate: [], total: figures(0, '0.00', '0.00', '0.00', '0.00', '0.00', 0) } });

        expect(wrapper.text()).toContain('Ancora nessun ordine in questo evento');
        expect(wrapper.find('table').exists()).toBe(false);
        expect(wrapper.findAll('button')).toHaveLength(0);
    });

    it('says when there is no event', () => {
        const wrapper = mount(CassaSummary, { props: { ...props, event: null, serate: [] } });

        expect(wrapper.text()).toContain('Nessun evento selezionato');
        expect(wrapper.find('table').exists()).toBe(false);
        expect(wrapper.find('a[href="/cassa/connessione.csv"]').exists()).toBe(false);
    });

    // D31: the data on which an offline till is decided (step 3.2).
    it('links the connection data of the event, sold or not', () => {
        for (const serate of [props.serate, []]) {
            const link = mount(CassaSummary, { props: { ...props, serate } }).find('a[href="/cassa/connessione.csv"]');

            expect(link.text()).toBe('Scarica i dati di connessione (CSV)');
        }
    });
});
