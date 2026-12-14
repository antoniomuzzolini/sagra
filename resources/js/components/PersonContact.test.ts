import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import PersonContact from './PersonContact.vue';

/**
 * Tapping a volunteer's name opens the ways to reach them. WhatsApp gets
 * the international number: one written without its prefix is taken as
 * Italian (lib/whatsapp).
 *
 * @see docs/review/03-roadmap.md step 12
 */

async function open(phone: string | null, email: string | null = null) {
    const wrapper = mount(PersonContact, { props: { name: 'Ugo', phone, email }, attachTo: document.body });
    await wrapper.find('button').trigger('click');
    await nextTick();

    return wrapper;
}

const links = () => Array.from(document.body.querySelectorAll('a')).map((link) => link.getAttribute('href'));

describe('PersonContact', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('calls and writes on WhatsApp to the Italian number', async () => {
        await open('333 123 4567');

        expect(links()).toEqual(['tel:3331234567', 'https://wa.me/393331234567']);
    });

    it('keeps a number that has its prefix', async () => {
        await open('+41 79 123 45 67');

        expect(links()).toContain('https://wa.me/41791234567');
    });

    it('offers only the mail without a phone', async () => {
        await open(null, 'ugo@example.com');

        expect(links()).toEqual(['mailto:ugo@example.com']);
    });

    it('is plain text without any contact', () => {
        const wrapper = mount(PersonContact, { props: { name: 'Ugo', phone: null, email: null } });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.text()).toBe('Ugo');
    });
});
