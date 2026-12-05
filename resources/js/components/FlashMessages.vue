<script setup lang="ts">
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

/**
 * The messages of the whole app (D35): a domain rule the last request broke
 * (`errors.domain`) and the outcome of an action (`flash.success`). Field
 * errors stay next to their fields.
 */
const page = usePage<SharedData>();

const error = computed(() => page.props.errors?.domain ?? null);
const success = computed(() => page.props.flash?.success ?? null);

// A closed message stays closed until the next visit brings new props: a
// partial reload (the kitchen polls) keeps the old flash and must not
// reopen it.
const errorClosed = ref(false);
const successClosed = ref(false);
watch(
    () => page.props.errors,
    () => (errorClosed.value = false),
);
watch(
    () => page.props.flash,
    () => (successClosed.value = false),
);
</script>

<template>
    <div v-if="(error && !errorClosed) || (success && !successClosed)" class="grid gap-2 px-4 pt-4">
        <div
            v-if="error && !errorClosed"
            role="alert"
            class="flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-100"
        >
            <CircleAlert class="mt-0.5 h-4 w-4 shrink-0" />
            <p class="flex-1">{{ error }}</p>
            <button type="button" aria-label="Chiudi il messaggio" class="shrink-0" @click="errorClosed = true">
                <X class="h-4 w-4" />
            </button>
        </div>
        <div
            v-if="success && !successClosed"
            role="status"
            class="flex items-start gap-2 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-950 dark:text-green-100"
        >
            <CircleCheck class="mt-0.5 h-4 w-4 shrink-0" />
            <p class="flex-1">{{ success }}</p>
            <button type="button" aria-label="Chiudi il messaggio" class="shrink-0" @click="successClosed = true">
                <X class="h-4 w-4" />
            </button>
        </div>
    </div>
</template>
