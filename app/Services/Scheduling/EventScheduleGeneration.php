<?php

namespace App\Services\Scheduling;

use App\Models\Event;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/** Private, short-lived preview checkpoints. Never stores schedule bookings. */
final class EventScheduleGeneration
{
    private const LIFETIME = 1800;

    public function __construct(private EventVenueScheduleService $planner, private int $maximum = 64) {}

    public function start(Event $event, int $actor, array $options): array
    {
        Gate::authorize('event.manage', $event);
        if (empty($options['event_three_day'])) throw new \InvalidArgumentException('Choose the complete three-day event setup.');
        $initial = $this->planner->previewChunk($event, $options, maximum: 0);
        $token = bin2hex(random_bytes(32));
        $response = ['generation_token'=>$token,'next_step'=>0,'complete'=>false,'completed'=>0,'total'=>$initial['total'],'current_draw'=>null];
        $this->store($token, ['event_id'=>(int)$event->id,'actor'=>$actor,'expires_at'=>time()+self::LIFETIME,
            'options'=>$options,'checkpoint'=>$initial['checkpoint'],'next_step'=>0,'complete'=>false,'last_response'=>$response]);
        return $response;
    }

    public function step(Event $event, int $actor, string $token, int $step): array
    {
        Gate::authorize('event.manage', $event);
        $lock = Cache::lock('schedule-generation-lock:'.$token, 90);
        if (! $lock->get()) throw new \DomainException('This preview batch is already running. Wait before retrying.');
        try {
            $context = $this->context($event, $actor, $token);
            if ($step === $context['next_step'] - 1) return $context['last_response'];
            if ($step !== $context['next_step'] || $context['complete']) throw new \DomainException('This preview step is out of date. Generate a fresh preview.');
            $result = $this->planner->previewChunk($event, $context['options'], $context['checkpoint'], $this->maximum);
            $complete = ! isset($result['checkpoint']);
            $response = ['generation_token'=>$token,'next_step'=>$step+1,'complete'=>$complete,
                'completed'=>$complete ? count($result['matches']) : $result['completed'],
                'total'=>$complete ? count($result['matches'])+count($result['unscheduled']) : $result['total'],
                'current_draw'=>$complete ? null : $result['current_draw']];
            if ($complete) $response['preview'] = $result;
            $current = $this->context($event, $actor, $token);
            if (! $lock->isOwnedByCurrentProcess() || $current['next_step'] !== $step) throw new \DomainException('The preview batch expired while running. Generate a fresh preview.');
            $context['next_step'] = $step+1;
            $context['complete'] = $complete;
            $context['last_response'] = $response;
            if ($complete) { $context['preview'] = $result; unset($context['checkpoint']); }
            else $context['checkpoint'] = $result['checkpoint'];
            $this->store($token, $context);
            return $response;
        } finally { $lock->release(); }
    }

    public function apply(Event $event, int $actor, string $token, string $revision): array
    {
        Gate::authorize('event.manage', $event);
        $lock = Cache::lock('schedule-generation-lock:'.$token, 90);
        if (! $lock->get()) throw new \DomainException('This preview is busy. Wait before saving.');
        try {
            $context = $this->context($event, $actor, $token);
            if (! $context['complete'] || empty($context['preview'])) throw new \DomainException('Finish generating the complete event before saving.');
            if (! hash_equals($context['preview']['revision'], $revision)) throw new \DomainException('This preview changed. Generate a fresh preview.');
            if (isset($context['applied'])) return $context['applied'];
            $result = $this->planner->apply($event, $context['options'], $revision, $context['preview']);
            $context['applied'] = $result;
            $this->store($token, $context);
            return $result;
        } finally { $lock->release(); }
    }

    private function context(Event $event, int $actor, string $token): array
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $token)) throw new \DomainException('This preview is unavailable. Generate it again.');
        $context = Cache::get('schedule-generation:'.$token);
        if (! is_array($context) || $context['expires_at'] <= time() || $context['event_id'] !== (int)$event->id || $context['actor'] !== $actor) {
            throw new \DomainException('This preview is unavailable or expired. Generate it again.');
        }
        return $context;
    }

    private function store(string $token, array $context): void
    {
        if (strlen(serialize($context)) > 16*1024*1024 || $context['expires_at'] <= time()) throw new \DomainException('This preview is too large or expired. Generate it again.');
        if (! Cache::put('schedule-generation:'.$token, $context, $context['expires_at']-time())) throw new \DomainException('The preview could not be retained. Generate it again.');
    }
}
