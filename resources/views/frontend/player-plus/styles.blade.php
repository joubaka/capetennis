@pushOnce('page-styles', 'player-plus')
  <link rel="stylesheet" href="{{ asset('assets/css/player-plus.css') }}?v={{ filemtime(public_path('assets/css/player-plus.css')) }}">
@endPushOnce
