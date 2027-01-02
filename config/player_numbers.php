<?php

// Only individually reviewed legacy profiles may supply a missing birth date.
$ids = env('CT_MISSING_BIRTH_DATE_IDS', '');
$reviewed = [];
if (is_string($ids) && trim($ids) !== '') {
    foreach (explode(',', $ids) as $value) {
        $id = filter_var(trim($value), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || (string) $id !== trim($value)) {
            $reviewed = [];
            break;
        }
        $reviewed[] = $id;
    }
}

return ['missing_birth_date_ids' => $reviewed];
