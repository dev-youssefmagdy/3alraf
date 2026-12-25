<x-resource-form :route="$route" :editing="$editing" :model="$model">
    <x-ui.lang-tabs name="name" :label="__('admin.fields.name')" :languages="$languages" :values="$model->getTranslations('name')" />
    {{-- the customer picks the governorate first, then one of its cities: write it exactly as the other cities of that governorate have it --}}
    <x-ui.lang-tabs name="state" :label="__('ops.governorate')" :languages="$languages" :values="$model->getTranslations('state')" />
    <x-ui.input name="sort_order" type="number" min="0" :label="__('admin.fields.sort_order')" :value="$model->sort_order ?? 0" />
    <x-ui.checkbox name="is_active" :label="__('admin.fields.is_active')" :checked="$model->is_active" />
</x-resource-form>
