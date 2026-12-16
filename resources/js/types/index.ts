import type { PageProps } from '@inertiajs/core';
import type { LucideIcon } from 'lucide-vue-next';

export type UserRole = 'organizer' | 'manager' | 'volunteer';

export interface Auth {
    /** Null for a guest. */
    user: User | null;
    role: UserRole | null;
}

export interface EventOption {
    id: number;
    name: string;
}

export interface CurrentEvent extends EventOption {
    /** The person only reads it: a role of an edition that closed (D27). */
    readOnly: boolean;
}

export interface EventContext {
    current: CurrentEvent | null;
    options: EventOption[];
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon;
    isActive?: boolean;
}

export interface MagicLinkFlash {
    personId: number;
    personName: string;
    personPhone: string | null;
    url: string;
}

export interface AccountInviteFlash {
    personId: number;
    personName: string;
    personPhone: string | null;
    email: string | null;
    url: string;
}

/**
 * The props every page receives: HandleInertiaRequests::share(), whose keys
 * SharedPropsTest freezes. Inertia adds `errors`.
 */
export interface SharedData extends PageProps {
    name: string;
    auth: Auth;
    flash: {
        magicLink: MagicLinkFlash | null;
        accountInvite: AccountInviteFlash | null;
        recoveryRequested: boolean | null;
        /** The outcome of an action, shown by FlashMessages. */
        success: string | null;
    };
    eventContext: EventContext | null;
    /** Module keys enabled on the current event (D21). */
    modules: string[];
}

/**
 * `auth.user`: the signed-in person, with only what the frontend reads
 * (ADR-010). HandleInertiaRequests::user() builds it, and SharedPropsTest
 * checks these exact keys.
 */
export interface User {
    id: number;
    name: string;
    /** Volunteers who sign in with a magic link may have none. */
    email: string | null;
    email_verified_at: string | null;
}

export type BreadcrumbItemType = BreadcrumbItem;
