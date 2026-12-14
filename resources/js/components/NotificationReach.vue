<script setup lang="ts">
import Progress from '@/components/Progress.vue';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

// How many active volunteers the automatic notifications reach (ADR-009):
// those with a signup still standing on the event's shifts, each by the
// channel the notifications pick. Those with none get no reminder and no
// notice: the organizer tells them by hand, from the list "da avvisare" of
// Gestione turni (step 12).
export interface Reach {
    active: number;
    push: number;
    emailOnly: number;
    none: number;
    percent: number;
}

const props = defineProps<{ reach: Reach }>();

const unreached = computed(() => (props.reach.none === 1 ? 'Un volontario non riceve' : `${props.reach.none} volontari non ricevono`));
</script>

<template>
    <section class="grid gap-3 rounded-xl border bg-card p-4" aria-labelledby="reach-title">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
            <h2 id="reach-title" class="font-medium">Chi riceve le notifiche</h2>
            <span class="text-sm">
                <b>{{ reach.percent }}%</b>
                <span class="text-muted-foreground"> · {{ reach.push + reach.emailOnly }} su {{ reach.active }} volontari iscritti</span>
            </span>
        </div>
        <Progress :value="reach.percent" :full="reach.none === 0" />
        <ul class="grid gap-1 text-sm text-muted-foreground sm:grid-cols-3">
            <li>
                <b class="text-foreground">{{ reach.push }}</b> con le notifiche sul telefono
            </li>
            <li>
                <b class="text-foreground">{{ reach.emailOnly }}</b> solo per email
            </li>
            <li>
                <b class="text-foreground">{{ reach.none }}</b> senza notifiche
            </li>
        </ul>
        <p v-if="reach.none > 0" class="text-sm">
            {{ unreached }} promemoria né avvisi: avvisali tu, dalla lista «Da avvisare» in
            <Link :href="route('manage.shifts')" class="underline underline-offset-2">Gestione turni</Link>, con il messaggio già pronto per WhatsApp.
            E chiedi di aprire il proprio link e attivare le notifiche con la campanella, o di lasciare un'email.
        </p>
    </section>
</template>
