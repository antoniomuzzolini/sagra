import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import AppLayout from './AppLayout.vue';

/**
 * Every page of the app shows the layout's messages above its content.
 *
 * @see docs/review/03-roadmap.md step 1.2
 */

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: reactive({ errors: { domain: 'Le fasi non possono sovrapporsi.' }, flash: { success: null } }) }),
}));
vi.mock('@/layouts/app/AppSidebarLayout.vue', () => ({
    default: defineComponent({
        props: ['breadcrumbs'],
        setup:
            (_, { slots }) =>
            () =>
                h('main', slots.default?.()),
    }),
}));

describe('AppLayout', () => {
    it('shows the messages above the page', () => {
        const wrapper = mount(AppLayout, { slots: { default: () => h('p', { id: 'page' }, 'Pagina') } });

        const main = wrapper.find('main').element;
        expect(main.querySelector('[role="alert"]')?.textContent).toContain('Le fasi non possono sovrapporsi.');
        expect(main.lastElementChild?.id).toBe('page');
    });
});
