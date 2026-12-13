<script setup lang="ts">
import Avatar from '@/components/Avatar.vue';
import PersonContact from '@/components/PersonContact.vue';
import PersonPicker from '@/components/PersonPicker.vue';
import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/vue3';

export interface ModeratedSignup {
    id: number;
    personId: number;
    personName: string;
    personPhone: string | null;
    personEmail: string | null;
    status: 'available' | 'assigned' | 'declined';
    substitutionRequested: boolean;
    overlapsWith: string | null;
}

const props = defineProps<{
    signups: ModeratedSignup[];
    shiftId: number;
    people?: { id: number; name: string }[];
    /** An edition only to read (D27): who signed up, and no action. */
    readOnly?: boolean;
}>();

function moderate(signup: ModeratedSignup, status: ModeratedSignup['status']) {
    router.put(route('volunteer.signups.moderate', signup.id), { status }, { preserveScroll: true });
}

function remove(signup: ModeratedSignup) {
    if (confirm(`Togliere ${signup.personName} da questo turno?`)) {
        router.delete(route('volunteer.signups.remove', signup.id), { preserveScroll: true });
    }
}

// Direct assignment ("ti metto io"): an existing person, or a new one.
function assignExisting(id: number) {
    router.post(route('volunteer.signups.assign', props.shiftId), { person_id: id }, { preserveScroll: true });
}

function assignNew(payload: { name: string; phone: string | null }) {
    router.post(route('volunteer.signups.assign', props.shiftId), payload, { preserveScroll: true });
}
</script>

<template>
    <div v-if="signups.length > 0 || people" class="mt-2 grid gap-1 border-t pt-2">
        <div v-for="signup in signups" :key="signup.id" class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
            <Avatar :name="signup.personName" :size="24" />
            <span class="min-w-0 flex-1 truncate">
                <PersonContact :name="signup.personName" :phone="signup.personPhone" :email="signup.personEmail" />
            </span>
            <template v-if="signup.status === 'available'">
                <span v-if="readOnly" class="text-xs text-muted-foreground">disponibile</span>
                <template v-else>
                    <Button size="sm" @click="moderate(signup, 'assigned')">Conferma</Button>
                    <Button size="sm" variant="ghost" @click="moderate(signup, 'declined')">Rifiuta</Button>
                </template>
            </template>
            <template v-else-if="signup.status === 'assigned'">
                <span class="text-xs font-medium text-green-700 dark:text-green-400">confermato</span>
                <!-- A renouncer frees the seat (the shift goes uncovered or the
                     waiting list steps in); otherwise it's a plain removal. -->
                <Button v-if="!readOnly" size="sm" variant="ghost" @click="remove(signup)">
                    {{ signup.substitutionRequested ? 'Libera il posto' : 'Rimuovi' }}
                </Button>
            </template>
            <span v-else class="text-xs text-muted-foreground">rifiutato</span>

            <!-- Badges get their own full-width line so a busy row (substitution
                 + overlap + actions) never pushes the page wider on a phone. -->
            <div v-if="signup.substitutionRequested || signup.overlapsWith" class="flex w-full min-w-0 flex-wrap gap-1 pl-8">
                <span
                    v-if="signup.substitutionRequested"
                    class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800 dark:bg-amber-900 dark:text-amber-100"
                >
                    cerca un sostituto
                </span>
                <span
                    v-if="signup.overlapsWith"
                    class="max-w-full truncate rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800 dark:bg-amber-900 dark:text-amber-100"
                    :title="`Si sovrappone con ${signup.overlapsWith}`"
                >
                    ⚠ anche su {{ signup.overlapsWith }}
                </span>
            </div>
        </div>
        <PersonPicker
            v-if="people && !readOnly"
            :people="people"
            :exclude="signups.map((s) => s.personId)"
            label="Metti una persona"
            title="Metti una persona sul turno"
            @pick="assignExisting"
            @create="assignNew"
        />
    </div>
</template>
