import Index from './pages/Index.vue';
import ScheduleFieldtype from './fieldtypes/ScheduleFieldtype.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('statamic-scheduled-changes::Index', Index);
    Statamic.$components.register('karelia_scheduled_changes-fieldtype', ScheduleFieldtype);
});
