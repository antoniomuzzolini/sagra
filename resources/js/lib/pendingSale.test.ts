import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { PENDING_SALE_TTL, savePendingSale, takePendingSale } from './pendingSale';

/**
 * The sale kept across the reload after a 419.
 *
 * @see docs/review/03-roadmap.md step 4.3
 */

const KEY = 'fieste.cassa.pendingSale';
const NOW = 1_800_000_000_000;
const sale = (over: Record<string, unknown> = {}) => ({
    eventId: 1,
    tillId: 7,
    cartId: '0b6f2c1e-8a4d-4f3b-9c2a-1d5e7f9a0b3c',
    cart: [{ productId: 1, quantity: 2 }],
    savedAt: NOW,
    ...over,
});

describe('pendingSale', () => {
    beforeEach(() => localStorage.clear());
    afterEach(() => vi.restoreAllMocks());

    it('gives back a recent sale of the event, once', () => {
        expect(savePendingSale(sale())).toBe(true);

        expect(takePendingSale(1, NOW + 60_000)).toEqual(sale());
        expect(takePendingSale(1, NOW + 60_000)).toBeNull();
    });

    it('drops a sale older than ten minutes, or from the future', () => {
        savePendingSale(sale());
        expect(takePendingSale(1, NOW + PENDING_SALE_TTL)).toEqual(sale());

        savePendingSale(sale());
        expect(takePendingSale(1, NOW + PENDING_SALE_TTL + 1)).toBeNull();
        expect(localStorage.getItem(KEY)).toBeNull();

        savePendingSale(sale());
        expect(takePendingSale(1, NOW - 1)).toBeNull();
    });

    it('drops the sale of another event, or of no event', () => {
        savePendingSale(sale());
        expect(takePendingSale(2, NOW)).toBeNull();
        expect(localStorage.getItem(KEY)).toBeNull();

        savePendingSale(sale());
        expect(takePendingSale(undefined, NOW)).toBeNull();
    });

    it('drops what is not a whole sale', () => {
        for (const raw of ['not json', 'null', '{}', JSON.stringify(sale({ cart: [] })), JSON.stringify(sale({ cartId: 3 }))]) {
            localStorage.setItem(KEY, raw);
            expect(takePendingSale(1, NOW)).toBeNull();
            expect(localStorage.getItem(KEY)).toBeNull();
        }
    });

    it('keeps nothing, and says so, when the browser keeps nothing', () => {
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('QuotaExceededError');
        });
        expect(savePendingSale(sale())).toBe(false);

        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('SecurityError');
        });
        expect(takePendingSale(1, NOW)).toBeNull();
    });
});
