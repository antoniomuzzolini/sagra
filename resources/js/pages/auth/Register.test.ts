import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Register from './Register.vue';

/**
 * With registration closed, an association signs up through an invite
 * (D22): the form sends the invite's token, with the invited email.
 *
 * @see docs/review/03-roadmap.md step 8.0
 */

const forms = vi.hoisted(() => [] as Array<Record<string, unknown> & { post: ReturnType<typeof vi.fn> }>);

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: defineComponent({
        props: ['href'],
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn(), reset: vi.fn() });
        forms.push(form);
        return form;
    },
}));
vi.mock('@/layouts/AuthLayout.vue', () => ({
    default: defineComponent({
        props: ['title', 'description'],
        setup:
            (props, { slots }) =>
            () =>
                h('div', [h('p', props.description), slots.default?.()]),
    }),
}));

// The template's route() is Ziggy's global property; the script's is the global function.
const show = (props: Record<string, unknown> = {}) => {
    vi.stubGlobal('route', (name: string) => `/${name}`);
    forms.length = 0;
    return mount(Register, { props, global: { mocks: { route: (name: string) => `/${name}` } } });
};

describe('Register', () => {
    it('sends the invite with the invited email, which stays as it is', async () => {
        const wrapper = show({ invite: 'tok3n', email: 'anna@proloco.it' });

        expect(wrapper.text()).toContain('Hai ricevuto un invito');
        const email = wrapper.get<HTMLInputElement>('#email');
        expect(email.element.value).toBe('anna@proloco.it');
        expect(email.attributes('readonly')).toBeDefined();

        await wrapper.get('form').trigger('submit');

        expect(forms[0].invite).toBe('tok3n');
        expect(forms[0].email).toBe('anna@proloco.it');
        expect(forms[0].post).toHaveBeenCalledWith('/register', expect.anything());
    });

    /**
     * On Fieste SaaS the association accepts the terms and the DPA (ADR-010).
     *
     * @see docs/review/03-roadmap.md step 8
     */
    it('asks to accept the terms on Fieste SaaS, and sends the answer', async () => {
        const wrapper = show({ invite: 'tok3n', email: 'anna@proloco.it', termsVersion: '2027-01' });

        expect(wrapper.find('a[href="/legal.terms"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/legal.dpa"]').exists()).toBe(true);
        expect(forms[0].terms).toBe(false);

        await wrapper.get('button[role="checkbox"]').trigger('click');
        await wrapper.get('form').trigger('submit');

        expect(forms[0].terms).toBe(true);
        expect(forms[0].post).toHaveBeenCalledWith('/register', expect.anything());
    });

    it('asks nothing of a self-hosted instance, and links the privacy notice', () => {
        const wrapper = show();

        expect(wrapper.find('button[role="checkbox"]').exists()).toBe(false);
        expect(wrapper.find('a[href="/legal.terms"]').exists()).toBe(false);
        expect(wrapper.find('a[href="/privacy.show"]').exists()).toBe(true);
    });

    it('leaves the email free without an invite', () => {
        const wrapper = show();

        expect(wrapper.text()).not.toContain('Hai ricevuto un invito');
        expect(wrapper.get('#email').attributes('readonly')).toBeUndefined();
        expect(forms[0].invite).toBe('');
    });
});
