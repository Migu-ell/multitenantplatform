@foreach (['terms' => $terms, 'privacy' => $privacy] as $key => $policy)
    <section id="{{ $prefix }}-{{ $key }}" @class(['mt-8' => ! $loop->first])>
        @if ($key === 'privacy')
            <h2 class="mb-3 text-xl font-semibold text-slate-950">Privacy Notice</h2>
        @endif
        <p class="mb-4 text-sm text-slate-600">Version {{ $policy['version'] }} · Effective {{ $policy['effectiveDate'] }}</p>
        <div class="legal-prose">{!! strtr($policy['html'], [
            'id="' => 'id="'.$prefix.'-'.$key.'-',
            'href="/terms"' => 'href="#'.$prefix.'-terms"',
            'href="/privacy"' => 'href="#'.$prefix.'-privacy"',
        ]) !!}</div>
    </section>
@endforeach
