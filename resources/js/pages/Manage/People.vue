<script setup lang="ts">
import PeopleRoster, { type PersonRosterRow, type RosterContact } from '@/components/PeopleRoster.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';

defineProps<{ people: PersonRosterRow[] }>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Volontari', href: '/manage/people' }];

// Contacts come masked (ADR-010): "mostra" asks for one person's, and the
// server logs who looked.
async function reveal(id: number): Promise<RosterContact> {
    const response = await fetch(route('manage.people.contact', id), {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    return response.json();
}
</script>

<template>
    <Head title="Volontari" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-4 p-4">
            <div>
                <h1 class="text-xl font-semibold">Volontari</h1>
                <p class="text-sm text-muted-foreground">
                    Chi lavora nelle aree che gestisci, e chi ci ha lavorato nelle ultime tre edizioni. Per creare turni e assegnare, usa "Gestione
                    turni".
                </p>
            </div>
            <PeopleRoster v-if="people.length" :people="people" :reveal="reveal" />
            <p v-else class="text-sm text-muted-foreground">Ancora nessuno nelle tue aree.</p>
        </div>
    </AppLayout>
</template>
