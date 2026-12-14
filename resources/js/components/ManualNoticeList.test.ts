import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ManualNoticeList, { type ManualNotice } from './ManualNoticeList.vue';

/**
 * The list "da avvisare" of Gestione turni (ADR-009 B): whom a reminder, a
 * confirmation or a cancelled shift could not reach, with the WhatsApp
 * message ready and "Fatto".
 *
 * @see docs/review/03-roadmap.md step 12
 */

const { router } = vi.hoisted(() => ({ router: { post: vi.fn() } }));

vi.mock('@inertiajs/vue3', () => ({ router }));

const notice = (id: number, overrides: Partial<ManualNotice> = {}): ManualNotice => ({
    id,
    kind: 'confirmed',
    area: 'Cucina',
    personName: 'Ugo',
    personPhone: '333 1234567',
    message: 'Sei confermato per il turno di Cucina di sabato 10 luglio, ore 18:00–22:00.',
    ...overrides,
});

const show = (notices: ManualNotice[]) => mount(ManualNoticeList, { props: { notices } });

describe('ManualNoticeList', () => {
    beforeEach(() => vi.stubGlobal('route', (name: string, id: number) => `${name}:${id}`));
    afterEach(() => {
        vi.unstubAllGlobals();
        router.post.mockClear();
    });

    it('shows nothing when there is no one to tell', () => {
        expect(show([]).html()).toBe('<!--v-if-->');
    });

    it('shows each person, what to tell them and where', () => {
        const text = show([
            notice(1),
            notice(2, { kind: 'reminder', personName: 'Ada', area: 'Bar', message: 'Ti ricordiamo il tuo turno di domani in Bar.' }),
            notice(3, { kind: 'cancelled', personName: 'Teo' }),
        ]).text();

        expect(text).toContain('Da avvisare (3)');
        expect(text).toContain('Ugo');
        expect(text).toContain('Conferma');
        expect(text).toContain('Sei confermato per il turno di Cucina di sabato 10 luglio, ore 18:00–22:00.');
        expect(text).toContain('Ada');
        expect(text).toContain('Promemoria');
        expect(text).toContain('Bar');
        expect(text).toContain('Turno annullato');
    });

    it('opens WhatsApp with the message ready, on the Italian number', () => {
        const link = show([notice(1)]).find('a');

        expect(link.text()).toContain('Scrivi su WhatsApp');
        expect(link.attributes('href')).toBe(
            'https://wa.me/393331234567?text=' +
                encodeURIComponent('Ciao Ugo! Sei confermato per il turno di Cucina di sabato 10 luglio, ore 18:00–22:00.'),
        );
        expect(link.attributes('target')).toBe('_blank');
    });

    it('says to tell in person whoever has no phone', () => {
        const wrapper = show([notice(1, { personPhone: null })]);

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.text()).toContain('Nessun telefono: avvisalo di persona.');
    });

    it('marks an entry done', async () => {
        const wrapper = show([notice(1), notice(2)]);

        await wrapper
            .findAll('button')
            .filter((button) => button.text().includes('Fatto'))[1]
            .trigger('click');

        expect(router.post).toHaveBeenCalledOnce();
        expect(router.post).toHaveBeenCalledWith('volunteer.notices.done:2', {}, { preserveScroll: true });
    });
});
