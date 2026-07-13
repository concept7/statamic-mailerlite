<template>
    <Combobox
        class="w-full"
        clearable
        searchable
        :model-value="value"
        :options="meta.options"
        option-label="label"
        option-value="value"
        @update:model-value="update"
    />
</template>

<script setup>
import { Fieldtype } from '@statamic/cms';
import { Combobox } from '@statamic/cms/ui';

const emit = defineEmits(Fieldtype.emits);
const props = defineProps(Fieldtype.props);
const { expose, update } = Fieldtype.use(emit, props);
defineExpose(expose);
</script>
