import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import AccountInviteDialog from './AccountInviteDialog.vue';

/**
 * The account invite goes on WhatsApp to the international number: one
 * written without its prefix is taken as Italian (lib/whatsapp).
 *
 * @see docs/review/03-roadmap.md step 12
 */

const flash = vi.hoisted(() => ({ value: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { flash: flash.value } }),
}));

const invite = { personId: 7, personName: 'Lucia', email: 'lucia@example.test', url: 'https://example.test/invite/abc' };

async function links(personPhone: string | null) {
    flash.value = { accountInvite: { ...invite, personPhone } };
    mount(AccountInviteDialog, { attachTo: document.body });
    await nextTick();

    return Array.from(document.body.querySelectorAll('a')).map((link) => link.getAttribute('href'));
}

const text = encodeURIComponent('Ciao Lucia! Attiva il tuo account responsabile impostando una password qui: https://example.test/invite/abc');

describe('AccountInviteDialog', () => {
    afterEach(() => {
        flash.value = {};
        document.body.innerHTML = '';
    });

    it('sends the invite on WhatsApp to the Italian number', async () => {
        expect(await links('333 1234567')).toContain(`https://wa.me/393331234567?text=${text}`);
    });

    it('lets one pick the chat without a phone', async () => {
        expect(await links(null)).toContain(`https://wa.me/?text=${text}`);
    });
});
