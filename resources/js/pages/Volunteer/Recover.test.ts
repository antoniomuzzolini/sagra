import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Recover from './Recover.vue';

/**
 * Where a volunteer asks for a new link, the privacy notice is a click
 * away: the generic one, as the association isn't known yet.
 *
 * @see docs/review/03-roadmap.md step 8
 */

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    usePage: () => ({ props: { flash: {} } }),
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, post: vi.fn() }),
}));

describe('Recover', () => {
    it('links the privacy notice', () => {
        const wrapper = mount(Recover, { global: { mocks: { route: (name: string) => `/${name}` } } });

        expect(wrapper.get('a[href="/privacy.show"]').text()).toBe('Informativa sulla privacy');
    });
});
