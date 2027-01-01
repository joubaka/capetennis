@push('page-styles')
<style>
  .marketing-tabs { display: flex; flex-flow: row wrap; gap: .25rem; }
  .marketing-tabs > a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: .5rem .875rem;
    border-radius: .5rem;
    font-weight: 600;
    color: #38536b;
    text-align: center;
  }
  .marketing-tabs > a:hover { background: #e3ecf4; color: #172f46; }
  .marketing-tabs > a[aria-current] { background: #172f46; color: #fff; }
  .marketing-tabs > a:focus-visible { outline: 2px solid #12659a; outline-offset: 1px; }
  @media (max-width: 767.98px) {
    .marketing-tabs > a { flex: 1 0 auto; min-height: 44px; padding: .375rem .5rem; font-size: .875rem; }
  }
</style>
@endpush
<h1 class="h4 mb-2">CTR marketing portal</h1>
<nav class="marketing-tabs mb-3" aria-label="Marketing portal">
  @foreach(['contacts' => 'Coach contacts', 'campaigns' => 'Campaign drafts', 'calculator' => 'Stage One calculator', 'applications' => 'Host proposals', 'instagram' => 'Instagram wrap', 'growth' => 'Instagram growth'] as $key => $label)
    @php($routeName = 'superadmin.marketing.'.$key.($key === 'calculator' ? '' : '.index'))
    @php($current = request()->routeIs('superadmin.marketing.'.$key.'.*') || ($key === 'calculator' && request()->routeIs('superadmin.marketing.calculator', 'superadmin.marketing.calculate')) || ($key === 'instagram' && request()->routeIs('superadmin.marketing.instagram-event-wraps.index')))
    <a class="marketing-tab" href="{{ $key === 'instagram' ? route('superadmin.marketing.instagram.scheduled', 'weekly-auto') : route($routeName) }}" @if($current) aria-current="page" @endif>{{ $label }}</a>
  @endforeach
  <a class="marketing-tab" href="{{ route('hosting-enquiries.index') }}" @if(request()->routeIs('hosting-enquiries.index')) aria-current="page" @endif>Hosting enquiries</a>
</nav>
@if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
@if($errors->any())
  <div class="alert alert-danger" role="alert"><strong>Please check the details.</strong><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif
