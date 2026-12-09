<div class="col-12"><h3 class="h6">Camp and capping</h3><input type="hidden" name="participation_options" value="0"><label><input type="checkbox" name="participation_options" value="1" @checked(old('participation_options',(bool)$config?->participation_fees))> Let players choose camp only, capping only, or both</label><p class="small">Leave off for an ordinary camp with division fees. Both costs the sum of the two activities. Existing purchases keep their original choice and fee.</p></div>
@foreach(['camp'=>'Camp only','capping'=>'Capping only'] as $key=>$label)
<div class="col-12 col-md-6"><label class="form-label" for="participation-{{ $key }}">{{ $label }} (R)</label><input class="form-control" type="number" min="0" max="100000" step=".01" name="participation_fees[{{ $key }}]" id="participation-{{ $key }}" value="{{ old('participation_fees.'.$key,isset($config?->participation_fees[$key])?$config->participation_fees[$key]/100:($key==='camp'?450:250)) }}"></div>
@endforeach
<div class="col-12"><h3 class="h6">Programme</h3></div>
@foreach(['morning_start'=>'Morning start','morning_end'=>'Morning finish','afternoon_start'=>'Afternoon start','afternoon_end'=>'Afternoon finish','capping_start'=>'Capping start','capping_end'=>'Capping finish (optional)'] as $key=>$label)
<div class="col-12 col-sm-6 col-md-4"><label class="form-label" for="programme-{{ $key }}">{{ $label }}</label><input class="form-control" type="time" name="programme[{{ $key }}]" id="programme-{{ $key }}" value="{{ old('programme.'.$key,$config?->programme[$key]??'') }}"></div>
@endforeach
