import Index from './pages/FormConfig/Index.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('statamic-mailerlite::FormConfig/Index', Index);
});
