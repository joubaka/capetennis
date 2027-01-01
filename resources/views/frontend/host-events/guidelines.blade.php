@php
    $version = \App\Models\HostEventApplication::GUIDELINES_VERSION;
    $guide = file_get_contents(resource_path("guidelines/ctr-series-{$version}.md"));
    $sections = preg_split('/^## /m', $guide);
    [$title, $intro] = explode("\n", array_shift($sections), 2);
    $markdown = fn ($text) => \Illuminate\Support\Str::markdown($text, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
@endphp
<section class="card mb-4" aria-labelledby="host-guide-title">
    <div class="card-body">
        <h2 class="h5" id="host-guide-title">{{ ltrim($title, '# ') }}</h2>
        {!! $markdown($intro) !!}
        @foreach($sections as $section)
            @php([$heading, $body] = explode("\n", $section, 2))
            <details class="border-top">
                <summary class="py-3 fw-semibold text-primary">{{ $heading }}</summary>
                <div class="host-guide-section host-guide-{{ $loop->iteration }}">{!! $markdown($body) !!}</div>
            </details>
        @endforeach
        <small class="text-muted">Version {{ $version }}</small>
        @if($applicationForm ?? false)
            <input type="hidden" name="guidelines_version" value="{{ $version }}">
            <div class="form-check mt-3">
                <input class="form-check-input" type="checkbox" name="guidelines_accepted" id="guidelines_accepted"
                       value="1" required @checked(old('guidelines_version') === $version && old('guidelines_accepted') === '1')>
                <label class="form-check-label fw-semibold" for="guidelines_accepted">
                    I have read and agree to the Cape Tennis CTR Series hosting guidelines.
                </label>
            </div>
        @endif
    </div>
</section>
<style>
    .host-guide-section table { width:100%; table-layout:fixed; margin-bottom:1rem; font-size:.9rem }
    .host-guide-section th, .host-guide-section td { padding:.5rem; border-bottom:1px solid #dce3ea; vertical-align:top }
    .host-guide-section th { background:#f2f6fa }
    .host-guide-section li { margin-bottom:.5rem }
    @media(max-width:575px) {
        .host-guide-section table, .host-guide-section tbody, .host-guide-section tr, .host-guide-section td { display:block }
        .host-guide-section thead { display:none }
        .host-guide-section tr { margin-bottom:.75rem; border:1px solid #dce3ea }
        .host-guide-section td:first-child { font-weight:600; background:#f2f6fa }
        .host-guide-1 td:first-child::after { content:" entries" }
        .host-guide-1 td:nth-child(2)::before { content:"Split · " }
        .host-guide-1 td:nth-child(3)::before { content:"Matches per player · " }
        .host-guide-1 td:nth-child(4)::before { content:"Total matches · " }
        .host-guide-2 td:nth-child(2)::before { content:"Recommended · " }
        .host-guide-2 td:nth-child(3)::before { content:"Host options · " }
    }
</style>
