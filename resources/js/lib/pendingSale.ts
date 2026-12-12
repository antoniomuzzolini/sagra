/**
 * A sale the expired session refused (419, step 4.3), kept across a page
 * reload so the till sends it again from the new page, with the same
 * client_uuid (step 4.1). One at a time, in this browser only.
 */
export interface PendingSale<Line> {
    eventId: number;
    tillId: number | null;
    cartId: string;
    cart: Line[];
    // Step 4.4; missing in a sale kept by a page from before it.
    paymentMethod?: string;
    receiptNumber?: string;
    savedAt: number;
}

const KEY = 'fieste.cassa.pendingSale';

/** Older than this, the sale is dropped: the customer has long gone, or it was rung up again. */
export const PENDING_SALE_TTL = 10 * 60 * 1000;

/** False when the browser keeps nothing (private mode, storage full). */
export function savePendingSale<Line>(sale: PendingSale<Line>): boolean {
    try {
        localStorage.setItem(KEY, JSON.stringify(sale));
        return true;
    } catch {
        return false;
    }
}

/**
 * The pending sale of this event, if there is a recent one. Taken out of
 * storage either way, so it is sent once at most.
 */
export function takePendingSale<Line>(eventId: number | undefined, now = Date.now()): PendingSale<Line> | null {
    let raw: string | null;
    try {
        raw = localStorage.getItem(KEY);
        localStorage.removeItem(KEY);
    } catch {
        return null;
    }
    if (raw === null) return null;

    try {
        const sale = JSON.parse(raw) as PendingSale<Line>;
        const fresh = typeof sale.savedAt === 'number' && sale.savedAt <= now && now - sale.savedAt <= PENDING_SALE_TTL;
        const whole = typeof sale.cartId === 'string' && Array.isArray(sale.cart) && sale.cart.length > 0;
        return fresh && whole && sale.eventId === eventId ? sale : null;
    } catch {
        return null;
    }
}

/** A full reload: a new session and a new CSRF cookie. Its own function, so tests can replace it. */
export function reloadPage(): void {
    window.location.reload();
}
