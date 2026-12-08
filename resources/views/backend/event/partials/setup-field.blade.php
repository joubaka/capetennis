@php
  $setupHelpId = $setupId.'-help';
  $setupSelected = (string) ($setupSelected ?? '');
  $setupEmptyHelp = 'Choose how players or teams enter and how the event is managed. Draw and scoring formats are configured separately.';
  $setupInitialHelp = $setupEmptyHelp;
  $setupChoices = \App\Support\EventSetupPresentation::selectorOptions($setupTypes);
  $setupMissingSelection = $setupSelected !== '' && ! array_key_exists($setupSelected, $setupChoices['membership']);
  if ($setupMissingSelection) $setupChoices['membership'][$setupSelected] = 'advanced';
  $setupFamily = $setupChoices['membership'][$setupSelected] ?? '';
  $setupAdvanced = $setupFamily === 'advanced';
@endphp
<div id="{{ $setupId }}-family-controls" hidden>
<label for="{{ $setupId }}-family" class="form-label">Event setup @if($setupShowRequired ?? false)<span class="text-danger">*</span>@endif</label>
<select id="{{ $setupId }}-family" class="form-select" aria-describedby="{{ $setupHelpId }}" disabled @required($setupRequired ?? true)>
  @if($setupPlaceholder ?? false)<option value="">— Select setup —</option>@endif
  @foreach($setupChoices['families'] as $familyKey => $family)
    <option value="{{ $familyKey }}" @selected($setupFamily === $familyKey)>{{ $family['label'] }}</option>
  @endforeach
  <option value="advanced" @selected($setupAdvanced) @disabled(! $setupAdvanced) @if(! $setupAdvanced) hidden @endif>Advanced — existing and legacy setups</option>
</select>
</div>
<div id="{{ $setupId }}-preset" class="mt-3">
<label for="{{ $setupId }}" id="{{ $setupId }}-preset-label" class="form-label">Event setup</label>
<select id="{{ $setupId }}" name="eventType" class="{{ $setupClass ?? 'form-select' }}" aria-describedby="{{ $setupHelpId }}" @required($setupRequired ?? true)>
  @if($setupPlaceholder ?? false)<option value="">— Select setup —</option>@endif
  @if($setupMissingSelection)
    @php($setupInitialHelp = 'The saved setup is not in the current catalogue. It is retained for review; choose another setup only when intentionally reconfiguring this event.')
    <option value="{{ $setupSelected }}" data-setup-description="{{ $setupInitialHelp }}" selected>Existing setup #{{ $setupSelected }} — review required</option>
  @endif
  @foreach($setupTypes as $type)
    @php($setupCopy = \App\Support\EventSetupPresentation::forType($type))
    @if($setupSelected === (string) $type->id) @php($setupInitialHelp = $setupCopy['description']) @endif
    <option value="{{ $type->id }}" data-setup-description="{{ $setupCopy['description'] }}" @selected($setupSelected === (string) $type->id)>{{ $setupCopy['label'] }}</option>
  @endforeach
</select>
</div>
@if(in_array('advanced', $setupChoices['membership'], true))
<div class="form-check mt-2" id="{{ $setupId }}-advanced-controls" hidden>
  <input type="checkbox" class="form-check-input" id="{{ $setupId }}-advanced" @checked($setupAdvanced)>
  <label class="form-check-label" for="{{ $setupId }}-advanced">Show advanced and legacy setups</label>
</div>
@endif
<div id="{{ $setupHelpId }}" class="form-text" aria-live="polite">{{ $setupInitialHelp }}</div>
<script>
  (() => {
    const select = document.getElementById(@json($setupId));
    const family = document.getElementById(@json($setupId.'-family'));
    const preset = document.getElementById(@json($setupId.'-preset'));
    const presetLabel = document.getElementById(@json($setupId.'-preset-label'));
    const advanced = document.getElementById(@json($setupId.'-advanced'));
    const help = document.getElementById(@json($setupHelpId));
    const choices = @json($setupChoices);
    const advancedOption = [...family.options].find(option => option.value === 'advanced');
    const showAdvanced = () => {
      const available = advanced?.checked || choices.membership[select.value] === 'advanced';
      advancedOption.hidden = !available;
      advancedOption.disabled = !available;
    };
    const update = () => {
      const selectedFamily = choices.membership[select.value] || '';
      family.value = selectedFamily;
      if (selectedFamily === 'advanced' && advanced) advanced.checked = true;
      preset.hidden = !['team', 'advanced'].includes(selectedFamily);
      presetLabel.textContent = selectedFamily === 'team' ? 'Team preset' : 'Existing or legacy setup';
      select.required = @json($setupRequired ?? true) && !preset.hidden;
      for (const option of select.options) {
        option.hidden = option.value !== '' && choices.membership[option.value] !== selectedFamily;
      }
      showAdvanced();
      help.textContent = select.options[select.selectedIndex]?.dataset.setupDescription || @json($setupEmptyHelp);
    };
    family.addEventListener('change', () => {
      const next = family.value;
      const currentFamily = choices.membership[select.value];
      if (next === currentFamily) return;
      select.value = next === 'advanced'
        ? Object.keys(choices.membership).find(id => choices.membership[id] === 'advanced') || ''
        : choices.families[next]?.default || '';
      select.dispatchEvent(new Event('change', { bubbles: true }));
    });
    advanced?.addEventListener('change', () => {
      // Hiding Advanced never changes an event's saved selection.
      if (!advanced.checked && choices.membership[select.value] === 'advanced') advanced.checked = true;
      showAdvanced();
    });
    select.addEventListener('change', update);
    update();
    document.getElementById(@json($setupId.'-family-controls')).hidden = false;
    family.disabled = false;
    const advancedControls = document.getElementById(@json($setupId.'-advanced-controls'));
    if (advancedControls) advancedControls.hidden = false;
  })();
</script>
