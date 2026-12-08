import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Accept from './Accept.vue';

/**
 * Fieste SaaS: the organizer accepts the terms and the DPA for the
 * association, with both documents a click away.
 *
 * @see docs/review/03-roadmap.md step 8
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
        const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn() });
        forms.push(form);
        return form;
    },
}));

const show = (renewal = false) => {
    vi.stubGlobal('route', (name: string) => `/${name}`);
    forms.length = 0;
    return mount(Accept, {
        props: { association: 'Pro Loco Esempio', version: '2027-01', renewal },
        global: { mocks: { route: (name: string) => `/${name}` } },
    });
};

describe('Accept', () => {
    it('links both documents and sends the ticked box', async () => {
        const wrapper = show();

        expect(wrapper.text()).toContain('Prima di cominciare');
        expect(wrapper.text()).toContain('Pro Loco Esempio');
        expect(wrapper.text()).toContain('2027-01');
        expect(wrapper.find('a[href="/legal.terms"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/legal.dpa"]').exists()).toBe(true);

        await wrapper.get('button[role="checkbox"]').trigger('click');
        await wrapper.get('form').trigger('submit');

        expect(forms[0].terms).toBe(true);
        expect(forms[0].post).toHaveBeenCalledWith('/legal.accept.store');
    });

    it('says when the terms changed', () => {
        expect(show(true).text()).toContain('I termini sono cambiati');
    });
});
