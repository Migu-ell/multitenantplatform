@if ($errors->any())
    <div class="form-error-summary mb-4 p-4 bg-red-50 border border-red-200 rounded-lg" role="alert" tabindex="-1" data-error-summary>
        <h3 class="text-sm font-semibold text-red-800 mb-2">Please fix the following errors:</h3>
        <ul class="list-disc list-inside space-y-1">
            @foreach ($errors->all() as $error)
                <li class="text-sm text-red-700">{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
