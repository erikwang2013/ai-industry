<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Sensitive Field Masks
    |--------------------------------------------------------------------------
    |
    | Field names are normalized (lowercase, non-alphanumeric stripped) and
    | matched as fragments, so "phone" covers "contact_phone" and "price"
    | covers "unit_price". Role permissions field_masks can override these
    | per field (allow/partial/hide/null) and manifest field metadata can
    | declare sensitive/sensitivity_level.
    |
    */

    'default_field_masks' => [
        'mobile' => ['mask' => 'partial', 'type' => 'mobile'],
        'phone' => ['mask' => 'partial', 'type' => 'mobile'],
        'email' => ['mask' => 'partial', 'type' => 'email'],
        'id_card' => ['mask' => 'partial', 'type' => 'id_card'],
        'price' => ['mask' => 'hide'],
    ],

    'sensitivity_levels' => [
        'public' => 'allow',
        'internal' => 'allow',
        'confidential' => 'partial',
        'secret' => 'hide',
    ],

];
