<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { type AccountInviteFlash, type SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { Check, Copy } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

// The account invite (D19, D26), shown once after the server flashes it:
// from Volontari, or when a manager is named in Aree. The organizer hands
// the set-password link over by copy, email or WhatsApp.
const emit = defineEmits<{ shown: [] }>();

const page = usePage<SharedData>();

const invite = ref<AccountInviteFlash | null>(null);
const copied = ref(false);

watch(
    () => page.props.flash.accountInvite,
    (value) => {
        if (value) {
            invite.value = value;
            copied.value = false;
            emit('shown');
        }
    },
    { immediate: true },
);

async function copy() {
    if (invite.value) {
        await navigator.clipboard.writeText(invite.value.url);
        copied.value = true;
    }
}

const whatsappUrl = computed(() => {
    if (!invite.value) return '#';
    const text = encodeURIComponent(
        `Ciao ${invite.value.personName}! Attiva il tuo account responsabile impostando una password qui: ${invite.value.url}`,
    );
    const phone = invite.value.personPhone?.replace(/[^0-9]/g, '');
    return phone ? `https://wa.me/${phone}?text=${text}` : `https://wa.me/?text=${text}`;
});

const mailUrl = computed(() => {
    if (!invite.value?.email) return '#';
    const subject = encodeURIComponent('Attiva il tuo account');
    const body = encodeURIComponent(`Ciao ${invite.value.personName},\n\nattiva il tuo account impostando una password qui:\n${invite.value.url}`);
    return `mailto:${invite.value.email}?subject=${subject}&body=${body}`;
});
</script>

<template>
    <Dialog :open="invite !== null" @update:open="invite = null">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Attivazione account per {{ invite?.personName }}</DialogTitle>
                <DialogDescription>
                    Invia questo link: impostando una password attiva il suo account, poi entra con email e password. Il link vale sette giorni, e
                    puoi rigenerarlo quando vuoi.
                </DialogDescription>
            </DialogHeader>
            <p class="break-all rounded-md bg-muted p-3 font-mono text-sm">{{ invite?.url }}</p>
            <DialogFooter class="gap-2">
                <Button variant="outline" @click="copy">
                    <Check v-if="copied" class="h-4 w-4" />
                    <Copy v-else class="h-4 w-4" />
                    {{ copied ? 'Copiato!' : 'Copia' }}
                </Button>
                <Button v-if="invite?.email" variant="outline" as-child>
                    <a :href="mailUrl">Invia via email</a>
                </Button>
                <Button as-child>
                    <a :href="whatsappUrl" target="_blank" rel="noopener">Invia su WhatsApp</a>
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
