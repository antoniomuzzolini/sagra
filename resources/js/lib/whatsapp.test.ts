import { describe, expect, it } from 'vitest';
import { whatsappNumber, whatsappUrl } from './whatsapp';

/**
 * wa.me wants the international number: until the phones are normalized
 * (step 16), one written without its prefix is taken as Italian.
 *
 * @see docs/review/03-roadmap.md step 12
 */

describe('whatsappNumber', () => {
    it.each([
        ['+39 333 1234567', '393331234567'],
        ['333 1234567', '393331234567'],
        ['333-123.45.67', '393331234567'],
        ['0039 333 1234567', '393331234567'],
        ['39 333 1234567', '393331234567'],
        // A mobile number that starts with 39 is still Italian, without its prefix.
        ['393 1234567', '393931234567'],
        ['06 1234567', '39061234567'],
        ['+41 79 123 45 67', '41791234567'],
    ])('reads %s as %s', (phone, number) => {
        expect(whatsappNumber(phone)).toBe(number);
    });

    it.each([[null], [undefined], [''], ['  '], ['nessuno']])('has no number for %j', (phone) => {
        expect(whatsappNumber(phone)).toBeNull();
    });
});

describe('whatsappUrl', () => {
    it('opens the chat with the number and the text ready', () => {
        expect(whatsappUrl('333 1234567', 'Ciao Ugo! Sei confermato.')).toBe('https://wa.me/393331234567?text=Ciao%20Ugo!%20Sei%20confermato.');
    });

    it('lets the sender pick whom to send it to without a number', () => {
        expect(whatsappUrl(null, 'Registrati qui')).toBe('https://wa.me/?text=Registrati%20qui');
    });

    it('opens the bare chat without a text', () => {
        expect(whatsappUrl('+39 333 1234567')).toBe('https://wa.me/393331234567');
    });
});
