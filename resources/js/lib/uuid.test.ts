import { describe, expect, it } from 'vitest';
import { uuid } from './uuid';

/**
 * The cart's id the till sends with a sale (step 4.1): the server checks
 * the format, and two carts must never share one.
 */
describe('uuid', () => {
    it('is a version 4 UUID', () => {
        for (let i = 0; i < 50; i++) {
            expect(uuid()).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        }
    });

    it('is a new one every time', () => {
        const ids = new Set(Array.from({ length: 1000 }, () => uuid()));

        expect(ids.size).toBe(1000);
    });
});
