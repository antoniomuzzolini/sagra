/**
 * WhatsApp links (wa.me). wa.me wants the number in international format,
 * digits only: "333 1234567" alone would read as +33, France. Until the
 * phones are normalized (ADR-004, step 16), a number written without its
 * prefix is taken as Italian, and gets 39 in front.
 *
 * @see docs/review/03-roadmap.md step 12
 */

/** The number as wa.me wants it, or null without one. */
export function whatsappNumber(phone?: string | null): string | null {
    const written = phone?.trim() ?? '';
    const digits = written.replace(/[^0-9]/g, '');

    if (digits === '') {
        return null;
    }
    if (written.startsWith('+')) {
        return digits;
    }
    if (digits.startsWith('00')) {
        return digits.slice(2);
    }

    // An Italian number has at most 10 digits after the 0 or the 3 it starts
    // with: one longer that starts with 39 already has the prefix.
    return digits.startsWith('39') && digits.length > 10 ? digits : `39${digits}`;
}

/**
 * A wa.me link with the text ready: the chat with the number, or without
 * one the picker of whom to send it to.
 */
export function whatsappUrl(phone?: string | null, text?: string): string {
    const query = text ? `?text=${encodeURIComponent(text)}` : '';

    return `https://wa.me/${whatsappNumber(phone) ?? ''}${query}`;
}
