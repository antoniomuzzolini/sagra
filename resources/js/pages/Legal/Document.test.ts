import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Document from './Document.vue';

/**
 * A legal document as the server renders it, with its version when it has
 * one (the terms and the DPA do, the privacy notice doesn't).
 *
 * @see docs/review/03-roadmap.md step 8
 */

vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null } }));

describe('Document', () => {
    it('shows the rendered document and its version', () => {
        const wrapper = mount(Document, { props: { title: 'Termini', html: '<h1>Termini del servizio</h1><p>Testo</p>', version: '2027-01' } });

        expect(wrapper.get('h1').text()).toBe('Termini del servizio');
        expect(wrapper.text()).toContain('Versione 2027-01');
    });

    it('shows no version for the privacy notice', () => {
        const wrapper = mount(Document, { props: { title: 'Informativa', html: '<h1>Informativa</h1>', version: null } });

        expect(wrapper.text()).not.toContain('Versione');
    });
});
