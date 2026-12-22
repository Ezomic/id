<script setup lang="ts">
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';

const keep = defineModel<boolean>({ required: true });
</script>

<template>
    <div class="flex items-start gap-3">
        <Checkbox
            id="keep-signed-in"
            v-model="keep"
            class="mt-0.5"
            aria-describedby="keep-signed-in-hint"
        />
        <div class="grid gap-1">
            <Label for="keep-signed-in">Keep me signed in</Label>
            <p id="keep-signed-in-hint" class="text-sm text-muted-foreground">
                Leave this off on a shared computer. You are then signed out
                after a while without activity.
            </p>
        </div>
    </div>
</template>
