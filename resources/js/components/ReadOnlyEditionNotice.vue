<script setup lang="ts">
import { Eye } from 'lucide-vue-next';

// An edition that closed more than 30 days ago is only to read for who had a
// role in it (D27): the page says so instead of hiding its actions silently.
</script>

<template>
    <p role="status" class="flex items-start gap-2 rounded-lg border bg-muted/50 px-3 py-2 text-sm text-muted-foreground">
        <Eye class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
        <span>Questa edizione è conclusa da più di 30 giorni: puoi consultarla, ma non modificarla.</span>
    </p>
</template>
