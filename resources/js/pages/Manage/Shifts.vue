<script setup lang="ts">
import AreaShiftBoard, { type ManagerShift } from '@/components/AreaShiftBoard.vue';
import ManualNoticeList, { type ManualNotice } from '@/components/ManualNoticeList.vue';
import ReadOnlyEditionNotice from '@/components/ReadOnlyEditionNotice.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps<{
    areas: { id: number; name: string; subAreas: { id: number; name: string }[] }[];
    // Absent in an edition only to read (D27).
    people?: { id: number; name: string }[];
    inviteUrl?: string;
    // Whom no notification reached, to tell by hand (ADR-009 B); absent
    // in an edition only to read, like the people.
    notices?: ManualNotice[];
    shifts: ManagerShift[];
}>();

const page = usePage<SharedData>();
// A role of an edition that closed reads its shifts, and changes none (D27).
const readOnly = computed(() => page.props.eventContext?.current?.readOnly ?? false);

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Gestione turni', href: '/manage/shifts' }];
</script>

<template>
    <Head title="Gestione turni" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-4 p-4">
            <div>
                <h1 class="text-xl font-semibold">Gestione turni</h1>
                <p v-if="!readOnly" class="text-sm text-muted-foreground">Crea i turni, vedi chi ha dato disponibilità e assegna.</p>
            </div>
            <ReadOnlyEditionNotice v-if="readOnly" />
            <ManualNoticeList v-if="notices" :notices="notices" />
            <AreaShiftBoard :areas="areas" :people="people" :invite-url="inviteUrl" :shifts="shifts" :read-only="readOnly" />
        </div>
    </AppLayout>
</template>
