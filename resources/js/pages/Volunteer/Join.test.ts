import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Join from './Join.vue';

/**
 * Who signs up through the association's link reads first what it does
 * with their data: the link goes to that association's privacy notice.
 *
 * @see docs/review/03-roadmap.md step 8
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
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, post: vi.fn() }),
}));

const route = (name: string, param?: string) => (param ? `/${name}/${param}` : `/${name}`);

describe('Join', () => {
    it("links the association's privacy notice", () => {
        const wrapper = mount(Join, {
            props: { tenantName: 'Pro Loco Esempio', token: 'tok3n', currentName: null },
            global: { mocks: { route } },
        });

        const link = wrapper.get('a[href="/privacy.join/tok3n"]');
        expect(link.text()).toBe('informativa sulla privacy');
        expect(wrapper.text()).toContain('Cosa fa Pro Loco Esempio dei tuoi dati');
    });
});
