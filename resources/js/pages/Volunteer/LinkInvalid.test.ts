import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import LinkInvalid from './LinkInvalid.vue';

/**
 * A link that no longer opens because the person has an account (D26)
 * sends them to the login, not to the link recovery.
 *
 * @see docs/review/03-roadmap.md step 1.9
 */

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: defineComponent({
        props: ['href'],
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
}));

// The template's route() is Ziggy's global property.
const show = (reason: 'unknown' | 'used' | 'account') =>
    mount(LinkInvalid, { props: { reason }, global: { mocks: { route: (name: string) => `/${name}` } } });

describe('LinkInvalid', () => {
    it('sends an account to the login', () => {
        const wrapper = show('account');

        expect(wrapper.text()).toContain('Tu entri con email e password');
        expect(wrapper.get('a').attributes('href')).toBe('/login');
    });

    it('sends a volunteer to the link recovery', () => {
        const wrapper = show('used');

        expect(wrapper.text()).toContain('Questo link è già stato usato');
        expect(wrapper.get('a').attributes('href')).toBe('/volunteer.recover');
    });
});
