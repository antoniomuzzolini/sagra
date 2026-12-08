<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Head, Link, useForm } from '@inertiajs/vue3';

// Fieste SaaS (ADR-010): an organizer accepts the terms and the data
// processing agreement for the association before anything else.
const props = defineProps<{ association: string; version: string; renewal: boolean }>();

const form = useForm({ terms: false });

function submit() {
    form.post(route('legal.accept.store'));
}
</script>

<template>
    <Head title="Termini del servizio" />
    <div class="flex min-h-screen flex-col items-center justify-center gap-6 bg-background p-6 text-foreground">
        <div class="w-full max-w-md">
            <h1 class="text-2xl font-semibold">{{ props.renewal ? 'I termini sono cambiati' : 'Prima di cominciare' }}</h1>
            <p class="mt-2 text-muted-foreground">
                Per usare Fieste, {{ props.association }} accetta i termini del servizio e l'accordo sul trattamento dei dati dei volontari (art. 28
                GDPR). Accetti a nome dell'associazione: salviamo chi ha accettato, quando e quale versione ({{ props.version }}).
            </p>
        </div>

        <form class="grid w-full max-w-md gap-4" @submit.prevent="submit">
            <ul class="grid gap-1 text-sm">
                <li><a :href="route('legal.terms')" target="_blank" class="underline underline-offset-2">Termini del servizio</a></li>
                <li><a :href="route('legal.dpa')" target="_blank" class="underline underline-offset-2">Accordo sul trattamento dei dati</a></li>
            </ul>
            <Label class="flex items-start gap-3 font-normal">
                <Checkbox v-model:checked="form.terms" class="mt-0.5" />
                <span>Ho letto e accetto, a nome dell'associazione, i termini del servizio e l'accordo sul trattamento dei dati.</span>
            </Label>
            <InputError :message="form.errors.terms" />
            <Button type="submit" size="lg" :disabled="form.processing">Accetta e continua</Button>
            <Link :href="route('logout')" method="post" as="button" class="text-sm text-muted-foreground underline underline-offset-2">Esci</Link>
        </form>
    </div>
</template>
