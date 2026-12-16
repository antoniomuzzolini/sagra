import type { route as routeFn } from 'ziggy-js';

// The `route()` that the @routes Blade directive puts on window, typed as
// Ziggy's own: with all its overloads, a single parameter included
// (`route('events.show', event.id)`).
declare global {
    const route: typeof routeFn;
}

declare module 'vue' {
    interface ComponentCustomProperties {
        route: typeof routeFn;
    }
}
