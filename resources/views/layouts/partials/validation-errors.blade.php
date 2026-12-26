@if (($errors ?? null) !== null && $errors->any())
<x-alert type="error" :title="__('functions.std_error')">
    @foreach ($errors->all() as $message)<div>{{ $message }}</div>@endforeach
</x-alert>
@endif
