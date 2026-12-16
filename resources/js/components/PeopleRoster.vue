<script setup lang="ts">
import Avatar from '@/components/Avatar.vue';
import Pill from '@/components/Pill.vue';
import { Input } from '@/components/ui/input';
import { Search } from 'lucide-vue-next';
import { computed, ref, useSlots, type Slots } from 'vue';

export type PersonRole = 'organizer' | 'manager' | 'volunteer';

export interface PersonRosterRow {
    id: number;
    name: string;
    phone: string | null;
    email: string | null;
    role: PersonRole;
    areas: string[];
    shiftsCount: number;
    hasAccount: boolean;
    getsLinks: boolean;
    hasLink: boolean;
    linkLastUsedAt: string | null;
    linkRequested: boolean;
    /** Phone and email come masked, and there is something to show (ADR-010). */
    contactHidden: boolean;
    /** Manager's roster only: here for the department's past editions, not this one (D28). */
    veteran?: boolean;
}

export interface RosterContact {
    phone: string | null;
    email: string | null;
}

// The roster table, shared by the organizer's people page and the area
// manager's scoped view. Row actions (link, edit, delete) are injected via
// an #actions slot — without it the table is read-only and drops the column.
// The manager's view gets masked contacts and a `reveal` that fetches one
// person's: "mostra" calls it, and the row shows them from then on.
const props = defineProps<{ people: PersonRosterRow[]; reveal?: (id: number) => Promise<RosterContact> }>();

// Typed by hand: inferred, it would depend on the template that reads it.
const slots: Slots = useSlots();
const hasActions = computed(() => !!slots.actions);

const roleLabels: Record<PersonRole, string> = {
    organizer: 'Organizzatore',
    manager: 'Responsabile',
    volunteer: 'Volontario',
};
const roleBadgeClass: Record<PersonRole, string> = {
    organizer: 'bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-100',
    manager: 'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-100',
    volunteer: 'bg-muted text-muted-foreground',
};

// A single, honest "stato" derived from access state (D16/D17): what an
// organizer can act on. Participation lives in the "Turni" column.
function statusOf(p: PersonRosterRow): { label: string; variant: 'good' | 'warn' | 'neutral' } {
    if (p.linkRequested) return { label: 'Da ricontattare', variant: 'warn' };
    // Accounts sign in with email and password, not with a link (D26).
    if (!p.getsLinks) return p.hasAccount ? { label: 'Attivo', variant: 'good' } : { label: 'Account da attivare', variant: 'warn' };
    if (!p.hasLink) return { label: 'Da invitare', variant: 'neutral' };
    if (!p.linkLastUsedAt) return { label: 'Invitato', variant: 'warn' };
    return { label: 'Attivo', variant: 'good' };
}

const revealed = ref<Record<number, RosterContact>>({});
const revealErrors = ref<Record<number, string>>({});

function contactOf(p: PersonRosterRow): string {
    const contact = revealed.value[p.id] ?? p;
    return [contact.phone, contact.email].filter(Boolean).join(' · ');
}

function canReveal(p: PersonRosterRow): boolean {
    return p.contactHidden && props.reveal !== undefined && revealed.value[p.id] === undefined;
}

async function show(p: PersonRosterRow) {
    delete revealErrors.value[p.id];
    try {
        revealed.value[p.id] = await props.reveal!(p.id);
    } catch {
        revealErrors.value[p.id] = 'Non riesco a mostrare il contatto: riprova.';
    }
}

const search = ref('');
const areaFilter = ref('');
const allAreas = computed(() => Array.from(new Set(props.people.flatMap((p) => p.areas))).sort());

const filteredPeople = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.people.filter((p) => {
        const matchesQuery = !q || [p.name, p.phone, p.email].some((v) => v?.toLowerCase().includes(q));
        const matchesArea = !areaFilter.value || p.areas.includes(areaFilter.value);
        return matchesQuery && matchesArea;
    });
});

const gridCols = computed(() =>
    hasActions.value
        ? 'sm:grid-cols-[minmax(0,2fr)_minmax(0,1.8fr)_3.5rem_7rem_7rem_auto]'
        : 'sm:grid-cols-[minmax(0,2fr)_minmax(0,1.8fr)_3.5rem_7rem_7rem]',
);
</script>

<template>
    <div class="grid gap-3">
        <!-- Toolbar: search + area filter -->
        <div class="flex flex-wrap items-center gap-2">
            <div class="relative min-w-0 flex-1">
                <Search class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <Input v-model="search" placeholder="Cerca per nome, telefono o email…" class="pl-8" />
            </div>
            <select
                v-if="allAreas.length"
                v-model="areaFilter"
                class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                aria-label="Filtra per area"
            >
                <option value="">Tutte le aree</option>
                <option v-for="area in allAreas" :key="area" :value="area">{{ area }}</option>
            </select>
        </div>

        <div class="overflow-hidden rounded-xl border">
            <div class="hidden gap-3 border-b bg-muted/40 px-3 py-2 text-xs font-medium text-muted-foreground sm:grid" :class="gridCols">
                <div>Volontario</div>
                <div>Aree</div>
                <div>Turni</div>
                <div>Ruolo</div>
                <div>Stato</div>
                <div v-if="hasActions" class="text-right">Azioni</div>
            </div>

            <div class="divide-y">
                <div
                    v-for="person in filteredPeople"
                    :key="person.id"
                    class="flex flex-col gap-2 p-3 sm:grid sm:items-center sm:gap-x-3 sm:gap-y-0 sm:py-2"
                    :class="gridCols"
                >
                    <!-- Volontario: name + contact, with role/status badges
                         alongside on mobile (they get their own columns on ≥sm). -->
                    <div class="flex min-w-0 items-start justify-between gap-2 sm:items-center">
                        <div class="flex min-w-0 items-center gap-2">
                            <Avatar :name="person.name" :size="32" />
                            <div class="min-w-0">
                                <div class="flex min-w-0 items-center gap-1.5">
                                    <span class="truncate font-medium">{{ person.name }}</span>
                                    <Pill
                                        v-if="person.veteran"
                                        class="shrink-0"
                                        title="Ha lavorato nel reparto in una delle ultime tre edizioni, non ancora in questa"
                                    >
                                        Edizioni passate
                                    </Pill>
                                </div>
                                <div class="flex min-w-0 items-center gap-1 text-xs text-muted-foreground">
                                    <span class="truncate">{{ contactOf(person) || '—' }}</span>
                                    <button
                                        v-if="canReveal(person)"
                                        type="button"
                                        class="-my-1 shrink-0 px-1 py-1 font-medium text-foreground underline underline-offset-2"
                                        :aria-label="`Mostra i contatti di ${person.name}`"
                                        @click="show(person)"
                                    >
                                        mostra
                                    </button>
                                </div>
                                <p v-if="revealErrors[person.id]" class="text-xs text-red-600">{{ revealErrors[person.id] }}</p>
                            </div>
                        </div>
                        <div class="flex shrink-0 items-center gap-1 sm:hidden">
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium" :class="roleBadgeClass[person.role]">
                                {{ roleLabels[person.role] }}
                            </span>
                        </div>
                    </div>

                    <!-- Aree -->
                    <div class="flex flex-wrap items-center gap-1">
                        <span class="text-sm text-muted-foreground sm:hidden">Aree: </span>
                        <span v-for="area in person.areas" :key="area" class="inline-flex items-center rounded-full bg-muted px-2 py-0.5 text-xs">
                            {{ area }}
                        </span>
                        <span v-if="!person.areas.length" class="text-xs text-muted-foreground">—</span>
                    </div>

                    <!-- Turni -->
                    <div class="text-sm">
                        <span class="text-muted-foreground sm:hidden">Turni: </span>
                        <span :class="person.shiftsCount === 0 ? 'text-muted-foreground' : 'font-semibold'">{{ person.shiftsCount }}</span>
                    </div>

                    <!-- Ruolo (own column on ≥sm; shown next to the name on mobile) -->
                    <div class="hidden sm:block">
                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium" :class="roleBadgeClass[person.role]">
                            {{ roleLabels[person.role] }}
                        </span>
                    </div>

                    <!-- Stato -->
                    <div>
                        <span class="text-muted-foreground sm:hidden">Stato: </span>
                        <Pill :variant="statusOf(person).variant">{{ statusOf(person).label }}</Pill>
                    </div>

                    <!-- Azioni (injected): wrap on mobile so nothing overflows -->
                    <div v-if="hasActions" class="flex flex-wrap items-center gap-1 border-t pt-2 sm:justify-end sm:border-t-0 sm:pt-0">
                        <slot name="actions" :person="person" />
                    </div>
                </div>

                <p v-if="filteredPeople.length === 0" class="p-4 text-center text-sm text-muted-foreground">
                    Nessuna persona trovata con questi filtri.
                </p>
            </div>
        </div>
    </div>
</template>
