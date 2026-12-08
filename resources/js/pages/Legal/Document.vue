<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

// A legal document (ADR-010): the server renders it from the Markdown in
// resources/legal, with HTML stripped and the association's name escaped,
// so it is safe to show as HTML.
defineProps<{ title: string; html: string; version: string | null }>();
</script>

<template>
    <Head :title="title" />
    <div class="min-h-screen bg-background p-6 text-foreground">
        <article class="legal-document mx-auto max-w-2xl">
            <!-- eslint-disable-next-line vue/no-v-html -- server-rendered from our own Markdown, HTML stripped -->
            <div v-html="html" />
            <p v-if="version" class="mt-8 text-sm text-muted-foreground">Versione {{ version }}</p>
        </article>
    </div>
</template>

<style scoped>
.legal-document :deep(h1) {
    @apply mb-4 text-2xl font-semibold;
}
.legal-document :deep(h2) {
    @apply mb-2 mt-6 text-lg font-semibold;
}
.legal-document :deep(h3) {
    @apply mb-2 mt-4 font-semibold;
}
.legal-document :deep(p) {
    @apply mb-3 leading-relaxed;
}
.legal-document :deep(ul),
.legal-document :deep(ol) {
    @apply mb-3 grid gap-1 pl-6;
}
.legal-document :deep(ul) {
    @apply list-disc;
}
.legal-document :deep(ol) {
    @apply list-decimal;
}
.legal-document :deep(a) {
    @apply underline underline-offset-2;
}
.legal-document :deep(table) {
    @apply mb-3 w-full text-left text-sm;
}
.legal-document :deep(th),
.legal-document :deep(td) {
    @apply border-b py-1.5 pr-3 align-top;
}
</style>
