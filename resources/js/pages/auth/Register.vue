<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthBase from '@/layouts/AuthLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';

// With registration closed, an association signs up through an invite
// (D22): the form sends its token, and the email is the invited one. On
// Fieste SaaS the association accepts the terms and the DPA (ADR-010).
const props = defineProps<{
    invite?: string | null;
    email?: string | null;
    termsVersion?: string | null;
}>();

const form = useForm({
    invite: props.invite ?? '',
    name: '',
    association: '',
    email: props.email ?? '',
    password: '',
    password_confirmation: '',
    terms: false,
});

const submit = () => {
    form.post(route('register'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <AuthBase
        title="Crea un account"
        :description="
            invite
                ? 'Hai ricevuto un invito: crea la tua associazione e il tuo account da organizzatore.'
                : 'Crea la tua associazione e il tuo account da organizzatore.'
        "
    >
        <Head title="Registrazione" />

        <form @submit.prevent="submit" class="flex flex-col gap-6">
            <div class="grid gap-6">
                <div class="grid gap-2">
                    <Label for="name">Nome</Label>
                    <Input
                        id="name"
                        type="text"
                        required
                        autofocus
                        tabindex="1"
                        autocomplete="name"
                        v-model="form.name"
                        placeholder="Nome e cognome"
                    />
                    <InputError :message="form.errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="association">Associazione</Label>
                    <Input
                        id="association"
                        type="text"
                        required
                        tabindex="2"
                        v-model="form.association"
                        placeholder="Nome dell'associazione o pro loco"
                    />
                    <InputError :message="form.errors.association" />
                </div>

                <div class="grid gap-2">
                    <Label for="email">Email</Label>
                    <Input
                        id="email"
                        type="email"
                        required
                        :readonly="!!invite"
                        tabindex="2"
                        autocomplete="email"
                        v-model="form.email"
                        placeholder="email@example.com"
                    />
                    <InputError :message="form.errors.email" />
                </div>

                <div class="grid gap-2">
                    <Label for="password">Password</Label>
                    <PasswordInput id="password" required tabindex="3" autocomplete="new-password" v-model="form.password" placeholder="Password" />
                    <InputError :message="form.errors.password" />
                </div>

                <div class="grid gap-2">
                    <Label for="password_confirmation">Conferma password</Label>
                    <PasswordInput
                        id="password_confirmation"
                        required
                        tabindex="4"
                        autocomplete="new-password"
                        v-model="form.password_confirmation"
                        placeholder="Conferma password"
                    />
                    <InputError :message="form.errors.password_confirmation" />
                </div>

                <div v-if="termsVersion" class="grid gap-2">
                    <Label class="flex items-start gap-3 font-normal">
                        <Checkbox v-model:checked="form.terms" class="mt-0.5" tabindex="5" />
                        <span>
                            Accetto, a nome dell'associazione, i
                            <a :href="route('legal.terms')" target="_blank" class="underline underline-offset-2">termini del servizio</a> e l'<a
                                :href="route('legal.dpa')"
                                target="_blank"
                                class="underline underline-offset-2"
                                >accordo sul trattamento dei dati</a
                            >
                            (art. 28 GDPR).
                        </span>
                    </Label>
                    <InputError :message="form.errors.terms" />
                </div>

                <Button type="submit" class="mt-2 w-full" tabindex="6" :disabled="form.processing">
                    <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                    Crea account
                </Button>
            </div>

            <p class="text-center text-xs text-muted-foreground">
                <a :href="route('privacy.show')" target="_blank" class="underline underline-offset-2">Informativa sulla privacy</a>
            </p>

            <div class="text-center text-sm text-muted-foreground">
                Hai già un account?
                <TextLink :href="route('login')" class="underline underline-offset-4" :tabindex="7">Accedi</TextLink>
            </div>
        </form>
    </AuthBase>
</template>
