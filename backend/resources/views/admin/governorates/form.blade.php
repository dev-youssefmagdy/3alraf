<x-resource-form :route="$route" :editing="$editing" :model="$model">
    <x-ui.lang-tabs name="name" :label="__('admin.fields.name')" :languages="$languages" :values="$model->getTranslations('name')" />
    <p class="text-xs text-panel-text-subtle">{{ __($editing ? 'ops.governorate_edit_hint' : 'ops.governorate_new_hint') }}</p>
    <x-ui.checkbox name="is_active" :label="__('admin.fields.is_active')" :checked="$model->is_active" />
</x-resource-form>
