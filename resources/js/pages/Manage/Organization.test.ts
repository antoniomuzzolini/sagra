import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, reactive } from 'vue';
import Organization from './Organization.vue';

/**
 * The organization's settings: the switch for an external cash register
 * (D32), the rest as it was.
 *
 * @see docs/review/03-roadmap.md step 4.4
 */

const forms = vi.hoisted(() => [] as Record<string, unknown>[]);

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    router: { post: vi.fn() },
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, put: vi.fn() });
        forms.push(form);
        return form;
    },
}));
vi.mock('@/lib/push', () => ({ enablePush: vi.fn(), pushSupported: () => false }));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({
        props: ['breadcrumbs'],
        setup:
            (_, { slots }) =>
            () =>
                slots.default?.(),
    }),
}));

const props = (externalReceipts: boolean) => ({
    organization: { name: 'Pro Loco', notifySeatFreed: true, notifyNewShifts: true, privacyContact: null, externalReceipts },
    channels: { push: false, email: true },
    vapidConfigured: false,
    vapidPublicKey: null,
});

const show = (externalReceipts: boolean) =>
    mount(Organization, { props: props(externalReceipts), global: { mocks: { route: (name: string) => name } } });

const receiptsSwitch = (wrapper: ReturnType<typeof show>) =>
    wrapper
        .findAll('label')
        .find((l) => l.text().includes('Lo scontrino lo emette il vostro registratore di cassa'))!
        .find('button[role="checkbox"]');

describe('Organization', () => {
    beforeEach(() => {
        vi.stubGlobal('route', (name: string) => name);
        forms.length = 0;
    });

    afterEach(() => vi.unstubAllGlobals());

    it('starts from the saved setting, and saves the switch with the rest', async () => {
        const wrapper = show(false);
        const [form] = forms;
        expect(form.external_receipts).toBe(false);
        expect(receiptsSwitch(wrapper).attributes('aria-checked')).toBe('false');

        await receiptsSwitch(wrapper).trigger('click');
        expect(form.external_receipts).toBe(true);

        await wrapper.find('form').trigger('submit');
        expect(form.put).toHaveBeenCalledWith('organization.update', expect.anything());
    });

    it('shows the switch on when the association prints its own receipts', () => {
        const wrapper = show(true);

        expect(forms[0].external_receipts).toBe(true);
        expect(receiptsSwitch(wrapper).attributes('aria-checked')).toBe('true');
        expect(wrapper.text()).toContain('Fieste non emette scontrini fiscali');
    });
});
