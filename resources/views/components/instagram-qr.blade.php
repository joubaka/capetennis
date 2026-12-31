@php
    $followUrl = route('instagram-growth.follow', ['placement' => $placement]);
@endphp
@if(extension_loaded('gd'))
    @php
        $writer = new \BaconQrCode\Writer(new \BaconQrCode\Renderer\GDLibRenderer(600));
        $qr = base64_encode($writer->writeString($followUrl));
    @endphp
    <a href="{{ $followUrl }}"><img width="{{ $size }}" style="max-width:100%;height:auto" src="data:image/png;base64,{{ $qr }}" alt="Scan to follow Cape Tennis on Instagram"></a>
@endif
