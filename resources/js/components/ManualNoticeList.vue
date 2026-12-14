<script setup lang="ts">
import Pill from '@/components/Pill.vue';
import { Button } from '@/components/ui/button';
import { whatsappUrl } from '@/lib/whatsapp';
import { router } from '@inertiajs/vue3';
import { Check, MessageCircle } from 'lucide-vue-next';

// The list "da avvisare" (ADR-009 B): whom a reminder, a confirmation or a
// cancelled shift could not reach, with no notifications on the phone and no
// email. Whoever runs the area tells them by hand, with the WhatsApp message
// ready, then marks it done.
export interface ManualNotice {
    id: number;
    kind: 'reminder' | 'confirmed' | 'cancelled';
    area: string;
    personName: string;
    personPhone: string | null;
    message: string;
}

defineProps<{ notices: ManualNotice[] }>();

const KIND: Record<ManualNotice['kind'], string> = {
    reminder: 'Promemoria',
    confirmed: 'Conferma',
    cancelled: 'Turno annullato',
};

const message = (notice: ManualNotice) => `Ciao ${notice.personName}! ${notice.message}`;

function done(notice: ManualNotice) {
    router.post(route('volunteer.notices.done', notice.id), {}, { preserveScroll: true });
}
</script>

<template>
    <section
        v-if="notices.length > 0"
        class="grid gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 dark:border-amber-800 dark:bg-amber-950"
        aria-labelledby="notices-title"
    >
        <div>
            <h2 id="notices-title" class="font-medium">Da avvisare ({{ notices.length }})</h2>
            <p class="text-sm text-muted-foreground">
                Non ricevono notifiche né email: scrivi tu, con il messaggio già pronto, poi segna che li hai avvisati.
            </p>
        </div>
        <ul class="grid gap-2">
            <li v-for="notice in notices" :key="notice.id" class="grid gap-2 rounded-lg border bg-card p-3">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                    <b>{{ notice.personName }}</b>
                    <Pill variant="warn">{{ KIND[notice.kind] }}</Pill>
                    <span class="text-muted-foreground">{{ notice.area }}</span>
                </div>
                <p class="whitespace-pre-line text-sm text-muted-foreground">{{ notice.message }}</p>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="notice.personPhone" as-child size="sm">
                        <a :href="whatsappUrl(notice.personPhone, message(notice))" target="_blank" rel="noopener">
                            <MessageCircle class="h-4 w-4" /> Scrivi su WhatsApp
                        </a>
                    </Button>
                    <span v-else class="self-center text-sm text-muted-foreground">Nessun telefono: avvisalo di persona.</span>
                    <Button size="sm" variant="outline" @click="done(notice)"><Check class="h-4 w-4" /> Fatto</Button>
                </div>
            </li>
        </ul>
    </section>
</template>
