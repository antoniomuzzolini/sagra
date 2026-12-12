<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';
import { Download } from 'lucide-vue-next';
import { computed } from 'vue';

interface Line {
    date: string | null;
    item: string;
    detail: string | null;
    amount: string;
}
interface Section {
    kind: 'income' | 'expense';
    title: string;
    lines: Line[];
    total: string;
    notes: string[];
}

const props = defineProps<{
    event: { id: number; name: string } | null;
    statement: {
        sections: Section[];
        income: string;
        expenses: string;
        balance: string;
    } | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Rendiconto', href: '/rendiconto' }];

const euro = (v: string) => `€ ${Number(v).toLocaleString('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2, useGrouping: 'always' })}`;
const day = (date: string | null) =>
    date === null ? 'Senza data' : new Date(`${date}T12:00:00`).toLocaleDateString('it-IT', { day: '2-digit', month: '2-digit', year: 'numeric' });

const negative = computed(() => props.statement !== null && Number(props.statement.balance) < 0);
</script>

<template>
    <Head title="Rendiconto" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-xl font-semibold">Rendiconto</h1>
                    <p class="text-sm text-muted-foreground">
                        Entrate, uscite e saldo dell'evento<span v-if="event">
                            · <span class="font-medium">{{ event.name }}</span></span
                        >. Le entrate della cassa sono per serata: una serata finisce alle 5 del mattino.
                    </p>
                    <p class="text-xs text-muted-foreground">Documento non fiscale.</p>
                </div>
                <div v-if="statement" class="flex flex-wrap gap-2">
                    <Button variant="outline" size="sm" as-child>
                        <a href="/rendiconto/csv"><Download class="h-4 w-4" /> Scarica CSV</a>
                    </Button>
                    <Button variant="outline" size="sm" as-child>
                        <a href="/rendiconto/pdf"><Download class="h-4 w-4" /> Scarica PDF</a>
                    </Button>
                </div>
            </div>

            <p v-if="!event" class="text-sm text-muted-foreground">Nessun evento selezionato. Creane uno da <strong>Eventi</strong>.</p>

            <template v-else-if="statement">
                <p v-if="statement.sections.length === 0" class="rounded-xl border p-4 text-sm text-muted-foreground">
                    Il rendiconto raccoglie gli incassi della cassa e le spese delle forniture: attiva almeno uno dei due moduli per questo evento.
                </p>

                <template v-else>
                    <dl class="grid grid-cols-1 gap-2 sm:grid-cols-3" aria-label="Totali">
                        <div class="rounded-xl border p-3">
                            <dt class="text-xs text-muted-foreground">Entrate</dt>
                            <dd class="text-lg font-semibold tabular-nums">{{ euro(statement.income) }}</dd>
                        </div>
                        <div class="rounded-xl border p-3">
                            <dt class="text-xs text-muted-foreground">Uscite</dt>
                            <dd class="text-lg font-semibold tabular-nums">{{ euro(statement.expenses) }}</dd>
                        </div>
                        <div class="rounded-xl border p-3">
                            <dt class="text-xs text-muted-foreground">Saldo</dt>
                            <dd class="text-lg font-semibold tabular-nums" :class="{ 'text-destructive': negative }">
                                {{ euro(statement.balance) }}
                            </dd>
                        </div>
                    </dl>

                    <section v-for="section in statement.sections" :key="section.title" class="grid gap-2" :aria-label="section.title">
                        <h2 class="font-medium">{{ section.title }}</h2>
                        <p v-if="section.lines.length === 0" class="text-sm text-muted-foreground">Nessuna voce.</p>
                        <div v-else class="overflow-x-auto rounded-xl border">
                            <table class="w-full text-sm">
                                <thead class="whitespace-nowrap bg-muted/50 text-left text-xs text-muted-foreground">
                                    <tr>
                                        <th scope="col" class="w-32 px-3 py-2 font-medium">Data</th>
                                        <th scope="col" class="px-3 py-2 font-medium">Voce</th>
                                        <th scope="col" class="px-3 py-2 text-right font-medium">Importo</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr v-for="(line, i) in section.lines" :key="i">
                                        <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ day(line.date) }}</td>
                                        <!-- The detail under the item: three columns fit a phone, the amount in view. -->
                                        <td class="px-3 py-2">
                                            {{ line.item }}
                                            <span v-if="line.detail" class="block text-xs text-muted-foreground">{{ line.detail }}</span>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ euro(line.amount) }}</td>
                                    </tr>
                                </tbody>
                                <tfoot class="border-t font-semibold">
                                    <tr>
                                        <th scope="row" colspan="2" class="px-3 py-2 text-left">Totale</th>
                                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ euro(section.total) }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        <p v-for="note in section.notes" :key="note" class="text-sm text-muted-foreground">{{ note }}</p>
                    </section>
                </template>
            </template>
        </div>
    </AppLayout>
</template>
