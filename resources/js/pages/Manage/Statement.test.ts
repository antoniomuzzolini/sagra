import { mount, type VueWrapper } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import Statement from './Statement.vue';

/**
 * The statement of an event (D32): the sections the server draws up, laid
 * out, with the totals, the balance, and the CSV and PDF to download.
 *
 * @see docs/review/03-roadmap.md step 4.6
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

const income = {
    kind: 'income',
    title: 'Entrate della cassa',
    lines: [
        { date: '2027-06-04', item: 'Incassi della cassa', detail: 'Contanti', amount: '15.50' },
        { date: '2027-06-05', item: 'Incassi della cassa', detail: 'Misto', amount: '10.00' },
    ],
    total: '25.50',
    notes: ['2 ordini sono ancora da pagare, per 8,25 €: non sono tra le entrate.'],
};
const expenses = {
    kind: 'expense',
    title: 'Uscite: forniture',
    lines: [
        { date: '2027-06-02', item: 'Gazebo', detail: 'Noleggio', amount: '1234.50' },
        { date: null, item: 'Pane', detail: 'Acquisto · Forno Rossi', amount: '40.00' },
    ],
    total: '1274.50',
    notes: [],
};

const event = { id: 1, name: 'Sagra della Polenta' };

function page(statement: unknown, ev: typeof event | null = event) {
    return mount(Statement, { props: { event: ev, statement } as never });
}

// A cell's text, with the detail under the item after a « | ».
const cell = (el: Element) =>
    [...el.childNodes]
        .filter((n) => n.nodeType !== Node.COMMENT_NODE)
        .map((n) => n.textContent!.trim())
        .filter(Boolean)
        .join(' | ');
const rows = (table: Element) => [...table.querySelectorAll('tr')].map((tr) => [...tr.querySelectorAll('th, td')].map(cell));
const totals = (wrapper: VueWrapper) => wrapper.findAll('dl > div').map((d) => [d.find('dt').text(), d.find('dd').text()]);

describe('Statement', () => {
    it('lays out each section with its lines, total and notes, and the balance', () => {
        const wrapper = page({ sections: [income, expenses], income: '25.50', expenses: '1274.50', balance: '-1249.00' });

        expect(totals(wrapper)).toEqual([
            ['Entrate', '€ 25,50'],
            ['Uscite', '€ 1.274,50'],
            ['Saldo', '€ -1.249,00'],
        ]);
        // A balance in the red shows it.
        expect(wrapper.findAll('dd')[2].classes()).toContain('text-destructive');

        const [first, second] = wrapper.findAll('section');
        expect(first.find('h2').text()).toBe('Entrate della cassa');
        expect(rows(first.find('table').element)).toEqual([
            ['Data', 'Voce', 'Importo'],
            ['04/06/2027', 'Incassi della cassa | Contanti', '€ 15,50'],
            ['05/06/2027', 'Incassi della cassa | Misto', '€ 10,00'],
            ['Totale', '€ 25,50'],
        ]);
        expect(first.text()).toContain('2 ordini sono ancora da pagare, per 8,25 €: non sono tra le entrate.');

        expect(second.find('h2').text()).toBe('Uscite: forniture');
        expect(rows(second.find('table').element)).toEqual([
            ['Data', 'Voce', 'Importo'],
            ['02/06/2027', 'Gazebo | Noleggio', '€ 1.234,50'],
            ['Senza data', 'Pane | Acquisto · Forno Rossi', '€ 40,00'],
            ['Totale', '€ 1.274,50'],
        ]);
    });

    it('leaves out a detail a line does not have', () => {
        const line = { date: '2027-06-05', item: 'Offerta libera', detail: null, amount: '50.00' };
        const wrapper = page({ sections: [{ ...income, lines: [line], total: '50.00' }], income: '50.00', expenses: '0.00', balance: '50.00' });

        expect(wrapper.findAll('tbody span')).toHaveLength(0);
        expect(rows(wrapper.find('table').element)[1]).toEqual(['05/06/2027', 'Offerta libera', '€ 50,00']);
    });

    it('keeps a balance in the black plain', () => {
        const wrapper = page({ sections: [income], income: '25.50', expenses: '0.00', balance: '25.50' });

        expect(wrapper.findAll('dd')[2].classes()).not.toContain('text-destructive');
        expect(wrapper.findAll('section')).toHaveLength(1);
    });

    it('links the CSV and the PDF for download', () => {
        const links = page({ sections: [income], income: '25.50', expenses: '0.00', balance: '25.50' }).findAll('a');

        expect(links.map((a) => [a.text(), a.attributes('href')])).toEqual([
            ['Scarica CSV', '/rendiconto/csv'],
            ['Scarica PDF', '/rendiconto/pdf'],
        ]);
    });

    it('says when a section has no lines', () => {
        const wrapper = page({ sections: [{ ...expenses, lines: [], total: '0.00' }], income: '0.00', expenses: '0.00', balance: '0.00' });

        expect(wrapper.find('section table').exists()).toBe(false);
        expect(wrapper.find('section').text()).toContain('Nessuna voce.');
    });

    it('asks for a module with money in it when there is none', () => {
        const wrapper = page({ sections: [], income: '0.00', expenses: '0.00', balance: '0.00' });

        expect(wrapper.text()).toContain('attiva almeno uno dei due moduli');
        expect(wrapper.find('dl').exists()).toBe(false);
        // The files are still there: empty, but the association may want them.
        expect(wrapper.findAll('a')).toHaveLength(2);
    });

    it('asks for an event when there is none, with nothing to download', () => {
        const wrapper = page(null, null);

        expect(wrapper.text()).toContain('Nessun evento selezionato');
        expect(wrapper.findAll('a')).toHaveLength(0);
    });
});
