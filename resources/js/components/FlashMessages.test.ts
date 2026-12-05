import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import FlashMessages from './FlashMessages.vue';

/**
 * The layout's messages (D35): a broken domain rule and the outcome of an
 * action, each closable until the next visit.
 *
 * @see docs/review/03-roadmap.md step 1.2
 */

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

const visit = (props: { errors?: Record<string, string>; success?: string | null }) => {
    page.props = reactive({ errors: props.errors ?? {}, flash: { success: props.success ?? null } });
};

describe('FlashMessages', () => {
    beforeEach(() => visit({}));

    it('shows nothing without a message', () => {
        expect(mount(FlashMessages).html()).toBe('<!--v-if-->');
    });

    it('shows a broken domain rule as an alert', () => {
        visit({ errors: { domain: 'Le fasi non possono sovrapporsi.' } });
        const alert = mount(FlashMessages).find('[role="alert"]');

        expect(alert.text()).toBe('Le fasi non possono sovrapporsi.');
    });

    it('leaves field errors to their forms', () => {
        visit({ errors: { name: 'Il nome è obbligatorio.' } });

        expect(mount(FlashMessages).text()).toBe('');
    });

    it('shows the outcome of an action', () => {
        visit({ success: 'Notifica di prova inviata: arriva a momenti.' });

        expect(mount(FlashMessages).find('[role="status"]').text()).toBe('Notifica di prova inviata: arriva a momenti.');
    });

    it('closes a message until the next visit brings one', async () => {
        page.props = reactive({ errors: {}, flash: { success: 'Fatto.' } });
        const wrapper = mount(FlashMessages);

        await wrapper.find('[aria-label="Chiudi il messaggio"]').trigger('click');
        expect(wrapper.find('[role="status"]').exists()).toBe(false);

        // A partial reload keeps the same flash: still closed.
        (page.props as { items?: unknown[] }).items = [];
        await nextTick();
        expect(wrapper.find('[role="status"]').exists()).toBe(false);

        // A new visit flashes again.
        (page.props as { flash: unknown }).flash = { success: 'Fatto.' };
        await nextTick();
        expect(wrapper.find('[role="status"]').text()).toBe('Fatto.');
    });
});
