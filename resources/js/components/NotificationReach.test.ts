import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import NotificationReach, { type Reach } from './NotificationReach.vue';

/**
 * Panoramica shows the organizer how many active volunteers the
 * notifications reach, by channel, and what to do about the others.
 *
 * @see docs/review/03-roadmap.md step 3.3
 */

const show = (reach: Reach) => mount(NotificationReach, { props: { reach } });

describe('NotificationReach', () => {
    it('shows the share reached and each channel', () => {
        const text = show({ active: 50, push: 20, emailOnly: 14, none: 16, percent: 68 }).text();

        expect(text).toContain('68%');
        expect(text).toContain('34 su 50 volontari iscritti');
        expect(text).toContain('20 con le notifiche sul telefono');
        expect(text).toContain('14 solo per email');
        expect(text).toContain('16 senza notifiche');
        expect(text).toContain('16 volontari non ricevono promemoria né avvisi: avvisali tu');
    });

    it('speaks of one volunteer in the singular', () => {
        expect(show({ active: 3, push: 2, emailOnly: 0, none: 1, percent: 67 }).text()).toContain('Un volontario non riceve promemoria');
    });

    it('has nothing to ask when everyone is reached', () => {
        const wrapper = show({ active: 4, push: 1, emailOnly: 3, none: 0, percent: 100 });

        expect(wrapper.text()).not.toContain('avvisali tu');
        expect(wrapper.find('.bg-green-500').exists()).toBe(true);
    });
});
