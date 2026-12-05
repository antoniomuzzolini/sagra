import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Login from './Login.vue';

/**
 * Organizers and area managers always sign in with a password (D26), and
 * the recovery email sends whoever forgot it to the link on this page.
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
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, post: vi.fn(), reset: vi.fn() }),
}));

// The template's route() is Ziggy's global property.
const show = (canResetPassword: boolean) =>
    mount(Login, { props: { canResetPassword, canRegister: false }, global: { mocks: { route: (name: string) => `/${name}` } } });

const forgotLink = (wrapper: ReturnType<typeof show>) => wrapper.findAll('a').find((a) => a.text() === 'Password dimenticata?');

describe('Login', () => {
    it('links «Password dimenticata?» to the reset request', () => {
        expect(forgotLink(show(true))?.attributes('href')).toBe('/password.request');
    });

    it('hides the link when password resets are off', () => {
        expect(forgotLink(show(false))).toBeUndefined();
    });
});
