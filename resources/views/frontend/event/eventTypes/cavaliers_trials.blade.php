@php
  $canViewNominationCounts = auth()->check()
      && (auth()->user()->hasRole('super-user') || auth()->user()->is_event_admin($event->id));
  $publishedDayLabels = app(\App\Services\Scheduling\SchedulePublicationService::class)->publicDrawDayLabels($event);
  $collapseNominationCategories = !$event->published || !$event->registrationIsOpen()
      || \App\Models\SiteSetting::get('registration_open', '1') !== '1';
  $publicNominationKey = static fn ($nomination) => [
      mb_strtolower(trim($nomination->player?->name ?? $nomination->nominee_name ?? '')),
      mb_strtolower(trim($nomination->player?->surname ?? $nomination->nominee_surname ?? '')),
      (int) $nomination->id,
  ];
@endphp
<style>
    .cavaliers-registered-nominee {
        background-color: #eaf6ed !important;
        border-color: #15803d !important;
        color: #14532d !important;
    }
    .cavaliers-registered-nominee .cavaliers-registered-badge {
        background-color: #14532d;
        color: #fff;
    }
</style>
<div class="row">

    <div class="col-xl-8 col-lg-7 col-md-7 ">
        <!-- Activity Timeline -->

        <!--/ Activity Timeline -->
        <div class="row">
            <!-- Connections -->
            <div class="col-lg-12 col-xl-12 ">
                @include('frontend.event.partials.event-announcements')
                @include('frontend.event.partials.event-information')

                <div class="card p-4 mt-4" data-cavaliers-nominations>
                    <h5 class="pb-1 mb-4">Nominations</h5>
                    <p class="small text-muted">Unregistered players first, then registered players. Each group is alphabetical by first name.</p>
                    <div class="row">
                        @foreach($event->eventCategories as $eventCategory)
                        @php
                            $nominations = $eventCategory->nominations->where('event_id', $event->id)
                                ->sort(static fn ($left, $right) => [
                                    isset($nomRegisteredLookup[$left->player_id.'-'.$eventCategory->id]) ? 1 : 0,
                                    ...$publicNominationKey($left),
                                ] <=> [
                                    isset($nomRegisteredLookup[$right->player_id.'-'.$eventCategory->id]) ? 1 : 0,
                                    ...$publicNominationKey($right),
                                ]);
                        @endphp
                        <div class="col-md-6 col-sm-12">
                            <x-event.category-list :title="$eventCategory->category->name"
                                :count="$eventCategory->nominations_published == 1 && $canViewNominationCounts ? $nominations->count() : null"
                                :collapsible="$collapseNominationCategories" label="View nominations" data-nomination-category>
                                <ul class="list-group list-group-flush">
                                    @if($eventCategory->nominations_published == 1)
                                    @foreach($nominations as $nomination)
                                    @php $nomineeRegistered = isset($nomRegisteredLookup[$nomination->player_id.'-'.$eventCategory->id]); @endphp
                                    <li class="list-group-item{{ $nomineeRegistered ? ' cavaliers-registered-nominee' : '' }}">{{$nomination->display_name}}
                                    @if ($provenance = $nominationProvenance[$eventCategory->id][$nomination->id] ?? null)
                                        <small class="badge rounded-pill bg-label-primary text-wrap ms-1">({{ $provenance['region'] }} · {{ $provenance['source'] }})</small>
                                    @endif


                                    @if($nomineeRegistered)
                                        <span class="badge cavaliers-registered-badge ms-1">Registered</span>
                                    @elseif (($cavaliersRegistrationOpen ?? false) && $nomination->player_id && !$eventCategory->isLocked())
                                        <div class="d-flex flex-wrap gap-2 mt-2">
                                            <a class="btn btn-sm btn-outline-primary" href="{{ route('register.register', ['id' => $event->id, 'nomination' => $nomination->id]) }}">Register</a>
                                            @if (auth()->guest() || ($cavaliersCanManageNominations ?? false) || in_array((int) $nomination->player_id, $cavaliersDeclinePlayerIds ?? [], true))
                                                <a class="btn btn-sm btn-outline-danger" href="{{ route('cavaliers.nominations.decline', [$event, $eventCategory, $nomination->id]) }}">Decline</a>
                                            @endif
                                        </div>
                                    @endif

                                    </li>
                                    @endforeach
                                    @else
                                    <p class="badge bg-label-warning">Not Published</p>
                                    @endif
                                </ul>

                            </x-event.category-list>


                        </div>
                        @endforeach

                    </div>

                </div>



            </div>
            <!--/ Connections -->
            <!-- Teams -->
            <div class="col-lg-12 col-xl-6">

            </div>
            <!--/ Teams -->
        </div>

    </div>
    <div class="col-xl-4 col-lg-5 col-md-5 ">
        @php
        $wallet = 0;
        @endphp
        @if($wallet == 1)
        @auth
        @if($userRegistrations->count() > 0 )


        <div class="card shadow-none border border-success mb-3">
            <div class="card-header bg-label-success ">You have players entered in this event!</div>
            <div class="card-body mt-5">

                @foreach($userRegistrations as $registration)
                <p>{{$registration->registration->players[0]->name}} {{$registration->registration->players[0]->surname}} - {{$registration->categoryEvent->category->name}}
                    @if( $signUp == 'open' && $event->eventType == 6)
                    <span class="btn btn-label-danger border border-danger btn-sm withDrawPlayer " data-id="{{$registration->id}}">

                        Withdraw player

                    </span>
                    @endif

                </p>
                @endforeach
            </div>
        </div>


        @endif
        @else

        @endAuth
        @endif
      @php
  $formatWithdrawalDeadline = optional($event->withdrawal_deadline)->format('d M Y');
@endphp

        @include('frontend.event.partials.event-about')
        @include('frontend.event.partials.event-documents', ['documentNewWindow' => false])

        <!--        <div class="card mb-4">
            <div class="card-header"> <small class="card-text text-uppercase">Photos</small>


            </div>
            <div class="card-body">

                @if(isset($event->sell->id))
                @if($event->sell->type == 'Photos')

                <a class="btn btn-secondary btn-sm" href="{{route('frontend.event.photos',$event->id)}}">Photos</a>

                @endif
                @endif

            </div>
        </div> -->

        @if($event->results_published == 1)

        <div class="card mb-4">
            <div class="card-header"> <small class="card-text text-uppercase">Results</small></div>
            <div class="card-body">

                <a href="{{route('result.show',$event->id)}}" class="btn bg-label-success btn-sm">Results here</a>

            </div>
        </div>
        @endif
        @include('frontend.event.partials.cavaliers-draws')
        <div class="card mb-4">
            <div class="card-body">
                <small class="card-text text-uppercase">Players</small>
                <p class="small text-muted mt-2">Open a category to view its players.</p>

                @foreach($event->eventCategories as $eventcategories)
                    @php
                      $paidRegs = $eventcategories->categoryEventRegistrations->where('payment_status_id', 1)->where('status', '!=', 'withdrawn');
                    @endphp
                <x-event.category-list :title="$eventcategories->category->name" :count="$paidRegs->count()" data-entered-player-category>
                    <div class="list-group list-group-flush">

                        <div class="demo-inline-spacing ">
                            <div class="list-group list-group-flush">

                                @foreach($paidRegs as $cereg)
                                @php $registration = $cereg->registration; @endphp
                                @if($registration && $registration->players->count())

                                <a href="javascript:void(0);" class="list-group-item list-group-item-action"> {{$registration->players[0]->name}} {{$registration->players[0]->surname}}


                                </a>
                                @endif

                                @endforeach
                            </div>
                        </div>


                    </div>





                </x-event.category-list>
                @endforeach
            </div>
        </div>
    </div>

</div>
