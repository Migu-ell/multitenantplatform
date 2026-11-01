@props(['value' => 'newest', 'id' => 'list-sort', 'name' => 'sort', 'options' => ['newest' => 'Newest first', 'oldest' => 'Oldest first', 'name_asc' => 'Name A–Z', 'name_desc' => 'Name Z–A']])

<div>
    <label for="{{ $id }}" class="form-label">Sort</label>
    <select id="{{ $id }}" name="{{ $name }}" {{ $attributes->class(['form-control w-full pr-10']) }}>
        @foreach ($options as $key => $label)
            <option value="{{ $key }}" @selected($value === $key)>{{ $label }}</option>
        @endforeach
    </select>
</div>
