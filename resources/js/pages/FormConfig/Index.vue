<script setup>
import { computed } from 'vue';
import { Header, Button, Badge, Listing, DropdownItem } from '@statamic/cms/ui';
import { Link, router } from '@statamic/cms/inertia';

const props = defineProps({
    configs: { type: Array, required: true },
    initialColumns: { type: Array, required: true },
    title: { type: String, required: true },
    createUrl: { type: String, required: true },
});

const isEmpty = computed(() => props.configs.length === 0);
const reloadPage = () => router.reload();

function destroy(config) {
    if (! confirm(__('Are you sure you want to delete this form config?'))) {
        return;
    }

    router.delete(config.delete_url, {
        onSuccess: () => reloadPage(),
    });
}
</script>

<template>
    <div class="max-w-page mx-auto">
        <Header :title="title" icon="email">
            <Button
                :href="createUrl"
                :text="__('Create')"
                variant="primary"
            />
        </Header>

        <div v-if="isEmpty" class="card p-6 text-center text-gray-500">
            {{ __('No form configs found. Create one to get started.') }}
        </div>

        <Listing
            v-else
            :items="configs"
            :columns="initialColumns"
            :allow-search="false"
            :allow-customizing-columns="false"
            @refreshing="reloadPage"
        >
            <template #cell-title="{ row: config }">
                <Link :href="config.edit_url">{{ config.title }}</Link>
            </template>
            <template #cell-enabled="{ row: config }">
                <Badge v-if="config.enabled" color="green">{{ __('Yes') }}</Badge>
                <Badge v-else color="gray">{{ __('No') }}</Badge>
            </template>
            <template #prepended-row-actions="{ row: config }">
                <DropdownItem :text="__('Edit')" icon="cog" :href="config.edit_url" />
                <DropdownItem
                    :text="__('Delete')"
                    icon="trash"
                    variant="destructive"
                    @click="destroy(config)"
                />
            </template>
        </Listing>
    </div>
</template>
