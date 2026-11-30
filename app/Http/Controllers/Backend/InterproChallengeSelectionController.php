<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Services\Draw\InterproChallengeSelectionService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class InterproChallengeSelectionController extends Controller
{
    public function __invoke(Request $request,Draw $draw,InterproChallengeSelectionService $service)
    {
        $this->authorize('appendInterproChallenges',$draw);
        $data=$request->validate(['challenge_pairs'=>['required','array','min:1','max:5'],
            'challenge_pairs.*'=>['required','integer','distinct',Rule::in([2,4,6,8,10])],
            'challenge_continuation'=>['sometimes',Rule::in(['single','winners'])],
            'challenge_first_result_stands'=>['sometimes','boolean'],
            'challenge_include_round_robin'=>['sometimes','boolean'],
            'revision'=>['required','string','size:64']]);
        $options = array_intersect_key($data, array_flip(['challenge_continuation', 'challenge_first_result_stands', 'challenge_include_round_robin']));
        if (array_key_exists('challenge_first_result_stands', $options)) $options['challenge_first_result_stands'] = $request->boolean('challenge_first_result_stands');
        if (array_key_exists('challenge_include_round_robin', $options)) $options['challenge_include_round_robin'] = $request->boolean('challenge_include_round_robin');
        try {
            $count=$service->append($draw,$data['challenge_pairs'],$data['revision'],$options);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            if ($request->expectsJson() || $exception->getStatusCode() !== 409) throw $exception;
            return redirect()->to(route('backend.draw.roundrobin.show', $draw).'#challenges')
                ->withInput()->withErrors(['challenge_pairs' => $exception->getMessage()]);
        }
        if ($request->expectsJson()) return response()->json(['success'=>true,'appended'=>$count]);
        return redirect()->to(route('backend.draw.roundrobin.show',$draw).'#groups')->with('success',
            $count ? "Added {$count} challenge matches. Existing matches, schedules and publication were retained. Schedule the new matches after the base playoffs." : 'Challenge choices saved. Existing matches, schedules and publication were retained.');
    }
}
