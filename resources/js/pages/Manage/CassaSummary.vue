<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';
import { Download, Printer } from 'lucide-vue-next';

interface Figures {
    orders: number;
    paid: string;
    unpaid: string;
    byMethod: Record<string, string>;
    // Times a payment was changed after the sale: paid, unpaid, or method.
    changes: number;
}
interface TillFigures extends Figures {
    tillId: number | null;
    till: string | null;
}
interface Serata {
    date: string;
    tills: TillFigures[];
    total: Figures;
}

defineProps<{
    event: { id: number; name: string } | null;
    methods: { value: string; label: string }[];
    serate: Serata[];
    total: Figures;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Cassa', href: '/cassa' },
    { title: 'Riepilogo', href: '/cassa/riepilogo' },
];

const euro = (v: string) => `€ ${Number(v).toFixed(2)}`;

// A serata is named after the day it starts: the small hours count as the evening before.
const serataLabel = (date: string) => new Date(`${date}T12:00:00`).toLocaleDateString('it-IT', { weekday: 'long', day: 'numeric', month: 'long' });

function print() {
    window.print();
}
</script>

<template>
    <Head title="Riepilogo per cassa" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-xl font-semibold">Riepilogo per cassa</h1>
                    <p class="text-sm text-muted-foreground">
                        Quanto ha incassato ogni cassa, serata per serata<span v-if="event">
                            · <span class="font-medium">{{ event.name }}</span></span
                        >. Una serata finisce alle 5 del mattino.
                    </p>
                    <p class="text-xs text-muted-foreground">Documento non fiscale.</p>
                </div>
                <Button v-if="event && serate.length" variant="outline" size="sm" class="print:hidden" @click="print">
                    <Printer class="h-4 w-4" /> Stampa
                </Button>
            </div>

            <p v-if="!event" class="text-sm text-muted-foreground">Nessun evento selezionato. Creane uno da <strong>Eventi</strong>.</p>

            <p v-else-if="serate.length === 0" class="rounded-xl border p-4 text-sm text-muted-foreground">
                Ancora nessun ordine in questo evento: il riepilogo si riempie man mano che le casse incassano.
            </p>

            <template v-else>
                <!-- The whole event -->
                <section class="grid gap-2" aria-labelledby="summary-total">
                    <h2 id="summary-total" class="font-medium">Tutto l'evento</h2>
                    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div class="rounded-xl border p-3">
                            <dt class="text-xs text-muted-foreground">Incassato</dt>
                            <dd class="text-lg font-semibold tabular-nums">{{ euro(total.paid) }}</dd>
                        </div>
                        <div class="rounded-xl border p-3">
                            <dt class="text-xs text-muted-foreground">Da pagare</dt>
                            <dd class="text-lg font-semibold tabular-nums">{{ euro(total.unpaid) }}</dd>
                        </div>
                        <div class="rounded-xl border p-3">
                            <dt class="text-xs text-muted-foreground">Ordini</dt>
                            <dd class="text-lg font-semibold tabular-nums">{{ total.orders }}</dd>
                        </div>
                        <div class="rounded-xl border p-3">
                            <dt class="text-xs text-muted-foreground">Pagamenti cambiati</dt>
                            <dd class="text-lg font-semibold tabular-nums">{{ total.changes }}</dd>
                        </div>
                    </dl>
                    <p class="text-sm text-muted-foreground">
                        <span v-for="(m, i) in methods" :key="m.value"
                            ><span v-if="i > 0"> · </span>{{ m.label }} <span class="tabular-nums">{{ euro(total.byMethod[m.value]) }}</span></span
                        >
                    </p>
                </section>

                <!-- One table per serata, a row per till -->
                <section v-for="serata in serate" :key="serata.date" class="grid gap-2" :aria-label="`Serata di ${serataLabel(serata.date)}`">
                    <h2 class="font-medium first-letter:uppercase">{{ serataLabel(serata.date) }}</h2>
                    <div class="overflow-x-auto rounded-xl border">
                        <table class="w-full text-sm">
                            <thead class="whitespace-nowrap bg-muted/50 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th scope="col" class="px-3 py-2 font-medium">Cassa</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">Ordini</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">Pagato</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">Da pagare</th>
                                    <th v-for="m in methods" :key="m.value" scope="col" class="px-3 py-2 text-right font-medium">{{ m.label }}</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">Cambi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="row in serata.tills" :key="row.tillId ?? 'none'">
                                    <th scope="row" class="whitespace-nowrap px-3 py-2 text-left font-medium">
                                        {{ row.till ?? 'Senza cassa' }}
                                    </th>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ row.orders }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ euro(row.paid) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ euro(row.unpaid) }}</td>
                                    <td v-for="m in methods" :key="m.value" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                                        {{ euro(row.byMethod[m.value]) }}
                                    </td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ row.changes }}</td>
                                </tr>
                            </tbody>
                            <tfoot v-if="serata.tills.length > 1" class="border-t font-semibold">
                                <tr>
                                    <th scope="row" class="px-3 py-2 text-left">Totale serata</th>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ serata.total.orders }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ euro(serata.total.paid) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ euro(serata.total.unpaid) }}</td>
                                    <td v-for="m in methods" :key="m.value" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                                        {{ euro(serata.total.byMethod[m.value]) }}
                                    </td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ serata.total.changes }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            </template>

            <!-- How the tablets reached the server (step 3.2, D31) -->
            <section v-if="event" class="grid gap-2 print:hidden" aria-labelledby="summary-connection">
                <h2 id="summary-connection" class="font-medium">Connessione di cassa e comande</h2>
                <p class="text-sm text-muted-foreground">
                    Ogni tablet conta quante richieste non arrivano al server, ci mettono più di 10 secondi o trovano la sessione scaduta. Sono i dati
                    per decidere se la cassa deve funzionare anche senza rete.
                </p>
                <div>
                    <Button variant="outline" size="sm" as-child>
                        <a href="/cassa/connessione.csv"><Download class="h-4 w-4" /> Scarica i dati di connessione (CSV)</a>
                    </Button>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
