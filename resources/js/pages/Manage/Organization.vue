<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { enablePush, pushSupported } from '@/lib/push';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Bell, Check, Send } from 'lucide-vue-next';
import { ref } from 'vue';

const props = defineProps<{
    organization: { name: string; notifySeatFreed: boolean; notifyNewShifts: boolean; privacyContact: string | null; externalReceipts: boolean };
    channels: { push: boolean; email: boolean };
    vapidConfigured: boolean;
    vapidPublicKey: string | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Impostazioni organizzazione', href: '/organization' }];

const form = useForm({
    name: props.organization.name,
    notify_seat_freed: props.organization.notifySeatFreed,
    notify_new_shifts: props.organization.notifyNewShifts,
    privacy_contact: props.organization.privacyContact ?? '',
    external_receipts: props.organization.externalReceipts,
});

const saved = ref(false);

function submit() {
    form.put(route('organization.update'), {
        preserveScroll: true,
        onSuccess: () => {
            saved.value = true;
            setTimeout(() => (saved.value = false), 2000);
        },
    });
}

// Notification self-test: subscribe this device, then send yourself one.
const pushBusy = ref(false);
const pushOn = ref(props.channels.push);

async function activatePush() {
    pushBusy.value = true;
    pushOn.value = await enablePush(props.vapidPublicKey ?? '');
    pushBusy.value = false;
}

// The layout's FlashMessages says it went.
function sendTest() {
    router.post(route('organization.test-notification'), {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Impostazioni organizzazione" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-4 p-4">
            <div>
                <h1 class="text-xl font-semibold">Impostazioni organizzazione</h1>
                <p class="text-sm text-muted-foreground">Valgono per tutta l'organizzazione, su ogni evento.</p>
            </div>

            <form class="grid max-w-lg gap-6" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="org-name">Nome dell'organizzazione</Label>
                    <Input id="org-name" v-model="form.name" required />
                    <InputError :message="form.errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="org-privacy-contact"
                        >Contatto per la privacy <span class="font-normal text-muted-foreground">(facoltativo)</span></Label
                    >
                    <Input id="org-privacy-contact" v-model="form.privacy_contact" placeholder="privacy@prolocoesempio.it" />
                    <p class="text-sm text-muted-foreground">
                        Lo trova nell'<a :href="route('privacy.show')" target="_blank" class="underline underline-offset-2">informativa</a> chi vuole
                        sapere cosa fate dei suoi dati, o farli cancellare.
                    </p>
                    <InputError :message="form.errors.privacy_contact" />
                </div>

                <div class="grid gap-3 rounded-xl border p-4">
                    <p class="text-sm font-medium">Notifiche</p>
                    <Label class="flex items-start gap-3 font-normal">
                        <Checkbox v-model:checked="form.notify_seat_freed" class="mt-0.5" />
                        <span>
                            Avvisa i volontari quando si libera un posto
                            <span class="block text-sm text-muted-foreground">
                                Se qualcuno rinuncia a un turno futuro, chi ha già lavorato o si è offerto in quell'area, anche nelle edizioni
                                passate, riceve una notifica (push o email) per potersi prenotare.
                            </span>
                        </span>
                    </Label>
                    <InputError :message="form.errors.notify_seat_freed" />

                    <Label class="flex items-start gap-3 font-normal">
                        <Checkbox v-model:checked="form.notify_new_shifts" class="mt-0.5" />
                        <span>
                            Avvisa i volontari quando esce il tabellone
                            <span class="block text-sm text-muted-foreground">
                                Quando apri nuovi turni in un'area, chi ci ha già lavorato, anche nelle edizioni passate, e i nuovi volontari senza
                                turni ricevono una notifica per prenotarsi.
                            </span>
                        </span>
                    </Label>
                    <InputError :message="form.errors.notify_new_shifts" />
                </div>

                <div class="grid gap-3 rounded-xl border p-4">
                    <p class="text-sm font-medium">Cassa</p>
                    <Label class="flex items-start gap-3 font-normal">
                        <Checkbox v-model:checked="form.external_receipts" class="mt-0.5" />
                        <span>
                            Lo scontrino lo emette il vostro registratore di cassa
                            <span class="block text-sm text-muted-foreground">
                                Fieste non emette scontrini fiscali: stampa solo documenti non fiscali. Se battete lo scontrino con il vostro
                                registratore, la cassa chiede il suo numero e lo salva con l'ordine.
                            </span>
                        </span>
                    </Label>
                    <InputError :message="form.errors.external_receipts" />
                </div>

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">Salva</Button>
                    <span v-if="saved" class="flex items-center gap-1 text-sm text-green-600"><Check class="h-4 w-4" /> Salvato</span>
                </div>
            </form>

            <!-- Notification self-test -->
            <div class="grid max-w-lg gap-3 rounded-xl border p-4">
                <p class="text-sm font-medium">Prova le notifiche</p>

                <p v-if="!vapidConfigured" class="rounded-md bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-950 dark:text-amber-200">
                    Le notifiche push non sono configurate sul server (mancano le chiavi VAPID nel file <code>.env</code>).
                </p>

                <template v-else>
                    <ul class="grid gap-1 text-sm text-muted-foreground">
                        <li>Push su questo dispositivo: {{ pushOn ? 'attive ✅' : 'non attive' }}</li>
                        <li>Email: {{ channels.email ? 'presente ✅' : 'nessuna email sul tuo profilo' }}</li>
                    </ul>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="!pushOn && pushSupported()" variant="outline" :disabled="pushBusy" @click="activatePush">
                            <Bell class="h-4 w-4" /> Attiva le push qui
                        </Button>
                        <Button variant="outline" :disabled="!pushOn && !channels.email" @click="sendTest">
                            <Send class="h-4 w-4" /> Invia notifica di prova
                        </Button>
                    </div>
                </template>
            </div>
        </div>
    </AppLayout>
</template>
